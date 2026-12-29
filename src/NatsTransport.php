<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger;

use Amp\Future;
use Amp\TimeoutCancellation;
use IDCT\NATS\Connection\Enum\ConnectionState;
use IDCT\NATS\Core\NatsClient;
use IDCT\NATS\Core\NatsHeaders;
use IDCT\NATS\Core\NatsMessage;
use IDCT\NATS\Exception\ConnectionException;
use IDCT\NATS\Exception\JetStreamException;
use IDCT\NATS\Exception\PermissionViolationException;
use IDCT\NATS\Exception\SubscriptionLimitException;
use IDCT\NATS\Exception\TimeoutException;
use IDCT\NATS\Exception\UnsupportedFeatureException;
use IDCT\NATS\JetStream\Configuration\ConsumerConfiguration;
use IDCT\NATS\JetStream\Configuration\StreamConfiguration;
use IDCT\NATS\JetStream\Enum\AckPolicy;
use IDCT\NATS\JetStream\Enum\DeliverPolicy;
use IDCT\NATS\JetStream\Enum\NoRespondersCause;
use IDCT\NATS\JetStream\Enum\ReplayPolicy;
use IDCT\NATS\JetStream\Enum\RetentionPolicy;
use IDCT\NATS\JetStream\JetStreamApi;
use IDCT\NATS\JetStream\JetStreamContext;
use IDCT\NATS\JetStream\Models\ConsumerInfo;
use IDCT\NATS\JetStream\Models\JsMessageMetadata;
use IDCT\NATS\JetStream\Models\StoredMessage;
use IDCT\NATS\JetStream\Models\StreamInfo;
use IDCT\NATS\JetStream\Schedule;
use IDCT\NatsMessenger\Options\NatsTransportConfiguration;
use IDCT\NatsMessenger\Options\NatsTransportConfigurationBuilder;
use IDCT\NatsMessenger\Options\RetryHandler;
use IDCT\NatsMessenger\Options\RetryVia;
use IDCT\NatsMessenger\Serializer\IgbinarySerializer;
use IDCT\NatsMessenger\Stamp\CopiedFromStreamStamp;
use IDCT\NatsMessenger\Stamp\DeduplicationIdStamp;
use IDCT\NatsMessenger\Stamp\ListedFromStreamStamp;
use IDCT\NatsMessenger\Stamp\NatsReceivedSubjectStamp;
use IDCT\NatsMessenger\Stamp\NatsSubjectStamp;
use IDCT\NatsMessenger\Stamp\ReceivedInNatsModeStamp;
use IDCT\NatsMessenger\Stamp\UnrecoverableFailureStamp;
use LogicException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Uid\Uuid;

use function Amp\delay;

/**
 * Symfony Messenger transport for NATS JetStream.
 *
 * Implements the full transport lifecycle: sending envelopes to a JetStream subject,
 * pulling batches via a durable pull consumer, acknowledging or rejecting messages,
 * and provisioning the underlying stream and consumer via {@see setup()}.
 *
 * Connection to NATS is established lazily on the first transport operation.
 * All JetStream interactions use explicit ACK policy with pull-based consumers.
 *
 * The messages the consumer has still to handle can be listed and read by their stream sequence ({@see all()},
 * {@see find()}), which Symfony's `messenger:show` and `messenger:failed:*` commands need; an envelope read so is
 * settled by deleting it from the stream ({@see ListedFromStreamStamp}).
 *
 * @see NatsTransportFactory     Creates instances of this transport from Symfony DSN configuration.
 * @see NatsTransportConfiguration  Holds the resolved, immutable runtime settings.
 */
class NatsTransport implements TransportInterface, MessageCountAwareInterface, SetupableTransportInterface, KeepaliveReceiverInterface, CloseableTransportInterface, ListableReceiverInterface
{
    /** Conversion factor for stream max_age (seconds → nanoseconds as required by JetStream API). */
    private const SECONDS_TO_NANOSECONDS = 1_000_000_000;

    /**
     * How the client's JetStreamException starts when a pull got no answer before the client's own deadline,
     * max_batch_timeout plus a second. A server that is there ends every pull before then, with status 408 when
     * it found no messages, so unlike other JetStream errors this one does not prove that the server answered.
     */
    private const UNANSWERED_PULL = 'No messages received within timeout';

    /** Symfony serializer used to encode/decode envelopes to/from wire payloads. */
    protected SerializerInterface $serializer;

    /** Low-level NATS client managing the TCP/TLS connection and request/publish calls. */
    protected NatsClient $client;

    /** Lazily initialized JetStream context; null until {@see connectIfNeeded()} runs. */
    protected ?JetStreamContext $jetStream = null;

    /** JetStream subject messages are published to unless a {@see NatsSubjectStamp} names another */
    protected string $topic;

    /** JetStream stream name that backs the transport subject. */
    protected string $streamName;

    /** Resolved immutable transport configuration (consumer, batching, timeouts, etc.). */
    protected NatsTransportConfiguration $configuration;

    /**
     * Whether the setup() now running warns about a nats-mode stream that loses what max_deliver stops
     * ({@see warnIfNatsModeLosesWhatMaxDeliverStops()}) and about a positive nak_delay that has no effect in
     * symfony mode ({@see warnIfNakDelayHasNoEffect()}): not when auto_setup runs it for a send.
     */
    private bool $setupWarnsTheOperator = true;

    /** Tracks whether the one-shot {@see autoSetupIfEnabled()} provisioning has already run this instance. */
    private bool $autoSetupDone = false;

    /**
     * The client's reconnect count when {@see autoSetupIfEnabled()} last verified provisioning, with the client
     * owning recovery; null otherwise, and the flag above is then trusted on its own ({@see clientReconnectedSinceSetup()}).
     */
    private ?int $reconnectsAtSetup = null;

    /**
     * JetStream err_code of "can not move and scale a stream in a single update" (JSStreamMoveAndScaleErr),
     * see {@see describeSetupRejection()}.
     */
    private const JS_ERR_STREAM_MOVE_AND_SCALE = 10123;

    /**
     * JetStream err_code of "filtered consumer not unique on workqueue stream" (JSConsumerWQConsumerNotUniqueErr), see
     * {@see describeSetupRejection()}.
     */
    private const JS_ERR_WORK_QUEUE_CONSUMER_NOT_UNIQUE = 10100;

    /**
     * JetStream err_code of "JetStream system temporarily unavailable" (JSClusterNotAvailErr), which setup() waits
     * out for its consumer requests, see {@see whileTheClusterSettles()}.
     */
    private const JS_ERR_CLUSTER_NOT_AVAILABLE = 10008;

    /**
     * JetStream err_code of "stream not found" (JSStreamNotFoundErr). A consumer request of setup() can get it for a
     * moment right after the stream update that changed the replica count, see {@see whileTheClusterSettles()}.
     */
    private const JS_ERR_STREAM_NOT_FOUND = 10059;

    /** How long {@see whileTheClusterSettles()} sends a consumer request again, in seconds. */
    private const CLUSTER_SETTLE_SECONDS = 5.0;

    /** The pause before each of those requests, in seconds. */
    private const CLUSTER_SETTLE_PAUSE = 0.1;

    /**
     * JetStream err_code of "no message found" (JSNoMessageFoundErr), with status 404: a stream read by sequence, or by
     * subject from a sequence on, that found nothing ({@see find()}, {@see all()}).
     */
    private const JS_ERR_NO_MESSAGE_FOUND = 10037;

    /**
     * JetStream err_code of "sequence N not found" (JSSequenceNotFoundErrF), with status 400: a message delete of a
     * sequence that is no longer stored, such as one deleted already ({@see deleteListedMessage()}).
     */
    private const JS_ERR_SEQUENCE_NOT_FOUND = 10043;

    /**
     * JetStream err_code of a message delete the stream refused (JSStreamMsgDeleteFailedF), with status 500: its
     * description is "message delete not permitted" on a stream with deny_delete, and the store's error otherwise
     * ({@see deleteListedMessage()}).
     */
    private const JS_ERR_MESSAGE_DELETE_FAILED = 10057;

    /**
     * When an operation last used the connection, in monotonic seconds; null while the transport has none.
     * Tells how long the connection sat idle ({@see connectionUsable()}).
     */
    private ?float $lastUsedAt = null;

    /**
     * Whether an operation failed on the connection since it was last known to work, so that the next one
     * checks it first ({@see awaitOnConnection()}).
     */
    private bool $checkBeforeNextUse = false;

    /**
     * The longest delay a NAK carries, in milliseconds: the client sends it in nanoseconds, as a PHP integer.
     * About 292 years, so it only keeps an absurd delay from overflowing.
     */
    private const MAX_NAK_DELAY_MS = 9_223_372_036_854;

    /**
     * The first JetStream API level (ADR-44) with message schedules, the one NATS 2.12.0 reports, which
     * scheduled_messages needs ({@see schedulesUnsupportedByTheServer()}).
     */
    private const SCHEDULES_API_LEVEL = 2;

    /** The first NATS server release with message schedules, which scheduled_messages needs. */
    private const SCHEDULES_SINCE = '2.12';

    /** The first NATS server release whose streams have a `metadata` map; an earlier one drops the field. */
    private const METADATA_SINCE = '2.10';

    /**
     * The first JetStream API level (ADR-44), the one NATS 2.11.0 reports: a JetStream that reports it is 2.11 or later
     * and keeps a stream's `metadata` ({@see metadataUnsupportedByTheServer()}). NATS 2.9 and 2.10 report none.
     */
    private const METADATA_API_LEVEL = 1;

    /**
     * The first NATS server release with a consumer's `filter_subjects`, which additional_subjects needs. The stream
     * the JetStream returns tells it ({@see jetStreamPredatesFilterSubjects()}).
     */
    private const FILTER_SUBJECTS_SINCE = '2.10';

    /**
     * The delivery token (reply subject) of each received message whose retry copy {@see send()} left out, in nats
     * mode or with retry_via=nak, by message, until the worker settles that delivery
     * ({@see natsRedeliversTheRetryOf()}). With it, the delay Symfony's retry strategy computed for the retry in
     * milliseconds with retry_via=nak, or null in nats mode, where nak_delay applies. Weak, so a message that is
     * never settled leaves nothing behind.
     *
     * @var \WeakMap<object, array{id: string, delayMs: int|null}>|null
     */
    private ?\WeakMap $retriesNatsRedelivers = null;

    /** The logger this transport was given, which the NATS client got too; null without one. */
    private ?LoggerInterface $logger;

    /**
     * The warnings this transport has logged, by name: each one is logged once per transport object
     * ({@see firstReportOf()}).
     *
     * @var array<string, true>
     */
    private array $reportedOnce = [];

    /**
     * How long the max_deliver of the consumer, as the server last reported it, is trusted before
     * {@see consumersMaxDeliver()} asks for it again, in seconds.
     */
    private const CONSUMER_MAX_DELIVER_TTL = 60.0;

    /**
     * The max_deliver of this transport's consumer as the server last reported it (null for no limit), with the
     * monotonic time {@see consumersMaxDeliver()} read it at. Null while it was never read.
     *
     * @var array{value: int|null, at: float}|null
     */
    private ?array $consumersMaxDeliver = null;

    /**
     * Whether asking for the consumer failed on the current connection, which is then not asked again until the
     * connection is replaced or closed ({@see consumersMaxDeliver()}).
     */
    private bool $consumerUnreadableOnThisConnection = false;

    /**
     * How many times request_timeout a run of pulls whose 503 finds the consumer may last before get() throws
     * ({@see continueTheRunOfPullsThatFoundTheConsumer()}, #216).
     */
    private const CONSUMER_FOUND_RUN_REQUEST_TIMEOUTS = 3;

    /**
     * When the current run of pulls whose 503 found the consumer began, in monotonic seconds; null while there is none
     * ({@see continueTheRunOfPullsThatFoundTheConsumer()}, #216).
     */
    private ?float $consumerFoundSince = null;

    /**
     * Whether a pull of the current get() got a 503 whose question found the consumer, which keeps the run of such pulls
     * going: get() ends the run when it is false.
     */
    private bool $pullFoundTheConsumer = false;

    /**
     * The JetStream API level (ADR-44) the account info reported on the current connection, null for a server before
     * 2.11, which reports none; false while it was not read on this connection ({@see jetStreamApiLevel()}).
     */
    private int|false|null $apiLevelOnThisConnection = false;

    /**
     * Why the server refused to tell the JetStream API level on the current connection, which is then not asked again
     * until the connection is replaced or closed ({@see jetStreamApiLevel()}); null while it did not.
     */
    private ?string $apiLevelRefusedOnThisConnection = null;

    /**
     * What decided each refusal of scheduled_messages ({@see schedulesUnsupportedByTheServer()}), of stream_metadata
     * ({@see metadataUnsupportedByTheServer()}, {@see assertTheStreamKeptItsMetadata()}) and of additional_subjects
     * ({@see jetStreamPredatesFilterSubjects()}) the transport made, for {@see describeUnsupportedFeature()}: the
     * client's own refusal of a stream or consumer setting is not among them. Weak, so a refusal nobody holds any more
     * leaves nothing behind.
     *
     * @var \WeakMap<UnsupportedFeatureException, string>
     */
    private \WeakMap $whatDecidedRefusals;

    /**
     * Whether the stream was found to keep the delayed messages scheduled_messages publishes, or could not be checked
     * ({@see assertTheStreamKeepsDelayedMessages()}): then neither setup() nor a pull checks it again.
     */
    private bool $delayedMessagesChecked = false;

    /**
     * The event loop's id of the timer that wakes the loop for {@see keepalive()}, from the first message {@see get()}
     * yields until {@see close()} or the end of this object; null while there is none
     * ({@see startWakingTheEventLoop()}).
     */
    private ?string $wakeUpTimer = null;

    /**
     * Creates a transport instance from DSN/options and optional serializer override.
     *
     * Parses the DSN and options via {@see NatsTransportConfigurationBuilder}, sets up
     * the serializer (defaults to {@see IgbinarySerializer} if the extension is available),
     * and stores the resolved configuration. No connection is made at construction time.
     *
     * @param string                 $dsn        NATS JetStream DSN (e.g. nats-jetstream://host:4222/stream/topic)
     * @param array<string, mixed>   $options    Transport option overrides (take precedence over DSN query params)
     * @param SerializerInterface|null $serializer Custom serializer; when null, defaults to igbinary
     * @param LoggerInterface|null   $logger     The NATS client's logger: the connection's lifecycle at info level,
     *                                           its errors at error level, among them a reconnect that gave up and
     *                                           discarded the acknowledgements buffered meanwhile. The transport
     *                                           keeps it as well, for a warning in nats mode when Symfony's retry
     *                                           strategy is on ({@see warnThatSymfonysRetryStrategyIsOn()}). The
     *                                           bundle hands the application's logger to {@see NatsTransportFactory}.
     * @param ContainerInterface|null $nonceSigners The services the nonce_signer option can name, by their ids: a
     *                                           signer of the server's nonce that keeps the seed out of this process.
     *                                           The bundle hands the factory a locator of the services tagged
     *                                           {@see NatsTransportConfigurationBuilder::NONCE_SIGNER_TAG}. Without
     *                                           it a transport that names a signer is refused when it is built.
     */
    public function __construct(#[\SensitiveParameter] string $dsn, #[\SensitiveParameter] array $options, ?SerializerInterface $serializer = null, ?LoggerInterface $logger = null, ?ContainerInterface $nonceSigners = null)
    {
        $this->logger = $logger;
        $this->whatDecidedRefusals = new \WeakMap();

        if ($serializer !== null) {
            $this->serializer = $serializer;
        } elseif ($this->isExtensionLoaded('igbinary')) {
            $this->serializer = new IgbinarySerializer();
        } else {
            // PhpSerializer uses native unserialize(), which is the same untrusted-deserialization
            // (object injection) sink as igbinary. Emit a warning - not a quiet notice - so the
            // fallback is not silently relied upon in production. See the README security section.
            trigger_error(
                'The igbinary extension is not installed. Falling back to Symfony\\Component\\Messenger\\Transport\\Serialization\\PhpSerializer, which uses native unserialize() and carries the same untrusted-deserialization (object injection) risk as igbinary. Install ext-igbinary, or explicitly configure a safe serializer - especially when consuming from untrusted NATS subjects.',
                E_USER_WARNING,
            );
            $this->serializer = new PhpSerializer();
        }

        $configuration = (new NatsTransportConfigurationBuilder())->build($dsn, $options, $logger, $nonceSigners);
        $this->configuration = $configuration;
        $this->topic = $configuration->topic;
        $this->streamName = $configuration->streamName;
        $this->client = $configuration->client;
    }

    /**
     * Ends the timer that wakes the event loop ({@see startWakingTheEventLoop()}) of a transport dropped without
     * {@see close()}. The connection is the client's, which this leaves alone.
     */
    public function __destruct()
    {
        $this->stopWakingTheEventLoop();
    }

    /**
     * Whether the installed Symfony Messenger passes a message that could not be decoded on as a message, as 8.1 and
     * later do: MessageDecodingFailedException::wrap() exists from 8.1 on, and the worker then handles the failure.
     * Exposed for tests, which run on both sides of 8.1.
     */
    protected function messengerPassesOnDecodeFailures(): bool
    {
        // Asked through reflection: the analysis knows only the release installed with it.
        return (new \ReflectionClass(MessageDecodingFailedException::class))->hasMethod('wrap');
    }

    /**
     * Before Symfony Messenger 8.1, as its own transports do (Doctrine, Redis, AMQP): a message that cannot be decoded
     * is settled for good, a TERM here, since a redelivery cannot decode it either, and the decode error is thrown,
     * which stops the worker. In nats mode up to 5.9.0 it was NAKed instead, and NATS brought it to every new worker,
     * which stopped again, for ever without max_deliver. A TERM that fails, as on a connection that dropped, never
     * replaces the decode error: that is the cause an operator needs, and the message comes back after ack_wait.
     */
    private function termAndThrow(string $replyTo, MessageDecodingFailedException $failure): never
    {
        try {
            $this->sendTerm($replyTo);
        } catch (\Throwable) {
            // The decode error below is the failure to report.
        }

        throw $failure;
    }

    /**
     * MessageDecodingFailedException::wrap() of Symfony Messenger 8.1: an envelope whose message is the failure, with
     * what was received. Made through reflection, as wrap() and the constructor's encoded envelope exist only from 8.1
     * on, and the static analysis knows only the release installed with it, Messenger 7.4 on CI's lowest leg.
     *
     * @param array<string, mixed> $encoded
     */
    private static function decodingFailure(array $encoded, MessageDecodingFailedException $failure): Envelope
    {
        return new Envelope((new \ReflectionClass(MessageDecodingFailedException::class))->newInstance($failure->getMessage(), $failure->getCode(), $failure, $encoded));
    }

    /**
     * Exposed for testability around extension checks.
     */
    protected function isExtensionLoaded(string $extension): bool
    {
        return extension_loaded($extension);
    }

    /**
     * Sends a messenger envelope to JetStream.
     *
     * Assigns a UUID v4 transport message ID, serializes the envelope, and publishes
     * the payload (with any envelope headers) via {@see JetStreamContext::publish()},
     * which validates the JetStream publish acknowledgement and fails closed on an
     * error or malformed response. The subject is the topic, or the one
     * {@see resolvePublishSubject()} picks from the envelope's stamps.
     *
     * When scheduled messages are enabled and the envelope carries a {@see DelayStamp},
     * the message is published to a unique delayed subject under the topic with NATS
     * schedule headers, causing JetStream to hold it until the scheduled time before
     * delivering it to the resolved subject. With stream_max_age, a delay the stream would not keep the schedule for is
     * refused for an application's own message and cut for Symfony's retry copy ({@see delayTheStreamKeeps()}).
     *
     * With retry_handler=nats, the copy Symfony's retry sends of a message this transport received is not
     * published ({@see isRetryNatsRedeliversItself()}): the delivery it belongs to is remembered instead, so that
     * the worker's ack() of it NAKs it ({@see natsRedeliversTheRetryOf()}). The first such copy is logged as a
     * warning that Symfony's retry strategy is on ({@see warnThatSymfonysRetryStrategyIsOn()}). With retry_via=nak
     * the copy is left out the same way when a NAK can carry the retry, and the delay Symfony computed for it is
     * remembered with the delivery, for the NAK to carry; nothing is logged, since the strategy is on by intent.
     * The retry of an envelope {@see all()} or {@see find()} read from the stream is published in every mode: no
     * NAK can carry it, as the consumer did not deliver it.
     *
     * @throws RuntimeException     If serialization fails and the envelope carries an ErrorDetailsStamp.
     * @throws TransportException   If an application's own delayed message does not fit stream_max_age, or the
     *                              server has no message schedules; nothing is published then.
     * @throws \Throwable           The original serializer exception when serialization fails and the
     *                              envelope carries no ErrorDetailsStamp (re-thrown unchanged).
     * @throws JetStreamException   If JetStream rejects the publish or returns an invalid ack.
     * @throws ConnectionException  If the connection cannot be opened or is lost before the publish completes.
     * @throws TimeoutException     If the publish acknowledgement does not arrive within request_timeout. The
     *                              server may still have stored the message.
     */
    public function send(Envelope $envelope): Envelope
    {
        if ($this->isRetryNatsRedeliversItself($envelope)) {
            // With retry_via=nak Symfony's retry strategy is on by intent: its delay is what the NAK carries.
            $nakRetry = $this->configuration->retryVia() === RetryVia::NAK;
            if (!$nakRetry) {
                $this->warnThatSymfonysRetryStrategyIsOn();
            }

            $delivery = $envelope->last(TransportMessageIdStamp::class);
            if ($delivery !== null) {
                $this->retriesNatsRedelivers ??= new \WeakMap();
                $this->retriesNatsRedelivers[$envelope->getMessage()] = [
                    'id' => TypeCoercion::stringValue($delivery->getId()),
                    'delayMs' => $nakRetry ? $envelope->last(DelayStamp::class)?->getDelay() ?? 0 : null,
                ];
            }

            return $envelope;
        }

        $this->autoSetupIfEnabled(toSend: true);

        // Read before the copy gets its own id: with retry_via=nak a retry is published here for want of a token.
        $hadADeliveryToken = $envelope->last(TransportMessageIdStamp::class) !== null;
        $wasListed = self::listedSequence($envelope) !== null;
        $uuid = (string) Uuid::v4();
        $envelope = $envelope->with(new TransportMessageIdStamp($uuid));

        // Added before the envelope is encoded, so that the id travels with the message (#53).
        $deduplicationStamp = $envelope->last(DeduplicationIdStamp::class);
        if ($deduplicationStamp === null && $this->configuration->isDeduplicationEnabled()) {
            $deduplicationStamp = new DeduplicationIdStamp($uuid);
            $envelope = $envelope->with($deduplicationStamp);
        }

        try {
            $encodedMessage = $this->serializer->encode($envelope);
        } catch (\Throwable $serializationError) {
            $errorStamp = $envelope->last(ErrorDetailsStamp::class);
            if ($errorStamp !== null) {
                throw new RuntimeException($errorStamp->getExceptionMessage(), 0, $serializationError);
            }

            throw $serializationError;
        }

        $payload = TypeCoercion::stringValue($encodedMessage['body']);
        $headers = is_array($encodedMessage['headers'] ?? null) ? $encodedMessage['headers'] : [];
        $targetSubject = $this->resolvePublishSubject($envelope);
        $publishSubject = $targetSubject;

        $delayMs = $envelope->last(DelayStamp::class)?->getDelay();
        if ($delayMs > 0 && $this->configuration->isScheduledMessagesEnabled()) {
            $delayMs = $this->delayTheStreamKeeps($envelope, $delayMs, $targetSubject);
        }

        if ($delayMs > 0 && !$this->configuration->isScheduledMessagesEnabled()) {
            $this->warnIfARetryLosesItsDelay($envelope, $delayMs, $hadADeliveryToken, $wasListed);
        }

        if ($delayMs > 0 && $this->configuration->isScheduledMessagesEnabled()) {
            // A JetStream without message schedules would store the message for good.
            $this->connectIfNeeded();
            $unsupported = $this->schedulesUnsupportedByTheServer();
            if ($unsupported !== null) {
                throw new TransportException($this->describeUnsupportedFeature($unsupported) . ' The delayed message was not sent: a JetStream without message schedules would store it and never deliver it.', 0, $unsupported);
            }

            $deliverAt = $this->deliveryTime($delayMs);
            // The @at schedule expression has whole-second resolution and truncates any sub-second
            // component. Round up to the next whole second when one is present so a delayed message is
            // never delivered before the requested delay elapses - truncating down could otherwise fire
            // it up to ~1s early, and would make a sub-second delay fire immediately.
            if ((int) $deliverAt->format('u') !== 0) {
                $deliverAt = $deliverAt->modify('+1 second');
            }
            $headers['Nats-Schedule'] = Schedule::at($deliverAt);
            $headers['Nats-Schedule-Target'] = $targetSubject;
            // Under the topic whatever the target, so the stream needs only the one delayed pattern and the
            // consumer, which never reads it, takes the message once it is delivered to its target.
            $publishSubject = $this->topic . '.delayed.' . $uuid;
        }

        $normalizedHeaders = [];
        foreach ($headers as $name => $value) {
            $normalizedHeaders[$name] = TypeCoercion::stringValue($value);
        }

        // A single JetStream publish path for both plain and header-carrying (incl. scheduled)
        // messages. JetStreamContext::publish() retries transient 503 "no responders" and parses
        // the PubAck, throwing JetStreamException on an empty/malformed reply or a reported error -
        // so the publish fails closed instead of silently accepting an invalid acknowledgement.
        $messageId = $deduplicationStamp === null ? null : $this->natsMessageId($deduplicationStamp, $envelope, $targetSubject);
        try {
            $this->awaitOnConnection(fn (): Future => $this->jetStream()->publish($publishSubject, $payload, $normalizedHeaders, msgId: $messageId));
        } catch (JetStreamException $reply) {
            if (!$this->reprovisionedForThePublishAfterReconnect($reply)) {
                throw $reply;
            }

            // The same frame once more: the same subject (the scheduled one of a delayed message), payload, headers
            // and Nats-Msg-Id. A second pass through send() would mint another id and, for a delayed message,
            // another schedule.
            $this->awaitOnConnection(fn (): Future => $this->jetStream()->publish($publishSubject, $payload, $normalizedHeaders, msgId: $messageId));
        }

        return $envelope;
    }

    /**
     * Logs, the first time it happens on this transport object, that Symfony's retry of a received message is published
     * at once, without the delay its retry strategy computed: a message published on JetStream waits only as a
     * schedule, with scheduled_messages. With retry_via: copy that is every retry: the retries of a message that keeps
     * failing all run within milliseconds, whatever the strategy's delay and multiplier. With retry_via: nak it is
     * a retry no NAK can carry, which goes out as a copy: the one of the last delivery the consumer allows, or one that
     * carries no delivery token, which the message names apart, since raising max_deliver helps only the first.
     *
     * Logged once per transport object, so once per worker, through the logger the transport was given. A failure
     * transport's copy carries no delay and an application's own delayed message no retry count, so neither is
     * concerned.
     *
     * The retry of an envelope read from the stream by {@see all()} or {@see find()}, as `messenger:failed:retry` reads
     * it ($wasListed, {@see listedSequence()} before send() gave the copy its own id), has a wording of its own, logged
     * once as well: no NAK can carry it in any mode, as the consumer did not deliver it, so neither raising max_deliver
     * nor retry_via: nak helps.
     */
    private function warnIfARetryLosesItsDelay(Envelope $envelope, int $delayMs, bool $hadADeliveryToken, bool $wasListed): void
    {
        if ($envelope->last(ReceivedStamp::class) === null || RedeliveryStamp::getRetryCountFromEnvelope($envelope) <= 0) {
            return;
        }

        if ($wasListed) {
            if ($this->firstReportOf('listed-retry-delay-dropped')) {
                $this->logger?->warning(sprintf(
                    'Stream "%s", subject "%s": the retry of a message read from the stream by its sequence'
                    . ' (messenger:failed:retry) was published as a copy at once, without its delay of %d ms. The consumer'
                    . ' did not deliver that message, so no NAK can carry its retry, whatever retry_via says.'
                    . ' scheduled_messages: true (NATS 2.12+, not on an interest stream) makes the copy wait.',
                    $this->streamName,
                    $this->topic,
                    $delayMs,
                ));
            }

            return;
        }

        if (!$this->firstReportOf('retry-delay-dropped')) {
            return;
        }

        if ($this->configuration->retryVia() !== RetryVia::NAK) {
            $this->logger?->warning(sprintf(
                'retry_via=copy on stream "%s", subject "%s": Symfony\'s retry was published at once, without its delay of'
                . ' %d ms: a copy waits only with scheduled_messages. Set retry_via: nak to have NATS wait, or'
                . ' scheduled_messages: true (NATS 2.12+, not on an interest stream).',
                $this->streamName,
                $this->topic,
                $delayMs,
            ));

            return;
        }

        $this->logger?->warning($hadADeliveryToken
            ? sprintf(
                'retry_via=nak on stream "%s", subject "%s": the retry of the last delivery the consumer allows was published'
                . ' as a copy at once, without its delay of %d ms. NATS redelivers nothing after that delivery, so no NAK'
                . ' can carry this retry. scheduled_messages: true (NATS 2.12+, not on an interest stream) makes the copy'
                . ' wait, and a max_deliver above the retries Symfony makes keeps it from being needed.',
                $this->streamName,
                $this->topic,
                $delayMs,
            )
            : sprintf(
                'retry_via=nak on stream "%s", subject "%s": Symfony\'s retry was published as a copy at once, without its'
                . ' delay of %d ms, as it carried no delivery token for a NAK to settle: something between the worker and'
                . ' the transport removed its TransportMessageIdStamp. scheduled_messages: true (NATS 2.12+, not on an'
                . ' interest stream) makes such a copy wait.',
                $this->streamName,
                $this->topic,
                $delayMs,
            ));
    }

    /**
     * The delay a delayed message waits as a schedule, with scheduled_messages: the one it asked for, when it fits the
     * stream's max age (#218).
     *
     * A waiting delayed message is a message of the stream, so stream_max_age removes it like any other once it is that
     * old, and a schedule that is due later never fires (ADR-51, "Stream Retention Interaction"): the publish was
     * acknowledged, and the message is lost without a word. So, with a stream_max_age of N seconds, a delay fits when it
     * is at most N - 1 seconds. The comparison takes the delay itself, with no clock: send() rounds the due time up to
     * the next whole second, which adds less than a second, so every delay up to N - 1 seconds is due before the schedule
     * is N seconds old. It reads the option, not the live stream; setup() writes the option to the stream.
     *
     * - An application's own delayed message that does not fit is refused with a TransportException before anything is
     *   published, so the dispatch fails where the caller sees it.
     * - Symfony's retry copy ({@see isSymfonyRetry()}, the copy of `messenger:failed:retry` included) is neither refused
     *   nor sent at once: its delay is cut to N - 1 seconds, as a retry strategy's max_delay of that value would, and
     *   with N = 1 that is 0, so it is published at once. A refused copy would stop the worker with the delivery
     *   unsettled (Symfony's retry listener catches nothing), and NATS would redeliver it with a higher retry count, so
     *   a longer delay, refused again. The first cut is logged as a warning, once per transport object; a copy is only
     *   ever sent by a worker.
     *
     * Without stream_max_age (0) every delay fits.
     *
     * @throws TransportException When an application's own delayed message does not fit.
     */
    private function delayTheStreamKeeps(Envelope $envelope, int $delayMs, string $subject): int
    {
        $maxAgeSeconds = $this->configuration->streamMaxAgeSeconds();
        $longestDelayMs = ($maxAgeSeconds - 1) * 1000;
        if ($maxAgeSeconds <= 0 || $delayMs <= $longestDelayMs) {
            return $delayMs;
        }

        if (!$this->isSymfonyRetry($envelope)) {
            throw new TransportException(sprintf(
                'Stream "%s", subject "%s": the delayed message was not sent, as its delay of %d ms does not fit'
                . ' stream_max_age (%d s). A delayed message waits in the stream, which removes it once it is %d s old,'
                . ' before it is due. %s',
                $this->streamName,
                $subject,
                $delayMs,
                $maxAgeSeconds,
                $maxAgeSeconds,
                $longestDelayMs > 0
                    ? sprintf('The longest delay that fits is %d ms (stream_max_age less a second, as the delay is rounded up to a whole second). Send it with a shorter delay or set a longer stream_max_age.', $longestDelayMs)
                    : 'No delay fits: a delay must stay at least a second below stream_max_age. Send it without a delay or set a longer stream_max_age.',
            ));
        }

        if ($this->firstReportOf('retry-delay-cut-to-max-age')) {
            $this->logger?->warning(sprintf(
                'Stream "%s", subject "%s": Symfony\'s retry asked for a delay of %d ms, longer than a delayed message can'
                . ' wait with stream_max_age (%d s): the stream removes it once it is %d s old, before it is due. %s',
                $this->streamName,
                $subject,
                $delayMs,
                $maxAgeSeconds,
                $maxAgeSeconds,
                $longestDelayMs > 0
                    ? sprintf('The retry waits %d ms instead (stream_max_age less a second). Give the retry strategy a max_delay of at most %d ms.', $longestDelayMs, $longestDelayMs)
                    : 'No delay fits, so the retry was published at once. Set a stream_max_age of 2 s or more to let a retry wait.',
            ));
        }

        return $longestDelayMs;
    }

    /**
     * When a message sent now with a delay of $delayMs milliseconds is due. Exposed for testability: send() rounds
     * a time with a fraction of a second up to the next whole second, and a test needs a time without one.
     */
    protected function deliveryTime(int $delayMs): \DateTimeImmutable
    {
        return new \DateTimeImmutable(sprintf('+%d milliseconds', $delayMs));
    }

    /**
     * Whether a publish the server had no responder for gets one more try, after setup(), because the client
     * reconnected on its own meanwhile.
     *
     * {@see autoSetupIfEnabled()} verifies provisioning before the publish, but a send begun while the client was
     * recovering passes it with the old reconnect count: the recovery completes inside the publish's wait, the
     * publish lands on the recovered connection, and when the stream went with the server (a memory stream over a
     * restart, a failover to a server that does not have it) it fails with the client's 503 "No JetStream
     * responder", after the client's own three attempts. So, with auto_setup on and the count moved since the last
     * setup(), setup() runs once and the frame is published once more; a second failure propagates. Bounded to that
     * and to this reply: nothing answered the first publish, so the message was not stored, and the second cannot
     * duplicate it, with or without a Nats-Msg-Id. Any other failure propagates as it always did.
     */
    private function reprovisionedForThePublishAfterReconnect(JetStreamException $reply): bool
    {
        if ($reply->getCode() !== 503 || !$this->configuration->isAutoSetupEnabled() || !$this->clientReconnectedSinceSetup()) {
            return false;
        }

        // autoSetupIfEnabled() provisions again on its own here: the count moved since the last setup().
        $this->autoSetupIfEnabled(toSend: true);

        return true;
    }

    /**
     * The Nats-Msg-Id JetStream deduplicates a publish by.
     *
     * The envelope's deduplication id, then the subject the message is delivered to, then Symfony's retry count,
     * and on the copy for a failure transport, which Symfony sends with a retry count of 0, a marker with the
     * transport the message failed on. JetStream deduplicates per stream, whatever the subject, and Symfony hands
     * each transport a message is routed to the envelope the one before returned, stamp included: the subject
     * keeps apart the copies of transports that share a stream and the copies one transport publishes to
     * different stamped subjects, the retry count keeps each retry a message of its own, and the marker keeps the
     * failure copies apart from the original and from each other. The subject is the one the message is
     * delivered to, the schedule's target for a delayed message, not the `{topic}.delayed.{uuid}` it waits on,
     * whose fresh uuid would make every id unique. A copy sent again, such as the retry of a message NATS
     * redelivered because the worker stopped after a retry send that timed out, gets the same id as before and is
     * dropped, and so does a copy two transports publish to the same stamped subject.
     *
     * Last, on the copy of a message read from a stream by its sequence ({@see listedEnvelope()}), the stream and the
     * sequence of the last {@see CopiedFromStreamStamp}: the copy the skip of `messenger:failed:retry` sends back to
     * the failure transport and the one a redispatch sends to the message's own transport, after which Symfony deletes
     * the message they were read from. Without it, each had the id of a message the stream had stored, the failure
     * copy it replaces or the first send, so JetStream dropped it and the delete lost the message (#230). A
     * redispatched message keeps the stamp, so its retries and its failure copy differ from those of its first round.
     * Copied again from the same stored message, it gets the same id, and JetStream drops the second copy.
     */
    private function natsMessageId(DeduplicationIdStamp $stamp, Envelope $envelope, string $subject): string
    {
        $id = sprintf('%s:%s:%d', $stamp->id, $subject, RedeliveryStamp::getRetryCountFromEnvelope($envelope));
        $failure = $envelope->last(SentToFailureTransportStamp::class);
        if ($failure !== null) {
            $id = sprintf('%s:failed:%s', $id, $failure->getOriginalReceiverName());
        }

        $copied = $envelope->last(CopiedFromStreamStamp::class);

        return $copied === null ? $id : sprintf('%s:copy-of:%s:%d', $id, $copied->stream, $copied->sequence);
    }

    private function isSymfonyRetry(Envelope $envelope): bool
    {
        return $envelope->last(ReceivedStamp::class) !== null
            && RedeliveryStamp::getRetryCountFromEnvelope($envelope) > 0;
    }

    /**
     * Whether the envelope is the copy Symfony's retry sends of a message this transport received
     * ({@see isSymfonyRetry()}), while NATS handles redelivery (retry_handler=nats), or one that a NAK carries
     * instead (retry_via=nak).
     *
     * Symfony's retry listener runs for every transport with a retry strategy, and FrameworkBundle gives each
     * one a strategy by default. It re-sends the failed message with a retry count, and the worker then settles
     * the original, which in nats mode is NAKed so NATS redelivers it. Publishing the copy as well
     * retried the same failure twice, and every copy did the same again, multiplying the deliveries: one
     * message that kept failing ran its handler 120 times with max_deliver 3 (#47). So in nats mode the copy
     * is not published, which means Symfony's retry strategy (max_retries, delay, multiplier) is ignored and
     * NATS redelivers alone, under nak_delay, backoff and max_deliver.
     *
     * The worker settles the original with reject() up to Symfony Messenger 7.4.21 and 8.1.9, and with ack()
     * from 7.4.22 and 8.1.10 on, since the retry copy was sent (symfony/symfony#67038). An ACK would drop the
     * message for good, so ack() NAKs a delivery whose copy was left out ({@see natsRedeliversTheRetryOf()},
     * #90).
     *
     * With retry_via=nak, Symfony's retry strategy decides and its copy is left out as well: the delivery that
     * failed is NAKed with the copy's delay, and NATS redelivers the original. Only a retry a NAK can carry is
     * left out then: the copy has to carry its delivery token, and the delivery must not be the last one
     * max_deliver allows, after which NATS redelivers nothing ({@see isTheLastDelivery()}). Any other copy is
     * published, as with retry_via=copy, so a retry Symfony decided on always happens.
     *
     * A copy for the failure transport carries a retry count of 0 and is still sent, as is anything that was
     * not received in this process. So is the retry of an envelope {@see all()} or {@see find()} read from the stream
     * ({@see listedSequence()}), whatever the mode: the consumer did not deliver it, so NATS cannot redeliver it, and
     * its ack() or reject() deletes it from the stream. Left out, such a copy was lost with the original: with
     * `messenger:failed:retry <id>` and a handler that failed again, retry_via=nak or nats mode left 0 messages stored.
     */
    private function isRetryNatsRedeliversItself(Envelope $envelope): bool
    {
        if (!$this->isSymfonyRetry($envelope) || self::listedSequence($envelope) !== null) {
            return false;
        }

        if ($this->configuration->retryHandler() === RetryHandler::NATS) {
            return true;
        }

        if ($this->configuration->retryVia() !== RetryVia::NAK) {
            return false;
        }

        $delivery = $envelope->last(TransportMessageIdStamp::class);

        return $delivery !== null && !$this->isTheLastDelivery(TypeCoercion::stringValue($delivery->getId()));
    }

    private function resolvePublishSubject(Envelope $envelope): string
    {
        $stamp = $envelope->last(NatsSubjectStamp::class);
        if ($stamp !== null && $this->consumerReads($stamp->subject)) {
            return $stamp->subject;
        }

        $received = $envelope->last(NatsReceivedSubjectStamp::class);
        if ($received !== null && $this->isSymfonyRetry($envelope)) {
            return $received->subject;
        }

        return $this->topic;
    }

    /**
     * The durable consumer's filters: the topic, then `additional_subjects`.
     *
     * @return non-empty-list<string>
     */
    private function consumerFilterSubjects(): array
    {
        return [$this->topic, ...$this->configuration->additionalSubjects()];
    }

    private function consumerReads(string $subject): bool
    {
        return self::matchedByOneOf($this->consumerFilterSubjects(), $subject);
    }

    /**
     * Whether one of the filters matches $subject, which may be a filter itself ({@see subjectMatches()}).
     *
     * @param array<string> $filters
     */
    private static function matchedByOneOf(array $filters, string $subject): bool
    {
        foreach ($filters as $filter) {
            if (self::subjectMatches($filter, $subject)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The filters setup() writes: the configured ones and those the consumer already has, so that a process with
     * another configuration does not narrow it. A filter that another one covers is left out, as JetStream refuses
     * overlapping filters.
     *
     * A JetStream before NATS 2.10, which the stream it returned tells ({@see jetStreamPredatesFilterSubjects()}), gets
     * the configured filter alone, the topic, as 5.14.0 sent it: setup() refuses additional_subjects there, its
     * consumer has one filter at most, and it takes a changed one. The union could have two entries, in
     * `filter_subjects`, which such a JetStream ignores: on nats-server 2.9.25 client 2.30.1 left the consumer
     * unfiltered, and client 2.32.0 and later refuse it. On a leaf node under jetstream_domain that is the
     * hub's JetStream, not the connected server: a leaf node of 2.9 in front of a hub of 2.10 or later gets the union.
     *
     * @param bool $jetStreamBeforeFilterSubjects What {@see jetStreamPredatesFilterSubjects()} said of the stream
     *
     * @return list<string>
     */
    private function filterSubjectsKeepingThoseOf(?ConsumerInfo $existingConsumer, bool $jetStreamBeforeFilterSubjects): array
    {
        $filters = $this->consumerFilterSubjects();
        if ($existingConsumer === null || $jetStreamBeforeFilterSubjects) {
            return $filters;
        }

        $filters = array_unique([...$filters, ...self::filterSubjectsOf($existingConsumer)]);

        return array_values(array_filter($filters, static function (string $filter) use ($filters): bool {
            foreach ($filters as $other) {
                if ($other !== $filter && self::subjectMatches($other, $filter)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @return array<string>
     */
    private static function filterSubjectsOf(ConsumerInfo $consumerInfo): array
    {
        $config = is_array($consumerInfo->raw['config'] ?? null) ? $consumerInfo->raw['config'] : [];
        $filterSubjects = $config['filter_subjects'] ?? null;
        if (is_array($filterSubjects) && $filterSubjects !== []) {
            return array_map(TypeCoercion::stringValue(...), $filterSubjects);
        }

        $filterSubject = TypeCoercion::stringValue($config['filter_subject'] ?? '');

        return $filterSubject === '' ? [] : [$filterSubject];
    }

    /**
     * Whether this is the last delivery the consumer's max_deliver allows: NATS does not redeliver the message after
     * it, whatever the NAK says, and publishes the MAX_DELIVERIES advisory instead. The deliveries so far come from
     * the delivery's reply subject, and the limit is the one the server enforces ({@see consumersMaxDeliver()}).
     * False without a limit, and for a token that is no JetStream reply subject.
     *
     * Up to 5.9.0 the limit was the max_deliver option. A consumer whose limit was not the option's lost a retry: the
     * option raised (or left unset, the default) without running setup, or another configuration's setup on the
     * same consumer. With the option at 5 on a consumer limited to 3, or unset on one limited to 3, and max_retries 4,
     * the retry of the third delivery was NAKed, NATS redelivered nothing, and the message was gone: 3 handler runs,
     * no failure-transport copy (measured on nats-server 2.15.2).
     */
    private function isTheLastDelivery(string $id): bool
    {
        $delivered = JsMessageMetadata::fromMessage($this->buildAckMessage($id))?->numDelivered;
        if ($delivered === null) {
            return false;
        }

        $maxDeliver = $this->consumersMaxDeliver();

        return $maxDeliver !== null && $delivered >= $maxDeliver;
    }

    /**
     * The max_deliver the server enforces for this transport's consumer, null for no limit.
     *
     * A consumer info request gives it, made at the first retry that needs it and again once the answer is older
     * than {@see CONSUMER_MAX_DELIVER_TTL}: one request a minute at most, made only while deliveries fail with
     * retry_via=nak. So a change of the consumer's limit is seen within a minute. A consumer whose limit is not the
     * max_deliver option's is followed, and logged once, since that limit is the one NATS applies: the option takes
     * effect only once setup writes it to the consumer.
     *
     * setup()'s own answer is not taken: another configuration's setup on the same consumer can change its limit right
     * after, as happens when two processes start, and the first retry usually comes later than that.
     *
     * A user who may not ask for consumer info gets the request refused at once (client 2.30.0): the last value read,
     * or the option when there is none, decides, the refusal is logged once, and the consumer is not asked again until
     * the connection is replaced or closed, as the permission is the user's. A JetStream error, such as a consumer
     * that does not exist, a read that fails on the connection, as during a server restart, and one that gets no answer
     * within request_timeout leave the same value to decide for this retry only, with the same single warning, and the
     * next retry asks again.
     *
     * Up to 5.11.0 a read that failed on the connection or timed out made the send of the retry fail, which stopped
     * the worker, so that no retry was decided on a guess. That lost the very delivery it was meant to protect: the
     * read decides only the retry of what may be the last delivery max_deliver allows, and NATS redelivers nothing
     * after that one, ack_wait or not, so a stopped worker lost it with no failure-transport copy, and with batching
     * above 1 each stop also cost the messages behind it in the batch a delivery without a handler run (measured on
     * nats-server 2.15.3 and 2.10.29). A fallback loses that delivery only when the value it falls back on is wrong,
     * and when the connection really is gone, the NAK or the copy that follows fails and stops the worker as before.
     *
     * The first form of 5.9.1 took any failure for the refusal, a failed dial during a server restart included, and
     * stopped asking on a connection that was fine: after a restart the option decided later retries of last
     * deliveries, and with an option that was not the consumer's limit they were NAKed and lost. So only a refusal
     * stops the asking, and any other exception, such as a protocol error or one that is not the client's, propagates.
     */
    private function consumersMaxDeliver(): ?int
    {
        $known = $this->consumersMaxDeliver;
        $stale = $known === null || $this->monotonicSeconds() - $known['at'] >= self::CONSUMER_MAX_DELIVER_TTL;
        if ($stale && !$this->consumerUnreadableOnThisConnection) {
            try {
                $this->rememberConsumersMaxDeliver(
                    $this->awaitOnConnection(fn (): Future => $this->jetStream()->getConsumer($this->streamName, $this->configuration->consumer())),
                );
                $known = $this->consumersMaxDeliver;
            } catch (PermissionViolationException $refused) {
                $this->consumerUnreadableOnThisConnection = true;
                $this->warnThatTheConsumerCouldNotBeRead($refused, $known);
            } catch (JetStreamException $unanswered) {
                $this->warnThatTheConsumerCouldNotBeRead($unanswered, $known);
            } catch (ConnectionException|TimeoutException $unanswered) {
                $this->warnThatTheConsumerCouldNotBeRead($unanswered, $known);
            }
        }

        $option = $this->configuration->maxDeliver();
        if ($known === null) {
            return $option;
        }

        if ($known['value'] !== $option) {
            $this->warnThatTheConsumersMaxDeliverIsNotTheOptions($known['value'], $option);
        }

        return $known['value'];
    }

    /**
     * Keeps the max_deliver a consumer info reports, as the one the server enforces now. NATS reports -1 for a
     * consumer without a limit.
     */
    private function rememberConsumersMaxDeliver(ConsumerInfo $consumerInfo): void
    {
        $this->consumersMaxDeliver = [
            'value' => $consumerInfo->maxDeliver(),
            'at' => $this->monotonicSeconds(),
        ];
    }

    /**
     * Logs, once per transport object, that the consumer could not be read for its max_deliver
     * ({@see consumersMaxDeliver()}).
     *
     * @param array{value: int|null, at: float}|null $known
     */
    private function warnThatTheConsumerCouldNotBeRead(\Throwable $failure, ?array $known): void
    {
        if (!$this->firstReportOf('consumer-unreadable')) {
            return;
        }

        $this->logger?->warning(sprintf(
            'retry_via=nak on stream "%s": consumer "%s" could not be read for its max_deliver (%s), so %s tells which'
            . ' delivery is the last one.%s',
            $this->streamName,
            $this->configuration->consumer(),
            $failure->getMessage(),
            $known !== null
                ? 'the value read before (' . self::describeMaxDeliver($known['value']) . ')'
                : 'the max_deliver option (' . self::describeMaxDeliver($this->configuration->maxDeliver()) . ')',
            $failure instanceof PermissionViolationException
                ? sprintf(' Let this user ask for consumer info (%s).', $failure->getSubject())
                : ' It is asked again at the next retry.',
        ));
    }

    /**
     * Logs, once per transport object, that the consumer's max_deliver is not the option's ({@see consumersMaxDeliver()}).
     */
    private function warnThatTheConsumersMaxDeliverIsNotTheOptions(?int $consumers, ?int $option): void
    {
        if (!$this->firstReportOf('max-deliver-mismatch')) {
            return;
        }

        $this->logger?->warning(sprintf(
            'retry_via=nak on stream "%s": consumer "%s" has max_deliver %s and the max_deliver option is %s. The'
            . ' transport follows the consumer, whose limit NATS applies. Run messenger:setup-transports to give the'
            . ' consumer the option\'s value.',
            $this->streamName,
            $this->configuration->consumer(),
            self::describeMaxDeliver($consumers),
            self::describeMaxDeliver($option),
        ));
    }

    /**
     * Whether the warning $name is logged now: true the first time this transport object asks, false after that.
     */
    private function firstReportOf(string $name): bool
    {
        if (isset($this->reportedOnce[$name])) {
            return false;
        }

        $this->reportedOnce[$name] = true;

        return true;
    }

    private static function describeMaxDeliver(?int $maxDeliver): string
    {
        return $maxDeliver === null ? 'unset (no limit)' : (string) $maxDeliver;
    }

    /**
     * Logs a warning, the first time {@see send()} leaves out the copy Symfony's retry sends, that Symfony's retry
     * strategy is on for this transport in nats mode, where it has no effect (#94).
     *
     * FrameworkBundle gives every transport max_retries: 3, and the README asks for max_retries: 0 in nats mode, in
     * a paragraph that is easy to miss. With retries on, Symfony logs every failure as a retry it never makes
     * ("Sending for retry #1"), dispatches WorkerMessageRetriedEvent for it, and never treats the message as failed
     * for good, so a failure transport never receives it; up to 5.7.1, on Symfony Messenger 7.4.22 / 8.1.10 and
     * later, the message was lost after its first failure (#90).
     *
     * A strategy that does not retry (max_retries: 0, or one of its own that says no) sends no copy, so the first
     * copy left out proves that retries are on: no configuration is read and nothing is guessed, whether
     * retry_handler comes from the transport's options or from a DSN in an environment variable. Once per
     * transport object, so a worker logs it once rather than for every failure, through the logger the transport
     * was given; without one nothing is logged.
     */
    private function warnThatSymfonysRetryStrategyIsOn(): void
    {
        if (!$this->firstReportOf('symfonys-retry-strategy')) {
            return;
        }

        $this->logger?->warning(sprintf(
            'retry_handler=nats on stream "%s", subject "%s": Symfony\'s retry strategy retried a message that NATS'
            . ' redelivers itself. Set max_retries: 0 on this transport (Symfony still retries a'
            . ' RecoverableExceptionInterface), or have NATS carry out Symfony\'s retries with retry_handler: symfony'
            . ' and retry_via: nak (README, "Retry Handler Behavior").',
            $this->streamName,
            $this->topic,
        ));
    }

    /**
     * Logs a warning, once per transport object, when symfony mode has a positive nak_delay, which has no effect
     * there (#117): only {@see sendNak()} reads {@see NatsTransportConfiguration::nakDelayMs()}, and only nats
     * mode reaches it, through {@see handleFailedDelivery()} and through the NAK of a retry nats mode left out
     * ({@see nakForRetry()}). Symfony mode TERMs a failed message instead, and Symfony's own retry strategy times
     * its retry.
     *
     * Called from {@see get()} (a worker) and from {@see setup()}, guarded there the same as
     * {@see warnIfNatsModeLosesWhatMaxDeliverStops()}: not when auto_setup runs setup() for a send. A send is not
     * provisioning and never calls this on its own, for the same reason that guard exists - the transport is
     * built once per request under PHP-FPM, and a warning at every send would repeat on every such request.
     */
    private function warnIfNakDelayHasNoEffect(): void
    {
        if ($this->configuration->nakDelayMs() === 0 || $this->configuration->retryHandler() !== RetryHandler::SYMFONY || !$this->firstReportOf('nak-delay-without-effect')) {
            return;
        }

        $this->logger?->warning(sprintf(
            'nak_delay=%s on stream "%s", subject "%s" has no effect with retry_handler: symfony: the transport'
            . ' TERMs a failed message, and Symfony\'s retry strategy times its retry. Remove nak_delay, or use'
            . ' retry_handler: nats.',
            $this->configuration->nakDelayMs() / 1000,
            $this->streamName,
            $this->topic,
        ));
    }

    /**
     * Pulls and decodes a batch of envelopes from JetStream.
     *
     * Fetches up to {@see NatsTransportConfiguration::batching()} messages with the
     * configured timeout. Symfony's Worker passes Messenger's fetch size from Messenger 8.1 on; it is not
     * used here, because {@see NatsTransportConfiguration::batching()} decides the pull and a larger pull
     * waits up to {@see NatsTransportConfiguration::maxBatchTimeoutMs()} for its messages. A pull that found
     * no messages (JetStream status 408, or 404) is an
     * empty result, and so is one the server did not answer, though the next operation then checks
     * the connection first, unless ping_after_idle is 0. A missing consumer or stream does not report
     * 404 but 503, or 409 when the consumer is deleted mid-pull, and without auto_setup get() fails over
     * that JetStreamException.
     * A message without a reply (ack) subject is skipped (it can be neither acknowledged nor
     * rejected), and a marker of the server ({@see isMarker()}) is TERMed and not decoded. Every other
     * message goes to the serializer, one with an empty body too. A header whose name is a decimal integer, such as
     * `1`, is not passed to the serializer, whose decode() takes string names. A message the serializer
     * cannot decode (a MessageDecodingFailedException) is handled as Symfony's own transports handle it:
     * from Symfony Messenger 8.1 on it goes on as the decoding failure, which the worker handles and
     * fails; before 8.1 it is TERMed and the decode error thrown ({@see termAndThrow()}). Any other
     * exception of the serializer propagates, and the message is left for redelivery.
     *
     * With auto_setup enabled, a 404, 409 or 503 (see {@see recoverFromFetchFailure()} for why
     * all three) first triggers one re-provisioning attempt and a second pull. A 409 with which the
     * server ended the pull itself, "Server Shutdown" or "Leadership Change", is an empty batch
     * instead, in either mode ({@see pullEndedByTheServer()}). So is a 503 from a server that is going
     * away, in a graceful stop or lame duck mode, or from a cluster while the consumer's leader changes,
     * which the client's diagnosis of the 503 tells from a missing consumer
     * ({@see pullMetAServerGoingAwayOrALeaderChange()}, #106, #201). A 503 whose diagnosis finds the consumer is empty
     * only until such pulls in a row have lasted three times request_timeout: then it throws a TransportException that
     * names the pull subject nothing serves, as an account import that leaves out `CONSUMER.MSG.NEXT` causes
     * ({@see continueTheRunOfPullsThatFoundTheConsumer()}, #216).
     * With creds_file, a pull the server ended at the expiry of the JWT the connection logged in with
     * (`User Authentication Expired`) is an empty batch too while the file holds a JWT that has not expired, which the
     * next connection logs in with ({@see pullEndedByAnExpiryTheFileRenewed()}).
     *
     * A pull the server refuses because the connection is at its subscription limit fails with a
     * TransportException that names the stream, the consumer and the limit ({@see fetchBatchMessages()}). So does
     * a pull the server refuses because the connection's user may not pull from the consumer, naming the subject
     * the user needs to publish to (#130).
     *
     * Any other failure before the messages are decoded - of the dial, of setup() with auto_setup, of the check of
     * the stream, of the pull - is a TransportException too, with the message of the exception it failed with and that
     * exception as its previous one (#249). That type decides what a worker does from Symfony Messenger 8.2 on: with
     * a `cooldown_strategy` on the transport it leaves the transport alone for a while and goes on with its others,
     * and any other exception ends it.
     *
     * Each envelope carries its delivery token in a TransportMessageIdStamp, and in nats mode a
     * {@see ReceivedInNatsModeStamp} with the same token as well, by which
     * {@see EventListener\AddUnrecoverableFailureStampListener} tells the deliveries whose failure this
     * mode reads from those of other receivers (#125).
     *
     * The fetch size is declared in a comment, as ReceiverInterface declares it until Symfony 9, and never as
     * a real parameter: a real one would stop a subclass that overrides get(): iterable from loading.
     *
     * @param int $fetchSize Messenger's best-effort hint, since Messenger 8.1; not used (see above).
     *
     * @return iterable<Envelope>
     *
     * @throws TransportException If the connection, auto_setup, the check of the stream or the pull fails (#249): among
     *                            others because the connection is at its subscription limit, or because
     *                            its user may not pull from the consumer, or because its pulls got 503 while the
     *                            consumer exists for three times request_timeout in a row.
     */
    public function get(/* int $fetchSize = 1 */): iterable // @phpstan-ignore parameter.notFound (declared in a comment, as ReceiverInterface declares it until Symfony 9)
    {
        $this->warnIfNakDelayHasNoEffect();

        try {
            $messages = $this->pull();
        } catch (TransportException $failure) {
            throw $failure;
        } catch (\RuntimeException $failure) {
            // The client's exceptions and setup()'s. Not \Throwable: a LogicException or a TypeError is a bug, which a
            // cooldown would hide behind a warning. The decode loop below stays outside, so an exception of the
            // serializer leaves get() as it was thrown (#126).
            throw new TransportException($failure->getMessage(), 0, $failure);
        }

        foreach ($messages as $message) {
            // A delivered message without a reply (ack) subject can neither be acknowledged
            // nor rejected, so an envelope built from it could never be completed by the
            // worker. Skip it rather than yield an envelope with an unusable transport id.
            // (Pull-delivered JetStream data messages always carry an ack subject.)
            $replyTo = $message->replyTo;
            if ($replyTo === null || $replyTo === '') {
                continue;
            }

            // fromWireBlock() reads a message without headers (null, or an empty block) as no headers.
            $headers = self::stringNamedHeaders(NatsHeaders::fromWireBlock($message->rawHeaders));

            // A marker is no message of the application. Left unsettled, JetStream would deliver it again every
            // ack_wait, so it is TERMed, whatever the retry handler.
            if (self::isMarker($message->payload, $headers)) {
                $this->sendTerm($replyTo);

                continue;
            }

            $encoded = ['body' => $message->payload, 'headers' => $headers, 'extra' => ['subject' => $message->subject]];
            try {
                $decoded = $this->serializer->decode($encoded);
            } catch (MessageDecodingFailedException $e) {
                if (!$this->messengerPassesOnDecodeFailures()) {
                    $this->termAndThrow($replyTo, $e);
                }

                // From Symfony Messenger 8.1 on, as its own transports do: the failure goes on as a message, which
                // the worker handles and fails, so that the retry strategy and the failure transport deal with it (in
                // nats mode its settling is a TERM, see isAMessageNatsModeCannotDecode()).
                $decoded = self::decodingFailure($encoded, $e);
            }

            // The stamps go on in one with(), which clones the envelope once for every delivery.
            $stamps = [new TransportMessageIdStamp($replyTo)];
            if ($this->configuration->additionalSubjects() !== []) {
                $stamps[] = new NatsReceivedSubjectStamp($message->subject);
            }
            if ($this->configuration->retryHandler() === RetryHandler::NATS) {
                // Only nats mode reads what AddUnrecoverableFailureStampListener says about a failure of the handlers,
                // so the listener classifies the deliveries marked so, and leaves other receivers' envelopes alone.
                $stamps[] = new ReceivedInNatsModeStamp($replyTo);
            }

            // Before the yield: the worker handles the message while this generator stands there.
            $this->startWakingTheEventLoop();

            yield $this->withDeliveryCountAsRetryCount($decoded->with(...$stamps), $message);
        }
    }

    /**
     * Has the event loop wake up once a second from now on, so that Symfony's keepalive alarm is handled in time
     * while a message handler waits on something asynchronous (#251). Does nothing when the timer runs already.
     *
     * The timer's callback is empty because waking up is all it is for. PHP runs a signal handler only once it is
     * back in PHP code. With Revolt's StreamSelectDriver a signal ends the wait, but the loop call of the `event`
     * extension, whose driver Revolt takes by itself when the extension is loaded, returns only when the loop has
     * something to do. One long wait there held the SIGALRM handler back until it was over, so {@see keepalive()} was
     * not called and the message was delivered again after ack_wait. The timer bounds that delay to a second.
     *
     * It is unreferenced, so it never keeps the loop running, and its callback is static, so it does not hold this
     * transport. {@see close()} and the destructor end it.
     */
    private function startWakingTheEventLoop(): void
    {
        $this->wakeUpTimer ??= EventLoop::unreference(EventLoop::repeat(1, static function (): void {}));
    }

    /**
     * Ends the timer of {@see startWakingTheEventLoop()}, if there is one. The next message starts another.
     */
    private function stopWakingTheEventLoop(): void
    {
        if ($this->wakeUpTimer !== null) {
            EventLoop::cancel($this->wakeUpTimer);
            $this->wakeUpTimer = null;
        }
    }

    /**
     * What get() asks the server before it decodes: provisions with auto_setup, checks the stream before a worker's
     * first pull, pulls, and decides what a failed pull means.
     *
     * Apart from get() so that get() can turn what fails here, and only here, into Symfony's TransportException
     * (#249). The exceptions stay the client's within this method, since its own catches tell them apart.
     *
     * @return list<NatsMessage> The pulled messages, none for a pull that reads as empty.
     */
    private function pull(): array
    {
        $this->autoSetupIfEnabled();
        // A worker is the process that sends Symfony's delayed retries, so it checks before its first pull.
        $this->assertTheStreamKeepsDelayedMessages(null);

        try {
            $this->pullFoundTheConsumer = false;

            return $this->fetchBatchMessages();
        } catch (JetStreamException $exception) {
            return $this->recoverFromFetchFailure($exception) ?? [];
        } catch (ConnectionException $exception) {
            if (!$this->pullEndedByAnExpiryTheFileRenewed($exception)) {
                throw $exception;
            }

            return [];
        } finally {
            // A pull that ended any other way than with a 503 whose question found the consumer (messages, an empty
            // pull, another status, an exception) ends the run of such pulls (#216).
            if (!$this->pullFoundTheConsumer) {
                $this->consumerFoundSince = null;
            }
        }
    }

    /**
     * With retry_via=nak, gives a redelivered message the retry count Symfony's retry strategy reads: the count it
     * was published with, plus the deliveries before this one.
     *
     * NATS redelivers the message as it was published, so without this every failure is Symfony's first: the
     * multiplier never applies and max_retries never ends the retries (#109). The deliveries come from the
     * delivery's reply subject, so a delivery nobody settled (a crashed worker, an ack_wait that ran out) counts
     * as a retry too. A message published with a count, such as a retry copy from retry_via=copy that a worker
     * with retry_via=nak receives after a change of the option, has made those retries already, so they are
     * added rather than replaced: taking the higher of the two would hold the count while the deliveries catch
     * up, repeating one delay and allowing that many retries more.
     */
    private function withDeliveryCountAsRetryCount(Envelope $envelope, NatsMessage $message): Envelope
    {
        if ($this->configuration->retryVia() !== RetryVia::NAK) {
            return $envelope;
        }

        $delivered = JsMessageMetadata::fromMessage($message)?->numDelivered;
        if ($delivered === null || $delivered <= 1) {
            return $envelope;
        }

        return $envelope->with(new RedeliveryStamp(RedeliveryStamp::getRetryCountFromEnvelope($envelope) + $delivered - 1));
    }

    /**
     * Keeps the headers of a received message whose name is a string, as the serializer's decode() takes
     * string names.
     *
     * The client returns a header name that is a decimal integer, such as `1` or `-5`, as an int key, since PHP
     * stores such array keys as integers, so no string key can hold it, and any publisher can send such a header.
     * Symfony's serializers use only the type and stamp headers and this transport's use none, while a
     * serializer that relies on string names fails on such a name, and get() then rejects the message.
     *
     * @param array<int|string, string> $headers A map from {@see NatsHeaders::fromWireBlock()}.
     *
     * @return array<string, string>
     */
    private static function stringNamedHeaders(array $headers): array
    {
        return array_filter($headers, static fn (int|string $name): bool => is_string($name), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Whether a message read from the stream is a marker (ADR-43): an empty body with a `Nats-Marker-Reason` header,
     * whatever its value. NATS 2.11 and later can store one in place of the last message of a subject that the
     * stream's max age removed, with `subject_delete_marker_ttl` set on the stream. An empty body without the header
     * is a message like any other: a serializer may encode a message to it, as Protobuf does one whose fields all have
     * their default value (#245).
     *
     * @param array<string, string> $headers
     */
    private static function isMarker(string $payload, array $headers): bool
    {
        return $payload === '' && isset($headers['Nats-Marker-Reason']);
    }

    /**
     * Lists the messages the consumer has still to handle, oldest first, without consuming them: Symfony's
     * `messenger:show` and `messenger:failed:show`, `messenger:failed:remove` and `messenger:failed:retry` read them so.
     *
     * One consumer info read gives the consumer's ack floor (`ack_floor.stream_seq`, below which every message is
     * acknowledged) and its filters, the live ones, not this configuration's (a consumer without a filter takes the
     * whole stream). Each filter is walked from the floor on with the leader's `$JS.API.STREAM.MSG.GET` (one request per
     * message, on any stream, without `allow_direct`), and the walks are merged in stream order, up to $limit messages.
     * Nothing about the consumer changes: no delivery, no count. The delayed messages of scheduled_messages wait on
     * `{topic}.delayed.<uuid>`, which no filter of the transport takes, so they are not listed.
     *
     * Lazy: each message is read when the caller asks for it, so `messenger:failed:remove --all`, which deletes each one
     * as it goes, reads on from the one it deleted, and a limit stops the reads.
     *
     * What is listed is what lies above the floor, which is more than Doctrine lists (only what nobody is handling): on a
     * limits or interest stream a message acknowledged out of order above the floor is listed too, and so is one a worker
     * is handling at that moment. Consumer info carries no per-message state, so nothing better is cheap.
     *
     * Each envelope carries its stream sequence as its id, in a TransportMessageIdStamp, and in a
     * {@see ListedFromStreamStamp}, by which ack() and reject() delete it instead of settling a delivery; with
     * additional_subjects also the {@see NatsReceivedSubjectStamp} of its subject. None of a delivery's: no
     * ReceivedInNatsModeStamp, and no retry count from a delivery count. A message the serializer cannot decode is
     * handled as get() and Symfony's own transports handle it ({@see listedEnvelope()}), and a marker of the server
     * ({@see isMarker()}), which get() TERMs, is not listed.
     *
     * @param int|null $limit The most messages to list; null for all of them, and below 1 for none
     *
     * @return iterable<Envelope>
     *
     * @throws TransportException When the consumer does not exist, or the user may not ask for its info or read the
     *                            stream's messages (naming the subject to grant)
     */
    public function all(?int $limit = null): iterable
    {
        if ($limit !== null && $limit < 1) {
            return;
        }

        $this->autoSetupIfEnabled();
        [$floor, $filters] = $this->consumersFloorAndFilters();

        // A walk for each filter, with the next message it takes; a walk that found none is done.
        $walks = [];
        foreach ($filters as $filter) {
            $message = $this->nextStoredMessage($filter, $floor + 1);
            if ($message !== null) {
                $walks[] = ['filter' => $filter, 'message' => $message];
            }
        }

        $listed = 0;
        while ($walks !== []) {
            usort($walks, static fn (array $one, array $other): int => $one['message']->sequence <=> $other['message']->sequence);
            ['filter' => $filter, 'message' => $message] = $walks[0];

            $envelope = $this->listedEnvelope($message->sequence, $message->subject, $message->payload, $message->rawHeaders);
            if ($envelope !== null) {
                yield $envelope;

                if (++$listed === $limit) {
                    return;
                }
            }

            // Read once the caller asks for more, past the message just listed, which it may have deleted meanwhile.
            $following = $this->nextStoredMessage($filter, $message->sequence + 1);
            if ($following === null) {
                array_shift($walks);
            } else {
                $walks[0]['message'] = $following;
            }
        }
    }

    /**
     * Reads one message the consumer has still to handle by its id, the stream sequence {@see all()} gives, with the
     * stamps all() gives it.
     *
     * The id is an int, or a string of decimal digits without a sign, spaces or a leading zero, as all() writes it.
     * Anything else is no id of this transport's and gives null, which Symfony reports as "not found": among others the
     * delivery token a TransportMessageIdStamp of get() holds, which no Symfony command passes here. Null as well when
     * the message is at or below the consumer's ack floor (handled), is no longer stored, or is on a subject no filter
     * of the consumer takes, such as another transport's on the same stream, and for a marker of the server.
     *
     * @throws TransportException When the consumer does not exist, or the user may not ask for its info or read the
     *                            stream's messages (naming the subject to grant)
     */
    public function find(mixed $id): ?Envelope
    {
        $sequence = self::streamSequenceOf($id);
        if ($sequence === null) {
            return null;
        }

        $this->autoSetupIfEnabled();
        [$floor, $filters] = $this->consumersFloorAndFilters();
        if ($sequence <= $floor) {
            return null;
        }

        try {
            $message = $this->awaitOnConnection(fn (): Future => $this->jetStream()->getStreamMessage($this->streamName, $sequence));
        } catch (JetStreamException $exception) {
            if (self::foundNoMessage($exception)) {
                return null;
            }

            throw $exception;
        } catch (PermissionViolationException $refused) {
            throw $this->readingRefused($refused);
        }

        if (!self::matchedByOneOf($filters, $message->subject)) {
            return null;
        }

        return $this->listedEnvelope($sequence, $message->subject, $message->payload, $message->rawHeaders);
    }

    /**
     * The stream sequence an id of {@see find()} names: a positive int, or a string of decimal digits without a sign,
     * spaces or a leading zero that fits an int. Null for anything else.
     */
    private static function streamSequenceOf(mixed $id): ?int
    {
        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }

        // filter_var() alone would take a sign and surrounding spaces.
        if (!is_string($id) || preg_match('/\A[1-9][0-9]*\z/', $id) !== 1) {
            return null;
        }

        $sequence = filter_var($id, FILTER_VALIDATE_INT);

        return is_int($sequence) ? $sequence : null;
    }

    /**
     * The consumer's ack floor, the stream sequence at and below which every message is acknowledged, and its filters
     * (`>` for a consumer without one), from one consumer info read, for {@see all()} and {@see find()}.
     *
     * No client release up to 2.43.0 has a reader for the floor, so it is read from the raw info.
     *
     * @return array{int, non-empty-list<string>}
     *
     * @throws TransportException When the stream or the consumer does not exist, or the user may not ask for the
     *                            consumer's info
     */
    private function consumersFloorAndFilters(): array
    {
        try {
            $consumer = $this->awaitOnConnection(fn (): Future => $this->jetStream()->getConsumer($this->streamName, $this->configuration->consumer()));
        } catch (PermissionViolationException $refused) {
            throw $this->readingRefused($refused);
        } catch (JetStreamException $missing) {
            if ($missing->getCode() !== 404) {
                throw $missing;
            }

            throw new TransportException(sprintf(
                'Cannot read the messages of NATS stream "%s", consumer "%s": %s. Run messenger:setup-transports to create the stream and its consumer.',
                $this->streamName,
                $this->configuration->consumer(),
                $missing->getMessage(),
            ), previous: $missing);
        }

        $ackFloor = is_array($consumer->raw['ack_floor'] ?? null) ? $consumer->raw['ack_floor'] : [];
        $filters = $consumer->filterSubjects();

        return [TypeCoercion::intValue($ackFloor['stream_seq'] ?? 0), $filters === [] ? ['>'] : $filters];
    }

    /**
     * The first message stored at or after $sequence on a subject $filter takes, or null when there is none.
     *
     * @throws TransportException When the user may not read the stream's messages
     */
    private function nextStoredMessage(string $filter, int $sequence): ?StoredMessage
    {
        try {
            return $this->awaitOnConnection(fn (): Future => $this->jetStream()->getNextMessageForSubject($this->streamName, $filter, $sequence));
        } catch (JetStreamException $exception) {
            if (self::foundNoMessage($exception)) {
                return null;
            }

            throw $exception;
        } catch (PermissionViolationException $refused) {
            throw $this->readingRefused($refused);
        }
    }

    /**
     * Whether a stream read found no message: 404 with err_code 10037. A 404 for a stream that does not exist (10059)
     * is not that.
     */
    private static function foundNoMessage(JetStreamException $exception): bool
    {
        return $exception->getCode() === 404 && $exception->getErrCode() === self::JS_ERR_NO_MESSAGE_FOUND;
    }

    /**
     * The TransportException for a consumer info or stream read the server refused for lack of permission, naming the
     * subject to grant, as a refused pull does (#130).
     */
    private function readingRefused(PermissionViolationException $refused): TransportException
    {
        return new TransportException(sprintf(
            'Cannot read the messages of NATS stream "%s", consumer "%s". Grant this user permission to publish to "%s".',
            $this->streamName,
            $this->configuration->consumer(),
            $refused->getSubject(),
        ), previous: $refused);
    }

    /**
     * The envelope of a message read from the stream by {@see all()} or {@see find()}, or null for a marker of the
     * server ({@see isMarker()}), which get() TERMs.
     *
     * A message the serializer cannot decode (a MessageDecodingFailedException) is handled as get() and Symfony's own
     * transports handle it: from Symfony Messenger 8.1 on it is listed as the decoding failure, whose `messenger:show`
     * says "The message could not be decoded"; before 8.1 it is deleted from the stream and the decode error thrown, as
     * Doctrine's all() and find() do on 7.4 ({@see deleteListedMessageAndThrow()}), so the next listing shows the rest.
     * Any other exception of the serializer propagates.
     *
     * An envelope with a DeduplicationIdStamp also gets a {@see CopiedFromStreamStamp} naming this stream and the
     * sequence, in place of any an earlier listing left, so that the copy a skip or a redispatch sends of it gets a
     * Nats-Msg-Id of its own ({@see natsMessageId()}, #230). So does a decoding failure, whatever it carries: its
     * deduplication id may be inside its encoded payload, where the transport cannot read it, and a redispatch decodes
     * that payload and sends the message with the id of its first send (#232).
     */
    private function listedEnvelope(int $sequence, string $subject, string $payload, ?string $rawHeaders): ?Envelope
    {
        $headers = self::stringNamedHeaders(NatsHeaders::fromWireBlock($rawHeaders));
        if (self::isMarker($payload, $headers)) {
            return null;
        }

        $encoded = ['body' => $payload, 'headers' => $headers, 'extra' => ['subject' => $subject]];
        try {
            $decoded = $this->serializer->decode($encoded);
        } catch (MessageDecodingFailedException $e) {
            if (!$this->messengerPassesOnDecodeFailures()) {
                $this->deleteListedMessageAndThrow($sequence, $e);
            }

            $decoded = self::decodingFailure($encoded, $e);
        }

        $stamps = [new TransportMessageIdStamp((string) $sequence), new ListedFromStreamStamp($sequence)];
        if ($this->configuration->additionalSubjects() !== []) {
            $stamps[] = new NatsReceivedSubjectStamp($subject);
        }

        // Only an envelope with a deduplication id gets a Nats-Msg-Id built from its stamps, and a worker of a release
        // without the class cannot decode a message that carries it with Symfony's PhpSerializer (#230). A decoding
        // failure gets it whatever it carries: the id may be inside its payload, where the transport cannot read it,
        // and the redispatch sends the decoded message with the failure's stamps (#232).
        if ($decoded->last(DeduplicationIdStamp::class) !== null || $decoded->getMessage() instanceof MessageDecodingFailedException) {
            $decoded = $decoded->withoutAll(CopiedFromStreamStamp::class);
            $stamps[] = new CopiedFromStreamStamp($this->streamName, $sequence);
        }

        return $decoded->with(...$stamps);
    }

    /**
     * Before Symfony Messenger 8.1: deletes a listed message that cannot be decoded, and throws the decode error. A
     * delete that fails never replaces the decode error, the cause an operator needs.
     */
    private function deleteListedMessageAndThrow(int $sequence, MessageDecodingFailedException $failure): never
    {
        try {
            $this->deleteListedMessage($sequence);
        } catch (\Throwable) {
            // The decode error below is the failure to report.
        }

        throw $failure;
    }

    /**
     * The stream sequence of an envelope {@see all()} or {@see find()} read, which ack() and reject() delete, for which
     * keepalive() sends nothing, and which send() never takes for a delivery; null for any other envelope. It has to
     * carry a {@see ListedFromStreamStamp}, and its last TransportMessageIdStamp has to hold the same sequence: a copy
     * send() made of it has an id of its own.
     */
    private static function listedSequence(Envelope $envelope): ?int
    {
        $listed = $envelope->last(ListedFromStreamStamp::class);
        if ($listed === null) {
            return null;
        }

        $id = TypeCoercion::stringValue($envelope->last(TransportMessageIdStamp::class)?->getId());

        return $id === (string) $listed->sequence ? $listed->sequence : null;
    }

    /**
     * Deletes a message {@see all()} or {@see find()} read from the stream, by its sequence (`$JS.API.STREAM.MSG.DELETE`):
     * the ack() and reject() of a listed envelope, in every mode and whatever retry_via says.
     *
     * The consumer goes on without it: a message it holds ack-pending leaves its count, and the late ACK of that delivery
     * still succeeds; one it has not delivered yet is never delivered (measured on nats-server 2.10.29 and 2.14.10, on
     * limits and work-queue streams). A message that is no longer stored (err_code 10043), deleted by another process
     * or handled on a work-queue stream, counts as deleted, as Doctrine's delete of a row that is gone. A stream with
     * deny_delete (the stream_deny_delete option) refuses every delete; that, a refusal for lack of permission and a
     * delete the server did not confirm are TransportExceptions, and the message stays.
     *
     * @throws TransportException If the stream refuses the delete
     */
    private function deleteListedMessage(int $sequence): void
    {
        try {
            $deleted = $this->awaitOnConnection(fn (): Future => $this->jetStream()->deleteMessage($this->streamName, $sequence));
        } catch (JetStreamException $refused) {
            if ($refused->getErrCode() === self::JS_ERR_SEQUENCE_NOT_FOUND) {
                return;
            }

            if ($refused->getErrCode() !== self::JS_ERR_MESSAGE_DELETE_FAILED || !str_contains($refused->getMessage(), 'not permitted')) {
                throw $refused;
            }

            throw new TransportException(sprintf(
                'Cannot delete message %d from NATS stream "%s": the stream refuses message deletes (stream_deny_delete,'
                . ' which NATS cannot turn off on an existing stream). The message stays in the stream; a failure'
                . ' transport whose messages are removed or retried by id needs a stream without it.',
                $sequence,
                $this->streamName,
            ), previous: $refused);
        } catch (PermissionViolationException $refused) {
            throw new TransportException(sprintf(
                'Cannot delete message %d from NATS stream "%s". Grant this user permission to publish to "%s".',
                $sequence,
                $this->streamName,
                $refused->getSubject(),
            ), previous: $refused);
        }

        if (!$deleted) {
            throw new TransportException(sprintf('NATS did not confirm the delete of message %d from stream "%s".', $sequence, $this->streamName));
        }
    }

    /**
     * Sends a NAK to request redelivery in JetStream.
     *
     * When a positive nak_delay is configured, the NAK carries that delay so JetStream waits before
     * redelivering (backoff) instead of redelivering immediately.
     *
     * @param string $id The replyTo address (JetStream delivery token)
     */
    protected function sendNak(string $id): void
    {
        $message = $this->buildAckMessage($id);
        $nakDelayMs = $this->configuration->nakDelayMs();

        if ($nakDelayMs > 0) {
            $this->awaitOnConnection(fn (): Future => $this->jetStream()->nakWithDelay($message, $nakDelayMs));

            return;
        }

        $this->awaitOnConnection(fn (): Future => $this->jetStream()->nak($message));
    }

    /**
     * NAKs a delivery whose retry copy {@see send()} left out, so NATS redelivers it.
     *
     * With retry_via=nak the NAK carries the delay Symfony's retry strategy computed, cut only where it would no
     * longer fit the client's nanoseconds, and a delay of 0 is a plain NAK, which NATS redelivers at once;
     * nak_delay plays no part. The last delivery max_deliver allows never gets here: send() publishes its retry
     * copy ({@see isRetryNatsRedeliversItself()}). In nats mode (no delay from Symfony, null) it is
     * {@see sendNak()}.
     *
     * @param string   $id      The replyTo address (JetStream delivery token)
     * @param int|null $delayMs Symfony's delay in milliseconds, or null in nats mode
     */
    private function nakForRetry(string $id, ?int $delayMs): void
    {
        if ($delayMs === null) {
            $this->sendNak($id);

            return;
        }

        $message = $this->buildAckMessage($id);
        if ($delayMs > 0) {
            $this->awaitOnConnection(fn (): Future => $this->jetStream()->nakWithDelay($message, min($delayMs, self::MAX_NAK_DELAY_MS)));

            return;
        }

        $this->awaitOnConnection(fn (): Future => $this->jetStream()->nak($message));
    }

    /**
     * Sends TERM to stop JetStream redelivery for a failed delivery.
     *
     * Used when retry handling is delegated to Symfony (the default): the message
     * is terminated in JetStream so it won't be redelivered by NATS.
     *
     * @param string $id The replyTo address (JetStream delivery token)
     */
    protected function sendTerm(string $id): void
    {
        $this->awaitOnConnection(fn (): Future => $this->jetStream()->term($this->buildAckMessage($id)));
    }

    /**
     * Acknowledges successful handling of a received envelope.
     *
     * Extracts the JetStream delivery token from the envelope's TransportMessageIdStamp
     * and sends an ACK to JetStream so the message won't be redelivered. When the
     * {@see NatsTransportConfiguration::isAckSyncEnabled()} option is on, the ACK waits for
     * server confirmation (double-ack) so a dropped ACK cannot silently cause redelivery.
     *
     * A delivery whose retry copy {@see send()} left out, in nats mode or with retry_via=nak, is NAKed instead, so
     * NATS redelivers it: Symfony Messenger 7.4.22, 8.1.10 and later acknowledge a message they sent for retry
     * (#90). With retry_via=nak the NAK carries Symfony's delay ({@see nakForRetry()}).
     *
     * An envelope {@see all()} or {@see find()} read from the stream is no delivery: it is deleted from the stream by
     * its sequence ({@see deleteListedMessage()}), in every mode. That is how `messenger:failed:retry` and a
     * redispatch drop a failed message they handled or sent on.
     *
     * @throws LogicException If the envelope lacks a TransportMessageIdStamp
     * @throws TransportException If the stream refuses to delete a listed message
     */
    public function ack(Envelope $envelope): void
    {
        $id = TypeCoercion::stringValue($this->findReceivedStamp($envelope)->getId());

        $listed = self::listedSequence($envelope);
        if ($listed !== null) {
            $this->deleteListedMessage($listed);

            return;
        }

        $retry = $this->natsRedeliversTheRetryOf($envelope, $id);
        if ($retry !== null) {
            $this->checkTheConnectionBeforeSettlingAFailure();
            if ($this->isAMessageNatsModeCannotDecode($envelope)) {
                $this->sendTerm($id);

                return;
            }

            $this->nakForRetry($id, $retry['delayMs']);

            return;
        }

        $message = $this->buildAckMessage($id);

        if ($this->configuration->isAckSyncEnabled()) {
            $this->awaitOnConnection(fn (): Future => $this->jetStream()->ackSync($message));

            return;
        }

        $this->awaitOnConnection(fn (): Future => $this->jetStream()->ack($message));
    }

    /**
     * Rejects a received envelope according to configured retry strategy.
     *
     * Delegates to {@see handleFailedDelivery()}: sends TERM when using Symfony retry
     * handling or NAK when using NATS-native redelivery. A delivery whose retry copy {@see send()} left out, which
     * Symfony Messenger up to 7.4.21 and 8.1.9 rejects, is NAKed, with Symfony's delay under retry_via=nak
     * ({@see nakForRetry()}).
     *
     * An envelope {@see all()} or {@see find()} read from the stream is deleted from the stream by its sequence instead
     * ({@see deleteListedMessage()}), in every mode: that is how `messenger:failed:remove` removes a failed message,
     * and how `messenger:failed:retry` drops one whose handler failed again.
     *
     * @throws LogicException If the envelope lacks a TransportMessageIdStamp
     * @throws TransportException If the stream refuses to delete a listed message
     */
    public function reject(Envelope $envelope): void
    {
        $id = TypeCoercion::stringValue($this->findReceivedStamp($envelope)->getId());

        $listed = self::listedSequence($envelope);
        if ($listed !== null) {
            $this->deleteListedMessage($listed);

            return;
        }

        // The delivery whose retry copy send() left out, which Symfony Messenger up to 7.4.21 / 8.1.9 rejects.
        $retry = $this->natsRedeliversTheRetryOf($envelope, $id);
        $this->checkTheConnectionBeforeSettlingAFailure();

        // A failure Symfony retried is NAKed as ack() NAKs it, whatever its stamp says: Symfony Messenger up to 7.4.21
        // and 8.1.9 rejects the message it sent for retry, and later releases acknowledge it.
        if ($this->isAMessageNatsModeCannotDecode($envelope) || ($retry === null && $this->isAFailureNatsModeCannotRetry($envelope))) {
            $this->sendTerm($id);

            return;
        }

        if ($retry !== null) {
            $this->nakForRetry($id, $retry['delayMs']);

            return;
        }

        $this->handleFailedDelivery($id);
    }

    /**
     * Whether, in nats mode, the delivery being rejected failed with what can never succeed, which it TERMs, where nats
     * mode NAKed it and NATS ran the handler again on every delivery up to max_deliver, for ever without it: 4 runs with
     * max_deliver 4 (measured on nats-server 2.15.2). Ordinary failures are still NAKed, for NATS to redeliver under
     * nak_delay, backoff and max_deliver. Symfony mode leaves that decision to Symfony.
     *
     * The rule is Symfony's: a HandlerFailedException can never succeed only when every exception it wraps directly is
     * unrecoverable (UnrecoverableExceptionInterface, such as UnrecoverableMessageHandlingException). The
     * {@see UnrecoverableFailureStamp} that {@see EventListener\AddUnrecoverableFailureStampListener} (registered by the
     * bundle) adds says so, true or false, and decides when it is there: a mix of an unrecoverable failure and an
     * ordinary one is NAKed in either order of the handlers (#125). Without it the transport goes by Symfony's
     * ErrorDetailsStamp, which names the first exception a HandlerFailedException wraps: right for a message with one
     * handler, while with several the handler that ran first decides, and an unrecoverable failure first TERMs a
     * failure of another handler that a redelivery could cure. A failure Symfony retried never gets here: reject()
     * reads it first.
     */
    private function isAFailureNatsModeCannotRetry(Envelope $envelope): bool
    {
        if ($this->configuration->retryHandler() !== RetryHandler::NATS) {
            return false;
        }

        $classified = $envelope->last(UnrecoverableFailureStamp::class);
        if ($classified !== null) {
            return $classified->unrecoverable;
        }

        $failedWith = $envelope->last(ErrorDetailsStamp::class)?->getExceptionClass();

        return $failedWith !== null && is_a($failedWith, UnrecoverableExceptionInterface::class, true);
    }

    /**
     * Whether, in nats mode, the delivery being settled is a message that could not be decoded, as Symfony Messenger
     * 8.1 and later deliver it: an envelope whose message is the MessageDecodingFailedException, which the worker
     * handles and fails like any message. It is TERMed rather than NAKed, as {@see get()} TERMs a message whose decode
     * throws: a redelivery cannot decode it either, and a NAK brought it back at once, for ever without max_deliver: two
     * workers of 3 s each got it 3769 times (Symfony Messenger 8.1.9, nats-server 2.14.2). In symfony mode Symfony's
     * retry strategy decides
     * about such a message as about any other, and its failure transport keeps it.
     */
    private function isAMessageNatsModeCannotDecode(Envelope $envelope): bool
    {
        return $this->configuration->retryHandler() === RetryHandler::NATS && $envelope->getMessage() instanceof MessageDecodingFailedException;
    }

    /**
     * Makes the NAK or TERM of a delivery whose handler failed check the connection first, as after a failed
     * operation ({@see connectionUsable()}): one PING, unless ping_after_idle is 0.
     *
     * An acknowledgement is a write that waits for no reply, and the client reads the socket only while an operation
     * waits for one. A server that closed the connection while the handler ran (a restart, a rolling upgrade, a
     * failover) leaves that close unread, the write of the NAK still succeeds, and the frame is lost: measured on the
     * test cluster (nats-server 2.15.1, client 2.27.2), the server stopped with `docker stop` inside the handler, the
     * client still reported the connection open 1.5 s later, and the message came back after ack_wait instead of
     * nak_delay. The PING reads the close, the client recovers the connection (or, without `reconnect`, the
     * transport dials again), and the NAK goes out on the new one, where it took effect after nak_delay. A handler
     * that failed is the likely moment for a lost connection, and a failure is rare enough to pay a round trip for;
     * the ACK of a handled message stays a plain write. Since client 2.28.0 the client sees such a close on a plain
     * socket before it writes, ACK included; the PING still covers the close it cannot see, behind bytes not read
     * yet, as behind the close_notify of a TLS server.
     */
    private function checkTheConnectionBeforeSettlingAFailure(): void
    {
        $this->checkBeforeNextUse = true;
    }

    /**
     * Whether the delivery being settled is one whose retry copy {@see send()} left out, in nats mode or with
     * retry_via=nak, which it then forgets: it is settled once, by the ack() of Symfony Messenger 7.4.22, 8.1.10
     * and later or the reject() of earlier releases, and both NAK it. Another delivery of the same message is not
     * that one.
     *
     * @return array{id: string, delayMs: int|null}|null The remembered delivery, or null when this is not it
     */
    private function natsRedeliversTheRetryOf(Envelope $envelope, string $id): ?array
    {
        $message = $envelope->getMessage();
        $retry = $this->retriesNatsRedelivers[$message] ?? null;
        if ($retry === null || $retry['id'] !== $id) {
            return null;
        }

        unset($this->retriesNatsRedelivers[$message]);

        return $retry;
    }

    /**
     * Signals to JetStream that a received message is still being processed.
     *
     * Sends an in-progress (+WPI) acknowledgement so the server resets the redelivery timer,
     * preventing a long-running handler from losing its message to ack_wait expiry before it
     * finishes. NATS resets the timer to the consumer's configured ack_wait, so the $seconds
     * hint from Symfony is advisory and not forwarded.
     *
     * An envelope {@see all()} or {@see find()} read from the stream is no delivery: the consumer did not hand it out, so
     * it has no redelivery timer to reset, and nothing is sent. Symfony releases with symfony/symfony#70439 call this
     * for such an envelope from `messenger:failed:retry --keepalive`.
     *
     * The acknowledgement is queued, not waited for. Symfony's `messenger:consume --keepalive` calls this
     * from its SIGALRM handler, which interrupts the message handler wherever it is, and PHP does not allow
     * switching fibers inside a signal handler: waiting there failed with "Cannot switch fibers in current
     * execution context" at the first alarm, which stopped the worker or failed the message being handled
     * (#48). Queued, it goes out the next time the event loop runs: at once when the handler waits on
     * something asynchronous, such as a NATS call, and only after the handler returns when it does plain PHP
     * work, in which case ack_wait has to cover the handler instead. For the same reason nothing is dialled
     * or checked first, and a transport without a connection sends nothing.
     *
     * While the handler waits on something asynchronous, the alarm's handler itself, and so this call, can come
     * up to a second late: the driver of the `event` extension does not let PHP run it before the loop wakes,
     * which the timer of {@see startWakingTheEventLoop()} makes it do once a second (#251).
     *
     * @throws LogicException If the envelope lacks a TransportMessageIdStamp
     */
    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $id = TypeCoercion::stringValue($this->findReceivedStamp($envelope)->getId());

        if (self::listedSequence($envelope) !== null) {
            return;
        }

        // Nobody waits for it, so a failure stays on its own fiber instead of reaching the event loop; the
        // operation that next needs the connection finds out whether it is still there.
        $this->jetStream?->inProgress($this->buildAckMessage($id))->ignore();
    }

    /**
     * Closes the NATS connection and releases the transport's resources.
     *
     * No-op when no connection was ever opened (the connection is lazy). After closing, the next
     * transport operation reconnects lazily via {@see jetStream()}, so the transport stays reusable.
     */
    public function close(): void
    {
        // Before the return below: a transport that lost its connection and could not dial again has no JetStream
        // context, and its timer still runs.
        $this->stopWakingTheEventLoop();

        if ($this->jetStream === null) {
            return;
        }

        $this->client->disconnect()->await();
        $this->jetStream = null;
        $this->lastUsedAt = null;
        $this->checkBeforeNextUse = false;
        $this->consumerUnreadableOnThisConnection = false;
        $this->apiLevelOnThisConnection = false;
        $this->apiLevelRefusedOnThisConnection = null;

        // The next operation reconnects lazily, so let auto_setup verify provisioning once more on the
        // reopened connection. Without this the flag would stay latched for the lifetime of the object
        // and a stream removed while the transport was closed would never be recreated.
        $this->autoSetupDone = false;
    }

    /**
     * Opens NATS connection and initializes JetStream context.
     *
     * The context is made for the configured JetStream domain or API prefix, when one is set, so that every JetStream
     * API request of the transport goes there instead of to `$JS.API.`: the JetStream of a leaf node's hub, or another
     * account's imported API. Publishes and acknowledgements keep their own subjects either way.
     */
    protected function connect(): void
    {
        $this->client->connect()->await();
        $this->jetStream = $this->client->jetStream(
            domain: $this->configuration->jetStreamDomain(),
            apiPrefix: $this->configuration->jetStreamApiPrefix(),
        );
    }

    /**
     * Returns an approximate count of messages still to be processed.
     *
     * Tries the consumer info first and returns num_ack_pending + num_pending: those two
     * counts describe disjoint sets (delivered-but-unacked vs. not-yet-delivered), so the
     * total outstanding work is their sum - the accurate measure of work left for this consumer.
     *
     * Falls back to the stream-level message count when consumer info is unavailable (e.g. the
     * consumer has not been created yet), then to 0 if both queries fail. Treat that fallback as a
     * loose upper bound, not an exact backlog: under the default limits retention policy the stream
     * retains already-acknowledged messages, so the count can stay above 0 even when nothing is left
     * to process. The consumer-info path does not have this limitation.
     *
     * When NATS cannot be reached or refuses the login it returns 0, the same as for an empty queue, so
     * `messenger:stats` shows 0 then. Without reconnect: true it gives up after a single connection attempt.
     * With it the client's attempt loop runs first, unless the server itself refused the login.
     */
    public function getMessageCount(): int
    {
        try {
            $consumerInfo = $this->awaitOnConnection(fn (): Future => $this->jetStream()->getConsumer($this->streamName, $this->configuration->consumer()));
            $ackPending = TypeCoercion::intValue($consumerInfo->raw['num_ack_pending'] ?? 0);
            $pending = TypeCoercion::intValue($consumerInfo->raw['num_pending'] ?? 0);

            return $ackPending + $pending;
        } catch (\Throwable) {
            // No connection could be opened: the stream lookup would only dial again and fail the same way,
            // which doubled the wait for a server that is down (#54). A lookup that failed on an open
            // connection still falls back, on a new connection if that one turns out to be gone.
            if ($this->jetStream === null) {
                return 0;
            }

            try {
                $streamInfo = $this->awaitOnConnection(fn (): Future => $this->jetStream()->getStream($this->streamName));
                $state = is_array($streamInfo->raw['state'] ?? null) ? $streamInfo->raw['state'] : [];

                return TypeCoercion::intValue($state['messages'] ?? 0);
            } catch (\Throwable) {
                return 0;
            }
        }
    }

    /**
     * Ensures stream and consumer are present and configured.
     *
     * Creates the JetStream stream with the configured retention limits (max age,
     * bytes, messages, replicas). If the stream already exists, it is updated with
     * the new settings. Then creates a durable pull consumer with explicit ACK
     * policy and validates it matches expectations.
     *
     * @throws RuntimeException If stream or consumer setup fails
     */
    public function setup(): void
    {
        try {
            $subjects = $this->buildDesiredSubjects();
            $streamConfiguration = $this->buildManagedStreamConfiguration($subjects);

            if ($this->configuration->streamMetadata() !== null || $this->configuration->streamMetadataRemovals() !== []) {
                $this->connectIfNeeded();
                $unsupported = $this->metadataUnsupportedByTheServer();
                if ($unsupported !== null) {
                    throw $unsupported;
                }
            }

            if ($this->configuration->isScheduledMessagesEnabled()) {
                $this->connectIfNeeded();
                $unsupported = $this->schedulesUnsupportedByTheServer();
                if ($unsupported !== null) {
                    throw $unsupported;
                }

                $this->assertTheStreamToSetUpKeepsDelayedMessages($streamConfiguration);
            }

            try {
                $streamInfo = $this->awaitOnConnection(fn (): Future => $this->jetStream()->addStream($streamConfiguration));
                $written = 'create';
                $jetStreamBeforeFilterSubjects = $this->jetStreamPredatesFilterSubjects($streamInfo, $written);
            } catch (UnsupportedFeatureException $unsupportedFeature) {
                // A version-gated feature (e.g. allow_msg_schedules) was rejected by an older server, or the
                // created stream showed a JetStream without filter_subjects. That is not a pre-existing-stream
                // conflict, so skip the existence check and surface an actionable message via the outer handler.
                throw $unsupportedFeature;
            } catch (JetStreamException $streamCreateException) {
                // Don't string-match the server's error text to detect a pre-existing stream - the
                // message wording varies across NATS versions. Ask JetStream directly: if the stream
                // now exists, update it (reusing the fetched config); if it does not (404), the create
                // failure was a genuine error, so rethrow it.
                $existingStream = $this->getExistingStream();
                if ($existingStream === null) {
                    throw $streamCreateException;
                }

                // Judged before the update, which would add the patterns to the stream of a JetStream before 2.10.
                $jetStreamBeforeFilterSubjects = $this->jetStreamPredatesFilterSubjects($existingStream, 'read');

                // The update API takes a raw config array merged with the live server config, so derive
                // the managed fields from the same StreamConfiguration (dropping name/subjects, which
                // the update path handles itself).
                $managedOptions = $streamConfiguration->toArray();
                unset($managedOptions['name'], $managedOptions['subjects']);

                $updatedConfiguration = $this->buildUpdatedStreamConfiguration($existingStream, $managedOptions, $subjects);
                $streamInfo = $this->awaitOnConnection(fn (): Future => $this->jetStream()->updateStream($this->streamName, $updatedConfiguration));
                $written = 'update';
            }

            $this->assertTheStreamKeptItsMetadata($streamInfo, $written);

            // The live stream: an update leaves an existing stream's retention as it was.
            if ($this->setupWarnsTheOperator) {
                $this->warnIfNatsModeLosesWhatMaxDeliverStops($streamInfo);
                $this->warnIfNakDelayHasNoEffect();
            }

            // A setup() that changed stream_replicas reaches the consumer while NATS may still be moving it.
            $existingConsumer = $this->whileTheClusterSettles($this->getExistingConsumer(...));

            // The filter follows the durable name, as in the request of 5.14.0.
            $consumerConfiguration = ConsumerConfiguration::create()->durable($this->configuration->consumer());
            $filterSubjects = $this->filterSubjectsKeepingThoseOf($existingConsumer, $jetStreamBeforeFilterSubjects);
            if (count($filterSubjects) === 1) {
                $consumerConfiguration->filterSubject($filterSubjects[0]);
            } else {
                $consumerConfiguration->filterSubjects($filterSubjects);
            }

            $consumerConfiguration
                ->ackPolicy(AckPolicy::Explicit)
                ->deliverPolicy(DeliverPolicy::All);

            // Optional NATS-native redelivery tuning (primarily relevant with retry_handler=nats).
            $ackWaitMs = $this->configuration->ackWaitMs();
            if ($ackWaitMs !== null) {
                $consumerConfiguration->ackWait($ackWaitMs);
            }

            $maxDeliver = $this->configuration->maxDeliver();
            if ($maxDeliver !== null) {
                $consumerConfiguration->maxDeliver($maxDeliver);
            }

            $backoffMs = $this->configuration->backoffMs();
            if ($backoffMs !== null) {
                $consumerConfiguration->backoff($backoffMs);
            }

            $maxAckPending = $this->configuration->maxAckPending();
            if ($maxAckPending !== null) {
                $consumerConfiguration->maxAckPending($maxAckPending);
            }

            $inactiveThresholdMs = $this->configuration->inactiveThresholdMs();
            if ($inactiveThresholdMs !== null) {
                $consumerConfiguration->inactiveThreshold($inactiveThresholdMs);
            }

            $replayPolicy = $this->resolveReplayPolicy($existingConsumer);
            if ($replayPolicy !== null) {
                $consumerConfiguration->replayPolicy($replayPolicy);
            }

            $this->keepTheExistingConsumerLabels($consumerConfiguration, $existingConsumer);

            $consumerInfo = $this->whileTheClusterSettles(fn (): ConsumerInfo => $this->awaitOnConnection(fn (): Future => $this->jetStream()->addConsumer($this->streamName, $consumerConfiguration)));
            $this->assertConsumerMatchesConfiguration($consumerInfo);
        } catch (UnsupportedFeatureException $unsupportedFeature) {
            throw new RuntimeException($this->describeUnsupportedFeature($unsupportedFeature), 0, $unsupportedFeature);
        } catch (JetStreamException $rejection) {
            // Caught here, in the outer chain, and not around the update call: an inner rethrow would be
            // wrapped once more by the arm below, doubling the prefix and burying the client exception.
            throw new RuntimeException($this->describeSetupRejection($rejection), 0, $rejection);
        } catch (\Throwable $e) {
            throw new RuntimeException("Failed to setup NATS stream '{$this->streamName}': " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Extracts transport message ID stamp from an envelope.
     */
    private function findReceivedStamp(Envelope $envelope): TransportMessageIdStamp
    {
        /** @var TransportMessageIdStamp|null $receivedStamp */
        $receivedStamp = $envelope->last(TransportMessageIdStamp::class);

        if (null === $receivedStamp) {
            throw new LogicException('No TransportMessageIdStamp found on the Envelope.');
        }

        return $receivedStamp;
    }

    /**
     * Provisions the stream and consumer on first use when auto_setup is enabled.
     *
     * {@see setup()} runs at most once per transport instance, lazily, from the first
     * {@see send()}/{@see get()}. A no-op when auto_setup is disabled (the default), so the
     * stream/consumer must then be provisioned explicitly via `messenger:setup-transports`. The
     * done-flag is set only after {@see setup()} succeeds, so a transient provisioning failure is
     * retried on the next call rather than silently skipped.
     *
     * A setup for a send does not warn about a nats-mode stream that loses what max_deliver stops, nor about a
     * nak_delay without effect: those warnings are for the operator, who runs `messenger:setup-transports` or a
     * worker, and a process that only sends sets the stream up once per transport object, which is once per request
     * under PHP-FPM.
     */
    private function autoSetupIfEnabled(bool $toSend = false): void
    {
        if (!$this->configuration->isAutoSetupEnabled()) {
            return;
        }

        // Connect first. Dialling again after the client closed clears the done-flag, so the new
        // connection is verified in this same call rather than the next one, and a dial that fails
        // surfaces as the connection error it is rather than as a failed setup.
        $this->connectIfNeeded();

        if ($this->autoSetupDone && !$this->clientReconnectedSinceSetup()) {
            return;
        }

        $this->setupWarnsTheOperator = !$toSend;
        try {
            $this->setup();
        } finally {
            $this->setupWarnsTheOperator = true;
        }
        $this->autoSetupDone = true;
        $this->reconnectsAtSetup = $this->clientOwnsRecovery() ? $this->client->statistics()->reconnects : null;
    }

    /**
     * Whether the client reconnected on its own since auto_setup last verified provisioning.
     *
     * The done flag is cleared when the transport replaces the connection ({@see dropConnection()}, {@see close()}),
     * so that a stream lost during an outage is recreated on the new connection. A client that owns recovery
     * ({@see clientOwnsRecovery()}) replaces the connection behind the transport's back, and the flag stayed
     * latched: with a memory stream over a server restart, every send() after the client's reconnect failed with
     * JetStream 503 "No JetStream responder" for the rest of the process (#81). The client's reconnect count,
     * which only ever grows for one client object, tells the two connections apart.
     */
    private function clientReconnectedSinceSetup(): bool
    {
        return $this->reconnectsAtSetup !== null && $this->client->statistics()->reconnects > $this->reconnectsAtSetup;
    }

    /**
     * Re-runs provisioning after JetStream reported the stream or consumer as missing.
     *
     * Only meaningful with auto_setup: that option makes the transport responsible for the stream and
     * consumer existing, so it also has to cope with them disappearing while the process runs. The
     * common cause is inactive_threshold, after which NATS removes an idle durable consumer; without
     * this, a low-traffic worker would keep pulling from a consumer that is gone and report an empty
     * queue forever.
     *
     * Returns false when auto_setup is disabled, in which case provisioning is the operator's job and
     * the caller should treat the missing resource as an empty result, exactly as before.
     */
    private function reprovisionForAutoSetup(): bool
    {
        if (!$this->configuration->isAutoSetupEnabled()) {
            return false;
        }

        $this->autoSetupDone = false;
        $this->autoSetupIfEnabled();

        return true;
    }

    /**
     * Decides what a failed batch pull means, re-provisioning once when auto_setup owns the resources.
     *
     * Returns the messages from a successful retry, or null when the batch should be reported as empty.
     * Anything it cannot account for is rethrown.
     *
     * The status codes matter and are easy to get wrong. A deleted durable consumer does NOT produce a
     * 404: nothing is subscribed to answer the pull request, so the client reports 503. Measured
     * directly against nats-server 2.10.29 and 2.14.2 by deleting the consumer and pulling:
     * "JetStream pull request ended with status 503". 409 is what a consumer deleted mid-pull reports.
     * A 404 reports a pull that found no messages, but re-provisioning on it as well is harmless when
     * the resources exist, so all three are treated as a sign that the consumer or stream it pulls from
     * may not be there. Not every 503 is that sign: a server that is going away sends the same 503 for a consumer it
     * has already stopped, and a cluster for a consumer whose leader is changing. The client's diagnosis of the 503
     * tells them from a missing consumer, and such a pull is an empty batch, with auto_setup without provisioning again
     * ({@see pullMetAServerGoingAwayOrALeaderChange()}, #106, #201), until pulls whose 503 finds the consumer have gone
     * on for three times request_timeout in a row, which throws a TransportException
     * ({@see continueTheRunOfPullsThatFoundTheConsumer()}, #216).
     *
     * @return list<NatsMessage>|null
     */
    private function recoverFromFetchFailure(JetStreamException $exception): ?array
    {
        $code = $exception->getCode();

        // A pull that timed out found no messages, or got no answer at all, after which the next operation checks
        // the connection first, unless ping_after_idle is 0 ({@see awaitOnConnection()}).
        if ($code === 408) {
            return null;
        }

        if ($this->pullEndedByTheServer($exception) || $this->pullMetAServerGoingAwayOrALeaderChange($exception)) {
            return null;
        }

        $missingResource = $code === 404 || $code === 409 || $code === 503;

        if ($missingResource && $this->reprovisionForAutoSetup()) {
            try {
                return $this->fetchBatchMessages();
            } catch (JetStreamException $retryException) {
                // One re-provisioning attempt and one retry. The retry deliberately accepts a narrower
                // set of codes than the recovery above: setup() just recreated the consumer, so at this
                // point a 408 is a normal empty pull and a 404 keeps the historical empty-queue read,
                // but a repeated 409, or a repeated 503 whose question gets a 404, another JetStream error or no
                // answer twice, propagates: provisioning again did not help, and flattening that into an empty
                // batch would hide a real outage behind a worker that forever reports nothing to do. A pull the
                // server ended itself, or whose 503 came from a server going away or from a consumer whose leader
                // is changing (the question finds the consumer), is as empty here as on the first try.
                if ($retryException->getCode() === 404 || $retryException->getCode() === 408 || $this->pullEndedByTheServer($retryException) || $this->pullMetAServerGoingAwayOrALeaderChange($retryException)) {
                    return null;
                }

                throw $retryException;
            }
        }

        // Without auto_setup the operator owns provisioning: a 404 reads as an empty queue, as it always
        // has, and everything else propagates, the 503 of a missing consumer included.
        if ($code === 404) {
            return null;
        }

        throw $exception;
    }

    /**
     * Whether a 409 ends the pull for a reason of the server's, with the consumer unharmed, and arms the connection
     * check when that reason is the server's shutdown.
     *
     * A server that is shutting down ends every pull in flight with "409 Server Shutdown", and a consumer whose
     * leader moved to another server ends them with "409 Leadership Change". Neither means the consumer is missing,
     * which is what every other 409 used to be read as: with auto_setup, setup() then ran against the server that
     * was going away and failed, so a worker exited with "Failed to setup NATS stream" on every graceful stop of its
     * server, and without auto_setup the 409 propagated and ended the worker as well (#81). Both read as an empty
     * batch now. The shutting-down server closes the connection right after, so the operation after a shutdown
     * checks the connection first, as after any failure on it; after a leadership change the connection is fine.
     *
     * Only these two descriptions. "Consumer Deleted" keeps its reading as a missing consumer, which auto_setup
     * recreates, and the 409s that report configuration ("Consumer is push based", "Exceeded MaxRequestBatch") stay
     * visible: no amount of polling heals them, and an empty batch would hide a misconfigured worker behind "nothing
     * to do". The client classifies the same statuses for its own iterator, in a helper it marks internal.
     */
    private function pullEndedByTheServer(JetStreamException $exception): bool
    {
        if ($exception->getCode() !== 409) {
            return false;
        }

        if (stripos($exception->getMessage(), 'Server Shutdown') !== false) {
            $this->checkBeforeNextUse = true;

            return true;
        }

        return stripos($exception->getMessage(), 'Leadership Change') !== false;
    }

    /**
     * Whether a pull's 503 came from a server that is going away or from a change of the consumer's leader, rather than
     * from a missing consumer, and arms the connection check when it may have met a server going away (#106, #201).
     *
     * nats-server answers a pull with 503 (no responders) whenever nothing is subscribed to the consumer's pull subject:
     * when the consumer does not exist, and also while a server that is going away has stopped the consumer and not yet
     * closed the connection, on a server released before nats-server 2.14.10 and 2.15.3 (those two close the client
     * connections before they stop JetStream, and give no 503 from a stop). In a graceful stop that moment lasts about
     * 10 ms for each durable consumer on a file stream on NATS 2.15; in lame duck mode it lasts the whole grace period
     * (10 s by default), since such a server stops JetStream at once and keeps the connections open. In a cluster a
     * pull gets it too while the consumer's leader changes: for seconds after a crash of the server that led it, on
     * any release, and for tens of milliseconds after a stop of it on 2.15.3 (measured on loopback, #201). The pull
     * alone cannot tell them apart. The
     * client's diagnoseNoResponders() (client 2.29) does: it asks for the consumer while it watches the connection. A
     * server that stays answers; one that is going away answers nothing, and closes the connection or announces lame
     * duck mode, which ends the wait without request_timeout, also when the client keeps the question across its
     * reconnect. A question that arrives while the consumer's leader changes goes unanswered on a connection that
     * stays: a member of the consumer's group that is not its leader drops it once the group has had a leader, and the
     * next question reaches the new leader. A user allowed to pull but not to ask for consumer info gets no answer
     * either: nats-server refuses
     * that user's question at once, with a permissions violation, a server going away as well as one that stays, and
     * the client then watches the connection for the rest of the question's budget (request_timeout) all the same. From
     * client 2.30.1 that watch keeps to the budget with `reconnect: true` too: ServerGoingAway once the connection is
     * closed, being recovered or replaced, or its server announced lame duck mode, while the client goes on
     * reconnecting, where 2.30.0 returned only once the reconnect was over and held get() for as long (#131).
     *
     * ServerGoingAway is an empty batch, and the operation after it checks the connection first, as after
     * `409 Server Shutdown` (a recovery the client runs is left to it). NoAnswer, at the end of request_timeout on a
     * connection that stays, is asked once more, with the same budget. ConsumerFound, the answer to either question,
     * is an empty batch as well: the consumer exists, and nothing served its pulls for a moment; with auto_setup
     * nothing is provisioned again. Such pulls in a row are bounded, as a moment is all a change of the consumer's
     * leader takes: once they have lasted three times request_timeout, get() throws a TransportException instead
     * ({@see continueTheRunOfPullsThatFoundTheConsumer()}, #216). Any other answer - a 404 or another JetStream error -
     * comes from a server that
     * stays, and the 503 keeps its reading as a missing consumer: with auto_setup the consumer is provisioned again
     * and pulled from once more, without it the 503 propagates. So does NoAnswer to the question asked again (a
     * refused question, a server too busy to answer), after twice request_timeout: reading it as empty would hide a
     * missing consumer behind a worker that never stops polling. The operation after it checks the connection first,
     * as after any that failed on it.
     */
    private function pullMetAServerGoingAwayOrALeaderChange(JetStreamException $exception): bool
    {
        if ($exception->getCode() !== 503 || $this->jetStream === null) {
            return false;
        }

        $cause = $this->jetStream->diagnoseNoResponders($this->streamName, $this->configuration->consumer())->await();
        if ($cause === NoRespondersCause::NoAnswer) {
            $cause = $this->jetStream->diagnoseNoResponders($this->streamName, $this->configuration->consumer())->await();
        }
        if ($cause === NoRespondersCause::ServerGoingAway || $cause === NoRespondersCause::NoAnswer) {
            $this->checkBeforeNextUse = true;
        }
        if ($cause === NoRespondersCause::ConsumerFound) {
            $this->continueTheRunOfPullsThatFoundTheConsumer($this->jetStream, $exception);
        }

        return $cause === NoRespondersCause::ServerGoingAway || $cause === NoRespondersCause::ConsumerFound;
    }

    /**
     * Counts a pull whose 503 found the consumer toward the run of such pulls, and stops the worker once the run has
     * lasted three times request_timeout (#216).
     *
     * A change of the consumer's leader leaves its pulls unserved for a moment (#201), but nothing ends a 503 that never
     * stops: an account that reaches another account's JetStream through an import (jetstream_api_prefix) and imports
     * consumer info but not the pull subject gets a 503 at every pull, and every question finds the consumer. Read as
     * an empty batch each time, that worker idled for ever without a word, where up to 5.12.1 it stopped at its first
     * pull with the 503. So a run starts at the first such pull, with a warning, and any pull of a get() that ends any
     * other way ends it (get() resets it: messages, an empty pull, another status, ServerGoingAway, an exception). The
     * pull after provisioning again counts as well. Once a pull's 503 finds the consumer three times request_timeout or
     * more after the run began, it throws a TransportException naming the subject nothing serves, with the 503 as its
     * previous exception, as a refused pull does (#130). The bound follows request_timeout, which the client's question
     * waits for (its options, as diagnoseNoResponders() reads them): one pull during a leader change can spend two
     * request_timeout in its two questions, and with request_timeout at 1 s a change is given up after 2 s anyway.
     */
    private function continueTheRunOfPullsThatFoundTheConsumer(JetStreamContext $jetStream, JetStreamException $noResponders): void
    {
        $this->pullFoundTheConsumer = true;
        $now = $this->monotonicSeconds();
        $boundSeconds = self::CONSUMER_FOUND_RUN_REQUEST_TIMEOUTS * $this->client->options()->requestTimeoutMs / 1000;

        if ($this->consumerFoundSince === null) {
            $this->consumerFoundSince = $now;
            $this->logger?->warning(sprintf(
                'A pull from NATS stream "%s", consumer "%s" got no responders (503), though consumer info finds the'
                . ' consumer. That is normal for a moment while the consumer\'s leader changes; the worker stops if it'
                . ' lasts %s s.',
                $this->streamName,
                $this->configuration->consumer(),
                $boundSeconds,
            ));
        }

        $lasted = $now - $this->consumerFoundSince;
        if ($lasted < $boundSeconds) {
            return;
        }

        throw new TransportException(sprintf(
            'Cannot pull from NATS stream "%s", consumer "%s": for %.1f s every pull got no responders (503), though'
            . ' consumer info finds the consumer, so nothing serves "%s". Check the account\'s import or export of that'
            . ' subject, or a subject mapping.',
            $this->streamName,
            $this->configuration->consumer(),
            $lasted,
            $jetStream->apiSubject(JetStreamApi::CONSUMER_MSG_NEXT_PREFIX) . $this->streamName . '.' . $this->configuration->consumer(),
        ), previous: $noResponders);
    }

    /**
     * Whether a pull failed because the server ended the connection at the expiry of the JWT it logged in with, while the
     * creds_file holds a JWT that has not expired.
     *
     * At the expiry of a user's JWT nats-server sends `-ERR 'User Authentication Expired'` and closes the connection. The
     * pull in flight fails with that frame's error, or with reconnect off as `Reconnect is disabled` with the frame's
     * error as its previous one, and a running worker stops on it, though the next connection reads the file again and
     * logs in with the JWT it holds now ({@see Options\CredentialsFile}). So while that JWT has not expired the pull is an
     * empty batch. The next operation checks the connection first, as the failed pull armed that check
     * ({@see awaitOnConnection()}): without reconnect the client is closed and the transport dials again, with it the
     * client has recovered or is recovering on its own.
     *
     * Only with creds_file: a jwt option is fixed for the life of the transport, and stopping with the server's error
     * is the clearer outcome there. Only for the user's JWT: a new user JWT cannot cure `Account Authentication Expired`.
     * And only while the file's JWT has not expired, so that a file nobody renewed stops the worker with the server's
     * reason rather than with a bare `Authorization Violation` at the next connect. A connection lost without that
     * frame, such as `Reconnect is disabled` over a broken pipe, stays a lost connection. The text is matched, as
     * {@see pullEndedByTheServer()} matches it: the client's own classifier is internal.
     */
    private function pullEndedByAnExpiryTheFileRenewed(ConnectionException $exception): bool
    {
        $credentialsFile = $this->configuration->credentialsFile();
        if ($credentialsFile === null) {
            return false;
        }

        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if (stripos($cause->getMessage(), 'User Authentication Expired') !== false) {
                return $credentialsFile->holdsAnUnexpiredJwt();
            }
        }

        return false;
    }

    /**
     * Pulls one raw batch from the configured durable consumer.
     *
     * A pull needs a second subscription on the connection, its reply inbox, next to the reply inbox of the
     * transport's requests (a send, an ack_sync acknowledgement, setup() or getMessageCount() subscribes that
     * one). With a subscription limit of one, the server refuses the pull's inbox with "maximum subscriptions
     * exceeded". The client's SubscriptionLimitException becomes Symfony's TransportException, which
     * ReceiverInterface::get() declares, naming the stream, the consumer and the limit, with the client's
     * exception as its previous one (#76). Here rather than in get(), so the second pull after re-provisioning
     * gets the same treatment. The pull still counts as an operation that failed on the connection
     * ({@see awaitOnConnection()}): the server sends the same error when an account's limit is lowered below what
     * the connection holds, and then closes the connection right behind it.
     *
     * A pull the connection's user may not publish (`$JS.API.CONSUMER.MSG.NEXT.<stream>.<consumer>`) is refused by
     * the server with a permissions violation, and client 2.36.1 and later fail it with a PermissionViolationException
     * as soon as they read the refusal. It becomes a TransportException too, naming the stream, the consumer and the
     * subject the user needs to publish to, with the client's exception as its previous one (#130), so a worker stops
     * with that error instead of reading the refusal as an empty pull for ever. It does not count as a failure on the
     * connection: the server answered and keeps the connection open. Client 2.36.1 does not fail a pull that has
     * received a message (it goes on to its usual end, and the next pull fails), nor see a refusal whose subject it
     * cannot match to the pull's (a mapped subject, a name written with `\u` escapes:
     * ideaconnect/php-nats-jetstream-client#259).
     *
     * @return list<NatsMessage>
     */
    private function fetchBatchMessages(): array
    {
        $jetStream = $this->jetStream();

        try {
            return $this->awaitOnConnection(fn (): Future => $jetStream->fetchBatch(
                $this->streamName,
                $this->configuration->consumer(),
                $this->configuration->batching(),
                $this->configuration->maxBatchTimeoutMs()
            ));
        } catch (PermissionViolationException $refused) {
            throw new TransportException(sprintf(
                'Cannot pull from NATS stream "%s", consumer "%s". Grant the worker permission to publish to "%s".',
                $this->streamName,
                $this->configuration->consumer(),
                $refused->getSubject(),
            ), previous: $refused);
        } catch (SubscriptionLimitException $limit) {
            throw new TransportException(sprintf(
                'Cannot pull from NATS stream "%s", consumer "%s": the subscription limit was exceeded. '
                . 'This transport requires capacity for at least two subscriptions per connection. '
                . 'Check server, account and user limits.',
                $this->streamName,
                $this->configuration->consumer(),
            ), previous: $limit);
        } finally {
            // A pull may wait up to max_batch_timeout for messages, and the connection was in use all that time,
            // whether messages came or the pull ended empty, which throws. Counted only on success, an empty pull
            // longer than ping_after_idle made every next pull PING first.
            $this->lastUsedAt = $this->monotonicSeconds();
        }
    }

    /**
     * Connects when the transport has no connection it can use: none was opened yet, the client has closed,
     * or the connection sat idle or just failed an operation and does not answer a PING
     * ({@see connectionUsable()}).
     *
     * Called internally by {@see jetStream()} before every JetStream call. Unless `reconnect` is on, the client
     * runs with reconnect off, so a connection the server closed or one that dropped leaves it in its terminal
     * Closed state, as do refused credentials, and it then refuses every request. Dialling again is what keeps
     * a long-lived process working after that (#49): a consumer worker exits on the failed get(), unless the
     * transport has a cooldown_strategy (Symfony Messenger 8.2, #249), and its supervisor starts a new one, but
     * a process that sends for longer than one request - a web app in worker mode, a daemon, a handler that
     * dispatches - used to fail every later operation until it was restarted. The client releases what it held
     * on every terminal close, so a fresh connect() starts clean. As after {@see close()}, auto_setup verifies
     * provisioning again on the new connection. With `reconnect` on the client recovers a lost connection itself
     * and the transport leaves it to that ({@see clientOwnsRecovery()}); a client that gave up is Closed and
     * dialled again the same way, which in that mode runs the client's attempt loop.
     */
    private function connectIfNeeded(): void
    {
        if ($this->jetStream !== null && !$this->connectionUsable()) {
            $this->dropConnection();
        }

        if ($this->jetStream === null) {
            $this->connect();
        }
    }

    /**
     * Whether the transport can keep using its connection.
     *
     * Not once the client has closed. Nor when the connection went unused for longer than ping_after_idle,
     * or an operation failed on it, and the server does not answer a PING within connection_timeout. A
     * server drops a client that stops answering its pings, which a PHP process does whenever it is outside
     * a transport call, and load balancers and NAT gateways drop idle connections too, all without the
     * client noticing until it writes. Checking first means the operation runs on a new connection instead
     * of failing on the old one.
     */
    private function connectionUsable(): bool
    {
        $state = $this->client->state();
        if ($state === ConnectionState::Closed) {
            return false;
        }

        // A client in the middle of its own recovery is left to it ({@see clientOwnsRecovery()}). A PING now would
        // go unanswered, and the dial that followed would stop the recovery and run the client's whole attempt loop
        // inside this operation. The operation waits for the recovery within its own budget instead: a request
        // within request_timeout, a pull within max_batch_timeout and a second.
        if ($state === ConnectionState::Connecting && $this->clientOwnsRecovery()) {
            return true;
        }

        $idleLimit = $this->configuration->pingAfterIdleSeconds();
        if ($idleLimit <= 0.0) {
            return true;
        }

        $idle = $this->lastUsedAt !== null && $this->monotonicSeconds() - $this->lastUsedAt > $idleLimit;
        if (!$idle && !$this->checkBeforeNextUse) {
            return true;
        }

        // What a failed PING is read against when the client owns recovery, see keptAfterFailedPing(). Read only
        // then: the count is the client's, and nothing else here needs it.
        $reconnectsBeforePing = $this->clientOwnsRecovery() ? $this->client->statistics()->reconnects : null;

        $ping = $this->client->rtt();
        // When the wait below gives up, the PING still ends later, with nobody awaiting it.
        $ping->ignore();
        try {
            $ping->await(new TimeoutCancellation($this->configuration->connectionTimeoutSeconds()));
        } catch (\Throwable) {
            return $reconnectsBeforePing !== null && $this->keptAfterFailedPing($reconnectsBeforePing);
        }

        $this->lastUsedAt = $this->monotonicSeconds();
        $this->checkBeforeNextUse = false;

        return true;
    }

    /**
     * Whether the client owns the recovery of a lost connection, as it does with `reconnect: true`.
     *
     * Without the option the client runs with reconnect off: a lost connection leaves it Closed, the operation that
     * ran into it fails, and the transport dials again on the next one ({@see connectIfNeeded()}). With it, the
     * client re-dials on its own, with its backoff and up to max_reconnect_attempts times, replays its subscriptions
     * and flushes the frames it buffered meanwhile, and the transport steps back: it never ends a recovery in
     * flight, keeps a connection the client has already recovered, verifies provisioning again after a reconnect
     * ({@see autoSetupIfEnabled()}), and only replaces a connection the client does not know to be lost
     * ({@see keptAfterFailedPing()}). A client that gave up is Closed, and the next operation dials again as without
     * the option; in this mode that dial runs the client's attempt loop, which is the wait the option asks for.
     */
    private function clientOwnsRecovery(): bool
    {
        return $this->configuration->isReconnectEnabled();
    }

    /**
     * After a PING that failed or went unanswered, with the client owning recovery: whether the connection stays.
     *
     * The failure alone does not say what the client made of it. Four cases, told apart by the client's state and
     * by its reconnect count from before the PING:
     *
     *  - Connecting: the PING's write failed and the client is recovering. Kept. The operation waits for the
     *    recovery within its own budget, and the check stays armed for the operation after it.
     *  - Open, with a higher reconnect count: the client already recovered, and the PONG that never came belonged
     *    to the lost connection. Kept, and as good as checked. Provisioning is verified again when auto_setup is on,
     *    since the stream may have gone with the server ({@see autoSetupIfEnabled()}).
     *  - Open, with the same count: the same connection, and it delivers nothing. Nothing in the client recovers
     *    it before its heartbeat has gone unanswered (maxPingsOut + 1) times, about 90 s at the client's defaults,
     *    and the heartbeat only runs while an operation holds the event loop. Replaced, as without the option.
     *  - Closed: the recovery gave up. Replaced; the dial runs the client's attempt loop.
     *
     * Measured with the real client over a scripted connection in ReconnectModeTest: keeping the connection in the
     * third case left every later send timing out, and replacing it in the second ended a connection that worked.
     */
    private function keptAfterFailedPing(int $reconnectsBeforePing): bool
    {
        $state = $this->client->state();
        if ($state === ConnectionState::Connecting) {
            return true;
        }

        if ($state === ConnectionState::Open && $this->client->statistics()->reconnects > $reconnectsBeforePing) {
            $this->lastUsedAt = $this->monotonicSeconds();
            $this->checkBeforeNextUse = false;

            return true;
        }

        return false;
    }

    /**
     * Awaits a call on the connection. When it fails other than with a JetStream reply, which proves the
     * server answered, the next operation checks the connection with a PING before using it. The client
     * may still report the connection Open after its socket died - releases before 2.10 after a failed
     * write, 2.10.0 after the server's fatal -ERR, and from 2.10.3 after 'maximum subscriptions exceeded'
     * when the server closes the connection right behind it, as it does when an account's subscription
     * limit is lowered - and a connection that silently stopped delivering only times out; without the
     * check, every operation after such a failure failed the same way (#49). A pull that got no
     * answer at all ({@see UNANSWERED_PULL}) counts as such a failure, though the client reports it as a
     * JetStream error: a half-open connection takes every write and delivers nothing, so without the check
     * each pull on it ended empty, and a consumer reported nothing to do until the heartbeat noticed.
     *
     * A pull refused at the subscription limit counts as a failure too (#76). The server refuses a SUB beyond the
     * limit and keeps the connection open, but it sends the same error when an account's limit is lowered below
     * what the connection holds, and then closes the connection about 20 ms later. The error cannot tell the two
     * apart, so the check stays: an open connection answers the PING and is kept, a closed one is replaced. A
     * request refused for lack of permission (PermissionViolationException, client 2.30.0) does not count, nor does a
     * pull refused that way (#130): the server answered it and keeps the connection open, as it does for every
     * publish of that user it refuses.
     *
     * The call is passed as a closure that starts it, not as its Future (#115). With zend.exception_ignore_args off,
     * the default without a php.ini, the trace of an exception raised in the event loop records the arguments of
     * every frame waiting on it, and a Future recorded there, holding that exception, makes a cycle that only the
     * cycle collector frees: one per pull that finds no messages. So the closure starts the call itself. One that
     * captures a Future made before it brings the cycle back, and so does a helper that takes the Future as a
     * parameter. The closure runs before the try, as the argument expression did, so a call that throws before it
     * returns a Future, such as a refused dial or a name the client refuses, leaves the connection check as it was.
     *
     * @template T
     * @param \Closure(): Future<T> $call
     * @return T
     */
    private function awaitOnConnection(\Closure $call): mixed
    {
        $future = $call();

        try {
            return $future->await();
        } catch (JetStreamException $reply) {
            if (str_starts_with($reply->getMessage(), self::UNANSWERED_PULL)) {
                $this->checkBeforeNextUse = true;
            }

            throw $reply;
        } catch (PermissionViolationException $refused) {
            // The server answered, refusing the publish for lack of permission, and kept the connection open.
            throw $refused;
        } catch (\Throwable $failure) {
            $this->checkBeforeNextUse = true;

            throw $failure;
        }
    }

    /**
     * Gives up a connection the transport can no longer use, so that the next step dials afresh.
     */
    private function dropConnection(): void
    {
        // A client that has closed has already released its socket.
        if ($this->client->state() !== ConnectionState::Closed) {
            try {
                $this->client->disconnect()->await();
            } catch (\Throwable) {
                // Closed or not, the connection is of no use any more.
            }
        }

        $this->jetStream = null;
        $this->lastUsedAt = null;
        $this->checkBeforeNextUse = false;
        $this->consumerUnreadableOnThisConnection = false;
        $this->apiLevelOnThisConnection = false;
        $this->apiLevelRefusedOnThisConnection = null;
        // As after close(): auto_setup verifies provisioning again on the new connection, where a stream
        // removed during the outage is recreated instead of being trusted from the latched flag.
        $this->autoSetupDone = false;
    }

    /**
     * Returns the JetStream context, connecting lazily if needed.
     *
     * @throws LogicException If connection succeeds but JetStream context is still null
     */
    private function jetStream(): JetStreamContext
    {
        $this->connectIfNeeded();

        if ($this->jetStream === null) {
            throw new LogicException('JetStream context is not available.');
        }

        $this->lastUsedAt = $this->monotonicSeconds();

        return $this->jetStream;
    }

    /**
     * Monotonic time in seconds, for measuring how long the connection sat idle. Exposed for testability.
     */
    protected function monotonicSeconds(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * Waits $seconds while the event loop goes on serving the connection. Exposed for testability.
     */
    protected function pause(float $seconds): void
    {
        delay($seconds);
    }

    /**
     * Applies configured failure strategy for failed deliveries.
     *
     * When {@see RetryHandler::NATS} is active, sends a NAK so JetStream redelivers
     * the message. Otherwise sends TERM so JetStream stops redelivery, allowing
     * Symfony's retry/failure transport to handle the failure.
     *
     * @param string $id The JetStream replyTo delivery token
     */
    private function handleFailedDelivery(string $id): void
    {
        if ($this->configuration->retryHandler() === RetryHandler::NATS) {
            $this->sendNak($id);

            return;
        }

        $this->sendTerm($id);
    }

    /**
     * Builds a minimal message wrapper used by JetStream ack/nak/term APIs.
     */
    private function buildAckMessage(string $replyTo): NatsMessage
    {
        return new NatsMessage(
            subject: $this->topic,
            sid: 0,
            replyTo: $replyTo,
            payload: ''
        );
    }

    /**
     * Verifies that the configured durable consumer was created with the expected pull settings.
     *
     * JetStream's consumer create is an update when the durable exists, so the reply normally carries what
     * {@see setup()} just wrote. The filter check is a guard for a server that ignored the request's
     * `filter_subjects` (NATS before 2.10 does not know the field and creates the consumer unfiltered).
     */
    private function assertConsumerMatchesConfiguration(ConsumerInfo $consumerInfo): void
    {
        if ($consumerInfo->streamName !== $this->streamName || $consumerInfo->name !== $this->configuration->consumer()) {
            throw new RuntimeException('Consumer was not created successfully.');
        }

        /** @var array<string, mixed> $config */
        $config = self::configOf($consumerInfo);

        if (($config['ack_policy'] ?? null) !== 'explicit') {
            throw new RuntimeException('Consumer ack policy must be explicit.');
        }

        if (($config['deliver_policy'] ?? null) !== 'all') {
            throw new RuntimeException('Consumer deliver policy must be all.');
        }

        $expectedFilters = $this->consumerFilterSubjects();
        $actualFilters = self::filterSubjectsOf($consumerInfo);

        foreach ($expectedFilters as $expectedFilter) {
            if (!self::matchedByOneOf($actualFilters, $expectedFilter)) {
                throw new RuntimeException(count($expectedFilters) === 1
                    ? 'Consumer filter subject does not match the configured topic.'
                    : sprintf(
                        'Consumer filter subjects [%s] do not match the topic and additional_subjects [%s].',
                        implode(', ', $actualFilters),
                        implode(', ', $expectedFilters),
                    ));
            }
        }

        if ($consumerInfo->push) {
            throw new RuntimeException('Consumer must be configured as a pull consumer.');
        }
    }

    /**
     * Runs one of setup()'s consumer requests, and runs it again while the cluster is still moving the consumer,
     * pausing CLUSTER_SETTLE_PAUSE before each new attempt: for up to CLUSTER_SETTLE_SECONDS while it answers
     * err_code 10008, "JetStream system temporarily unavailable", or 10059, "stream not found", and once after a
     * request it did not answer at all. Any other error, either code still there at the end, and a second
     * unanswered request propagate as before.
     *
     * A stream update that changes the replica count makes NATS move the stream's consumers to its new set of
     * servers. It does that after it has answered the update, so setup() reaches the consumer in the middle of the
     * move. A consumer whose leader was on a server the stream left has no leader until a remaining server takes
     * over, and a consumer request in that window is answered with 10008 (measured on nats-server 2.10.29 with
     * stream_replicas going from 2 to 1: the window lasts milliseconds). Before this, that failed the setup, and
     * running it again passed. In the same window a request can also be told that the stream setup() has just
     * created or updated is not found, or get no answer within request_timeout (both seen in the same
     * measurements); a stream that really went away in between still fails the setup, after the window. Both
     * requests repeated here are reads or idempotent: the consumer lookup, and the consumer create with the same
     * configuration.
     *
     * @template T
     * @param \Closure(): T $request
     * @return T
     */
    private function whileTheClusterSettles(\Closure $request): mixed
    {
        $deadline = $this->monotonicSeconds() + self::CLUSTER_SETTLE_SECONDS;
        $unanswered = false;
        while (true) {
            try {
                return $request();
            } catch (JetStreamException $exception) {
                $errCode = $exception->getErrCode();
                if (($errCode !== self::JS_ERR_CLUSTER_NOT_AVAILABLE && $errCode !== self::JS_ERR_STREAM_NOT_FOUND) || $this->monotonicSeconds() >= $deadline) {
                    throw $exception;
                }
            } catch (TimeoutException $timeout) {
                // Already request_timeout long, so asked once more whatever the deadline says, and not again.
                if ($unanswered) {
                    throw $timeout;
                }
                $unanswered = true;
            }
            $this->pause(self::CLUSTER_SETTLE_PAUSE);
        }
    }

    /**
     * Returns the replay policy to write to the durable consumer, or null to leave the field out.
     *
     * NATS refuses to change the replay policy of an existing durable consumer ("replay policy can not
     * be updated"), and it refuses in BOTH directions. Once a consumer exists as `original`, dropping
     * the option again does not restore `instant`: the transport would then omit the field, the server
     * would read that as a change back to its default, and reject it just the same. Verified against
     * nats-server 2.10 and 2.14, where removing the option from a consumer created as `original` fails
     * every subsequent setup() until the consumer is deleted.
     *
     * So the existing consumer's own value always wins, whatever the DSN says. The configured option
     * applies only to a consumer that does not exist yet, exactly like stream_retention applies only to
     * a stream that does not exist yet. That keeps setup() idempotent no matter how the option is
     * changed on a live deployment.
     *
     * @param ConsumerInfo|null $existingConsumer The live consumer setup() looked up, null when there is none yet
     */
    private function resolveReplayPolicy(?ConsumerInfo $existingConsumer): ?ReplayPolicy
    {
        if ($existingConsumer === null) {
            return $this->configuration->replayPolicy();
        }

        // A consumer reporting no replay policy is on the server default, so leaving the field out
        // matches it and avoids sending a value an older server might not understand.
        return $existingConsumer->replayPolicy();
    }

    /**
     * Returns the existing durable consumer, or null when it does not exist.
     *
     * Mirrors {@see getExistingStream()}: a 404 means the consumer is absent, anything else propagates. A 404 that
     * says the stream is not found (err_code 10059) propagates too: setup() has just created or updated the stream,
     * so the cluster is still moving it ({@see whileTheClusterSettles()}), and reading that as "no consumer" would
     * send the configured replay policy to a consumer that may have another one.
     */
    private function getExistingConsumer(): ?ConsumerInfo
    {
        try {
            return $this->awaitOnConnection(fn (): Future => $this->jetStream()->getConsumer($this->streamName, $this->configuration->consumer()));
        } catch (JetStreamException $exception) {
            if ($exception->getCode() === 404 && $exception->getErrCode() !== self::JS_ERR_STREAM_NOT_FOUND) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Writes the live consumer's metadata and description into the configuration setup() sends, so that they stay.
     *
     * nats-server takes the request for a durable consumer that exists as an update and replaces the stored
     * configuration with the one it received, metadata and description included: an entry or a description another
     * tool wrote (`nats consumer edit`, an operator's label) was cleared by every setup(), on one server and on a
     * cluster (measured on 2.10.29 and 2.15.3, #145). The transport has no option for either field, so it sends back
     * what the consumer has, read from the lookup the replay policy comes from.
     *
     * The live map goes back whole, names and values as the server reported them, its `_nats.` entries included: the
     * server drops `_nats.ver` and `_nats.level` from a request and writes `_nats.req.level` itself (read in its source
     * at v2.15.3; 2.10 writes none of them). It is decoded as a PHP array, and json_encode() writes an array whose
     * names are 0, 1, ... in order as a JSON list, which the server refuses ("invalid JSON", measured on 2.10.29 and
     * 2.15.3). So such a map goes back as an object, any other one as the array: an object cast would drop a name that
     * starts with a NUL byte. A consumer with no metadata, an empty map or a value that is no map sends no field (an
     * empty array would be the list `[]`), and a consumer with no description sends none. With no consumer yet,
     * neither field is sent.
     *
     * Not covered: an entry written between the lookup and the request is lost, as the consumer API has no conditional
     * update.
     */
    private function keepTheExistingConsumerLabels(ConsumerConfiguration $consumerConfiguration, ?ConsumerInfo $existingConsumer): void
    {
        if ($existingConsumer === null) {
            return;
        }

        $config = self::configOf($existingConsumer);

        $metadata = $config['metadata'] ?? null;
        if (is_array($metadata) && $metadata !== []) {
            $consumerConfiguration->set('metadata', array_is_list($metadata) ? (object) $metadata : $metadata);
        }

        $description = $existingConsumer->description();
        if ($description !== null) {
            $consumerConfiguration->description($description);
        }
    }

    /**
     * Returns the existing stream, or null when it does not exist.
     *
     * Detects existence deterministically via a JetStream stream-info lookup (a 404 means the stream
     * is absent), instead of matching server-specific "already in use" / "already exists" error
     * strings, whose wording varies across NATS versions. Any non-404 error propagates.
     */
    private function getExistingStream(): ?StreamInfo
    {
        try {
            return $this->awaitOnConnection(fn (): Future => $this->jetStream()->getStream($this->streamName));
        } catch (JetStreamException $exception) {
            if ($exception->getCode() === 404) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Describes a JetStream API rejection of {@see setup()}, adding what to do about the one the
     * transport can foresee.
     *
     * err_code 10123 ("can not move and scale a stream in a single update") comes back when one
     * STREAM.UPDATE changes the placement and the replica count: the server reads any difference in the
     * placement block as a request to move the stream and refuses a move combined with a scale, on
     * every version. The transport sends exactly that when stream_replicas and a placement option
     * change together on an existing stream, so the message says to stage the two changes and to wait
     * for the first one's replica migration, which the server runs in the background and does not
     * combine with a second change either. The update is not split here on purpose: with auto_setup a
     * setup() that applied one half and returned would latch the done flag and never apply the other,
     * and setup() has no way to wait for a migration. Only the update can produce the code, since
     * creating a stream or a consumer moves nothing.
     *
     * err_code 10100 ("filtered consumer not unique on workqueue stream") refuses the consumer when another
     * consumer of a work-queue stream already reads its subjects: see
     * {@see describeAWorkQueueSubjectReadByAnotherConsumer()}.
     *
     * Every other rejection keeps the plain wording with the server's message, so a placement no server
     * can satisfy (err_code 10005, "no suitable peers for placement") reads as the server put it.
     */
    private function describeSetupRejection(JetStreamException $exception): string
    {
        $message = "Failed to setup NATS stream '{$this->streamName}': " . $exception->getMessage();

        if ($exception->getErrCode() === self::JS_ERR_WORK_QUEUE_CONSUMER_NOT_UNIQUE) {
            return $message . $this->describeAWorkQueueSubjectReadByAnotherConsumer();
        }

        if ($exception->getErrCode() !== self::JS_ERR_STREAM_MOVE_AND_SCALE) {
            return $message;
        }

        return $message
            . '. NATS refuses to change the placement and the replica count of a stream in one update.'
            . ' Stage the two changes: run the setup with only one of them (for example the placement'
            . ' options as they were and the new stream_replicas), wait until "nats stream info" shows'
            . ' every replica as current, then run it again with the other change. With auto_setup every'
            . ' send() and get() repeats this update and fails until the configuration is staged.';
    }

    /**
     * What follows the server's words when it refuses the transport's consumer with err_code 10100: a stream with
     * work-queue retention lets one consumer read a subject, and another consumer already reads this transport's.
     *
     * Two applications on one work-queue stream get there when both create a consumer, typically one that only sends
     * with auto_setup on (Symfony 8.3's `consumable: false`): its setup() creates the transport's consumer as a
     * worker's does. Measured on nats-server 2.10.29 and 2.15.4 (#237): in one order every send of the sending
     * application fails, in the other the worker's setup() and every get() of the consuming one, and the messages wait
     * in a consumer nobody reads. The refusal names the consumers whose filters take one of this transport's filters,
     * read with one consumer list on this refusal only, and the ways out. A list that fails or is refused leaves the
     * names out and changes nothing else, so the caller still gets the setup's own exception.
     */
    private function describeAWorkQueueSubjectReadByAnotherConsumer(): string
    {
        $own = $this->configuration->consumer();
        $names = $this->otherConsumersReadingTheWorkQueueSubjects($own);
        $quoted = array_map(static fn (string $name): string => '"' . $name . '"', $names);

        [$holders, $that, $thatName] = match (count($quoted)) {
            0 => ['another consumer of the stream already reads', 'that consumer', 'that consumer\'s name'],
            1 => ["the consumer {$quoted[0]} already reads", $quoted[0], $quoted[0]],
            default => ['the consumers ' . implode(', ', $quoted) . ' already read', 'one of them', 'that consumer\'s name'],
        };

        return sprintf(
            '. A stream with work-queue retention lets only one consumer read a subject, and %s the subjects of this'
            . ' transport\'s consumer "%s" (%s). Ways out: (a) a transport that only sends needs no consumer: turn'
            . ' auto_setup off for it, and let the application that consumes set the stream up; (b) if %s was created'
            . ' by an application that only sends, delete it: its undelivered messages stay in the stream, and this'
            . ' transport\'s consumer then reads them; (c) if both applications are meant to read the same messages,'
            . ' set this transport\'s consumer option to %s, with every consumer and stream option the same as the other'
            . ' application\'s. With auto_setup every send() and get() repeats this setup and fails until one of these is'
            . ' done.',
            $holders,
            $own,
            implode(', ', $this->consumerFilterSubjects()),
            $that,
            $thatName,
        );
    }

    /**
     * The names of the stream's consumers other than $own whose filters take one of this transport's consumer
     * filters, or none when the list fails or is refused.
     *
     * @return list<string>
     */
    private function otherConsumersReadingTheWorkQueueSubjects(string $own): array
    {
        try {
            $consumers = $this->awaitOnConnection(fn (): Future => $this->jetStream()->listConsumers($this->streamName));
        } catch (\Throwable) {
            return [];
        }

        $names = [];
        foreach ($consumers as $consumer) {
            if ($consumer->name === $own) {
                continue;
            }

            foreach ($this->consumerFilterSubjects() as $subject) {
                if (self::consumerFiltersMatch($consumer, $subject)) {
                    $names[] = $consumer->name;

                    break;
                }
            }
        }

        return $names;
    }

    /**
     * Logs, in nats mode with max_deliver, that the stream is one where NATS deletes a message that reached max_deliver.
     * In that mode the message is the only record of a message that kept failing: Symfony's failure transport gets a
     * copy of every failed delivery with max_retries: 0, or none with retries left on (README, "Retry Handler
     * Behavior"). Measured on nats-server 2.10.29 to 2.15.2 (docs/symfony_retry_via.md), NATS deletes it:
     *
     * - from a stream with interest retention on a clustered server, which the stream info's cluster name tells: with
     *   replicas within seconds to about two minutes, with one replica at a restart;
     * - from one on a standalone server at a restart, before 2.12.9 and on 2.14.0;
     * - from a work-queue stream with more than one replica before 2.12.5.
     *
     * Nats mode keeps its behaviour in 5.x, so this only says so, once per setup(), and names the way out: retry_via:
     * nak with a failure transport, or a stream with limits or work-queue retention. The version is the connected
     * server's.
     */
    private function warnIfNatsModeLosesWhatMaxDeliverStops(?StreamInfo $stream): void
    {
        if ($this->configuration->retryHandler() !== RetryHandler::NATS || $this->configuration->maxDeliver() === null || $stream === null) {
            return;
        }

        $retention = $stream->retention();
        $replicas = $stream->replicas();
        $version = $this->client->serverInfo()?->version;

        $when = match (true) {
            $retention === RetentionPolicy::Interest && $stream->clusterName() !== null => 'a stream with interest retention on a clustered server',
            $retention === RetentionPolicy::Interest && (!self::serverVersionIsAtLeast($version, '2.12.9') || (self::serverVersionIsAtLeast($version, '2.14.0') && !self::serverVersionIsAtLeast($version, '2.14.1'))) => 'a stream with interest retention, at a restart of the server',
            $retention === RetentionPolicy::WorkQueue && $replicas > 1 && !self::serverVersionIsAtLeast($version, '2.12.5') => sprintf('a work-queue stream with %d replicas', $replicas),
            default => null,
        };
        if ($when === null) {
            return;
        }

        $this->logger?->warning(sprintf(
            'retry_handler=nats on stream "%s": NATS %s deletes a message that reached max_deliver from %s, so a message'
            . ' that keeps failing leaves nothing behind but the MAX_DELIVERIES advisory. Use retry_handler: symfony and'
            . ' retry_via: nak with a failure transport, or a stream with limits or work-queue retention (README, "Retry'
            . ' Handler Behavior").',
            $this->streamName,
            $version ?? 'of an unknown version',
            $when,
        ));
    }

    /** Whether $version, as a server reports it ("2.12.5", "v2.15.0-RC.1"), is $release or later; false when unknown. */
    private static function serverVersionIsAtLeast(?string $version, string $release): bool
    {
        $known = self::serverRelease($version);

        return $known !== null && version_compare($known, $release, '>=');
    }

    /**
     * The release a server's version names, as "major.minor.patch" ("v2.15.0-RC.1" is 2.15.0, "2.12" is 2.12.0), or
     * null when there is none to read. The one reading of a version for every check of one.
     */
    private static function serverRelease(?string $version): ?string
    {
        if ($version === null || preg_match('/^v?(\d+)\.(\d+)(?:\.(\d+))?/', $version, $parts) !== 1) {
            return null;
        }

        return $parts[1] . '.' . $parts[2] . '.' . ($parts[3] ?? '0');
    }

    /**
     * The config of a stream or consumer info, or none when the server's answer has none.
     *
     * @return array<mixed>
     */
    private static function configOf(StreamInfo|ConsumerInfo $info): array
    {
        return is_array($info->raw['config'] ?? null) ? $info->raw['config'] : [];
    }

    /**
     * Refuses scheduled_messages on a stream with interest retention where no consumer has interest in the delayed
     * subjects, "{topic}.delayed.<uuid>". NATS stores nothing published to a subject that no consumer's filter matches
     * on such a stream, and a schedule exists only once its message is stored, so every delayed message was lost,
     * though its publish was acknowledged: with retry_via: copy (the default) a message that failed once ran once and
     * was gone, with no failure-transport copy (measured on nats-server 2.15.2, one server and three replicas). NATS
     * calls this intended (ADR-51, "Stream Retention Interaction"; nats-server issue #7408).
     *
     * Checked by setup(), before it writes the stream ({@see assertTheStreamToSetUpKeepsDelayedMessages()}), which
     * auto_setup runs for the first get() or send(), and by a worker before its first pull, since a worker sends
     * Symfony's delayed retries; without auto_setup a process that only publishes is not checked. A stream with limits
     * or work-queue retention passes, and so does an interest stream with a consumer whose filter covers the delayed
     * subjects, such as one an operator added that nobody pulls from (ADR-51's pinning consumer). Once it passes it is
     * not checked again by this transport object. A stream or consumer list a user may not read is logged once and let
     * through, as the permission is the user's; in setup(), which reads the stream itself first
     * ({@see assertTheStreamToSetUpKeepsDelayedMessages()}), only the consumer list is. A stream that does not exist
     * is not checked yet: the pull reports it, or auto_setup creates it and checks it. Any other failure propagates, as
     * the pull's would: the first form of 5.9.1 took a failed dial for an unreadable stream, logged it, dialled again
     * for the pull, and never checked again on that transport object.
     *
     * @throws TransportException When the stream would drop every delayed message.
     */
    private function assertTheStreamKeepsDelayedMessages(?StreamInfo $stream): void
    {
        if (!$this->configuration->isScheduledMessagesEnabled() || $this->delayedMessagesChecked) {
            return;
        }

        try {
            $stream ??= $this->awaitOnConnection(fn (): Future => $this->jetStream()->getStream($this->streamName));
            if ($stream->retention() !== RetentionPolicy::Interest) {
                $this->delayedMessagesChecked = true;

                return;
            }

            $consumers = $this->awaitOnConnection(fn (): Future => $this->jetStream()->listConsumers($this->streamName));
        } catch (JetStreamException $missing) {
            if ($missing->getCode() !== 404) {
                throw $missing;
            }

            // No stream yet: the pull reports it, or auto_setup creates it and checks it then.
            return;
        } catch (PermissionViolationException $failure) {
            // A user who may not read the stream or its consumers: refused again on every connection.
            $this->delayedMessagesChecked = true;
            $this->logger?->warning(sprintf(
                'scheduled_messages on stream "%s": the stream and its consumers could not be read (%s), so the transport'
                . ' could not check that the stream keeps delayed messages. A stream with interest retention keeps them'
                . ' only while a consumer has interest in "%s".',
                $this->streamName,
                $failure->getMessage(),
                $this->delayedSubjectPattern(),
            ));

            return;
        }

        // A subject send() could publish to: no filter names a fresh UUID.
        $delayedSubject = $this->topic . '.delayed.' . Uuid::v4();
        foreach ($consumers as $consumer) {
            if (self::consumerFiltersMatch($consumer, $delayedSubject)) {
                $this->delayedMessagesChecked = true;

                return;
            }
        }

        throw $this->delayedMessagesWouldBeLost();
    }

    /**
     * The check of {@see assertTheStreamKeepsDelayedMessages()} for setup(), made before setup() creates or updates the
     * stream: on the stream that exists, with its retention, which an update keeps, or on the configuration of the one
     * setup() would create, whose consumers do not exist yet. NATS turns allow_msg_schedules on with the write and
     * never turns it off again, so a refusal after the write, as up to the first form of 5.9.1, left the stream with
     * schedules on, and the first remedy the refusal names, turning scheduled_messages off, then failed with "message
     * schedules can not be disabled".
     *
     * The stream that exists is read here with {@see getExistingStream()}, so a user who may not read it
     * ($JS.API.STREAM.INFO.<stream>) fails setup(), and with auto_setup the get() or send() that ran it, where the check
     * before the first pull logs the refusal and lets the worker go on (#130). A consumer list the user may not read is
     * let through with a warning here too.
     */
    private function assertTheStreamToSetUpKeepsDelayedMessages(StreamConfiguration $streamConfiguration): void
    {
        if ($this->delayedMessagesChecked) {
            return;
        }

        $existing = $this->getExistingStream();
        if ($existing !== null) {
            $this->assertTheStreamKeepsDelayedMessages($existing);

            return;
        }

        if (($streamConfiguration->toArray()['retention'] ?? 'limits') === 'interest') {
            throw $this->delayedMessagesWouldBeLost();
        }

        $this->delayedMessagesChecked = true;
    }

    /**
     * The refusal of scheduled_messages on a stream with interest retention where no consumer has interest in the
     * delayed subjects, with the ways out.
     */
    private function delayedMessagesWouldBeLost(): TransportException
    {
        return new TransportException(sprintf(
            'scheduled_messages on stream "%s": the stream has interest retention and no consumer has interest in "%s",'
            . ' so NATS would store none of the delayed messages this transport publishes there, Symfony\'s delayed'
            . ' retries included, and each would be lost. Turn scheduled_messages off (with retry_via: nak, retries wait'
            . ' through a NAK instead), use a stream with limits or work-queue retention, or add a durable consumer'
            . ' filtered on "%s" that nobody pulls from, which keeps the delayed messages until they are due.',
            $this->streamName,
            $this->delayedSubjectPattern(),
            $this->delayedSubjectPattern(),
        ));
    }

    /**
     * Whether a consumer's filters take $subject: a consumer without a filter takes every subject of its stream.
     */
    private static function consumerFiltersMatch(ConsumerInfo $consumer, string $subject): bool
    {
        $filters = $consumer->filterSubjects();

        if ($filters === []) {
            return true;
        }

        foreach ($filters as $filter) {
            if (self::subjectMatches($filter, $subject)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the NATS subject filter $filter matches $subject: "*" takes one token, a final ">" one or more.
     * $subject may be a filter itself, which matches when $filter covers it.
     */
    private static function subjectMatches(string $filter, string $subject): bool
    {
        $filterTokens = explode('.', $filter);
        $subjectTokens = explode('.', $subject);
        foreach ($filterTokens as $position => $token) {
            if ($token === '>') {
                return count($subjectTokens) > $position;
            }

            if (!isset($subjectTokens[$position]) || $subjectTokens[$position] === '>' || ($token !== '*' && $token !== $subjectTokens[$position])) {
                return false;
            }
        }

        return count($filterTokens) === count($subjectTokens);
    }

    /**
     * The reason the JetStream of this account cannot schedule messages, or null when it can.
     *
     * NATS before 2.12 has no message schedules, and says nothing about it: it ignores the stream's
     * allow_msg_schedules setting, so setup() succeeded there, and it stores a message published with the
     * Nats-Schedule headers on its delayed subject and never delivers it (measured on nats-server 2.9.25, 2.10.29
     * and 2.11.17). The client reports a feature as unsupported only when the server rejects the setting, which
     * those servers do not, so the transport asks the JetStream it uses: the JetStream API level (ADR-44) of the
     * account info, read through the transport's own context, so under jetstream_domain or jetstream_api_prefix.
     * NATS 2.12.0 reports level 2, 2.11 level 1, and a server before 2.11 none.
     *
     * Up to 5.12.2 the version the connected server gave when the connection opened decided. On a leaf node that is
     * the leaf node's release, not the one of the hub whose JetStream holds the stream: a leaf node before 2.12 in
     * front of a newer hub was refused, and a newer leaf node in front of a hub before 2.12 let a setup through that
     * then failed on the hub's reply, after it had written the stream without schedules, whose delayed messages
     * were stored and never delivered. In a cluster the meta leader answers the account info, with its own level.
     *
     * The level is read once per connection ({@see jetStreamApiLevel()}). When it cannot be read, that version
     * decides, as up to 5.12.2, and a server that gave none, or one this cannot read, is let through, for the server to
     * decide.
     */
    private function schedulesUnsupportedByTheServer(): ?UnsupportedFeatureException
    {
        $version = $this->client->serverInfo()?->version;
        [$level, $unreadable] = $this->jetStreamApiLevel();

        if ($level !== false) {
            if ($level !== null && $level >= self::SCHEDULES_API_LEVEL) {
                return null;
            }

            return $this->refusalOfSchedules(
                $version,
                $level === null ? 'the JetStream of this account reports no API level' : sprintf('the JetStream of this account reports API level %d', $level),
                sprintf('message schedules need API level %d', self::SCHEDULES_API_LEVEL),
            );
        }

        // A version the transport cannot read is let through: the server's own refusal of the option still stands.
        $release = self::serverRelease($version);
        if ($version === null || $release === null || version_compare($release, self::SCHEDULES_SINCE, '>=')) {
            return null;
        }

        return $this->refusalOfSchedules(
            $version,
            sprintf('the connected server reports %s', $version),
            sprintf('the JetStream API level could not be read (%s)', rtrim((string) $unreadable, '.')),
        );
    }

    /**
     * The JetStream API level (ADR-44) of the JetStream the transport uses, as its account info reports it, read
     * through the transport's own context, so under jetstream_domain or jetstream_api_prefix: [level, null] once read,
     * with a level of null for a JetStream before 2.11, which reports none; [false, why] when it could not be read.
     * NATS 2.11 reports level 1, 2.12.0 level 2. In a cluster the meta leader answers, with its own level.
     *
     * The one read of the level for {@see schedulesUnsupportedByTheServer()} and
     * {@see metadataUnsupportedByTheServer()}, so that their rules cannot drift apart: it is read once per connection,
     * whichever asks first. As for the consumer read of {@see consumersMaxDeliver()}, only a refusal stops the asking on
     * the connection, as the permission is the user's: a JetStream error, a read that fails on the connection, and one
     * that gets no answer within request_timeout leave the decision to the version for this call only, and the next one
     * asks again. Any other exception propagates.
     *
     * @return array{int|false|null, string|null}
     */
    private function jetStreamApiLevel(): array
    {
        if ($this->apiLevelOnThisConnection !== false) {
            return [$this->apiLevelOnThisConnection, null];
        }

        if ($this->apiLevelRefusedOnThisConnection !== null) {
            return [false, $this->apiLevelRefusedOnThisConnection];
        }

        try {
            $level = $this->awaitOnConnection(fn (): Future => $this->jetStream()->accountInfo())->apiLevel;
            $this->apiLevelOnThisConnection = $level;

            return [$level, null];
        } catch (PermissionViolationException $refused) {
            $this->apiLevelRefusedOnThisConnection = $refused->getMessage();

            return [false, $refused->getMessage()];
        } catch (JetStreamException|ConnectionException|TimeoutException $unanswered) {
            return [false, $unanswered->getMessage()];
        }
    }

    /**
     * The reason the JetStream the transport uses cannot hold stream metadata, or null when it may.
     *
     * NATS before 2.10 has no `metadata` on a stream, and says nothing about it: it drops the field, so setup()
     * would succeed there and leave a stream without the entries stream_metadata names (measured on nats-server
     * 2.9.25). The transport reads the version the server gave when the connection opened, and lets 2.10 or later
     * through, and a version it cannot read, without another request.
     *
     * On a leaf node under jetstream_domain that is the leaf node's release, not the one of the hub that holds the
     * stream. So before it refuses a version before 2.10, the transport asks for the JetStream API level of the
     * JetStream it uses ({@see jetStreamApiLevel()}, once per connection, shared with scheduled_messages): a level of
     * 1 or more proves 2.11 or later, which keeps the entries (measured: a leaf node of 2.9.25 in front of a hub of
     * 2.11.17 reads level 1, of 2.15.3 level 5). No level cannot tell 2.9 from 2.10, which both report none, so a
     * leaf node before 2.10 in front of a 2.10 hub stays refused, and a refusal says what the level read gave. The
     * reverse, a hub before 2.10 behind a newer leaf node, passes this check: {@see assertTheStreamKeptItsMetadata()}
     * fails the setup after the write.
     */
    private function metadataUnsupportedByTheServer(): ?UnsupportedFeatureException
    {
        $version = $this->client->serverInfo()?->version;
        $release = self::serverRelease($version);
        if ($version === null || $release === null || version_compare($release, self::METADATA_SINCE, '>=')) {
            return null;
        }

        [$level, $unreadable] = $this->jetStreamApiLevel();
        if (is_int($level) && $level >= self::METADATA_API_LEVEL) {
            return null;
        }

        $whatDecided = sprintf('the connected server reports %s, which would drop it, and ', $version) . match (true) {
            $level === false => sprintf('the JetStream API level could not be read (%s)', rtrim((string) $unreadable, '.')),
            $level === null => sprintf('the JetStream of this account reports no API level (%d or more shows NATS 2.11 or later)', self::METADATA_API_LEVEL),
            default => sprintf('the JetStream of this account reports API level %d (%d or more shows NATS 2.11 or later)', $level, self::METADATA_API_LEVEL),
        };
        $refusal = new UnsupportedFeatureException(
            'metadata',
            self::METADATA_SINCE,
            $version,
            sprintf('Stream metadata requires NATS server %s+, but %s.', self::METADATA_SINCE, $whatDecided),
        );
        $this->whatDecidedRefusals[$refusal] = $whatDecided;

        return $refusal;
    }

    /**
     * Fails setup() when the stream that the JetStream returned for the create or the update lacks an entry
     * stream_metadata sets, or has another value for it: the JetStream that holds the stream dropped the field, as
     * NATS before 2.10 does without a word.
     *
     * {@see metadataUnsupportedByTheServer()} reads the connected server, which on a leaf node under jetstream_domain
     * is the leaf node, so a leaf node of 2.10 or later in front of a hub before 2.10 passes it. Only the reply of the
     * write tells (measured: leaf nodes of 2.10.29, 2.11.17 and 2.15.3 in front of a hub of 2.9.25 get no `metadata`
     * in the reply of the create, nor on the stream). By then the stream exists, as a setup without the option would
     * leave it, and the setup fails rather than go on without the entries. The next setup fails the same way: the hub
     * answers its create with the stream as it is, which the create would make again (measured on 2.9.25).
     *
     * Only the names the option sets are compared: the server writes `_nats.` entries of its own from 2.11 on, and
     * other tools write theirs. An entry given null is not checked, as a JetStream without metadata has nothing to
     * remove it from.
     *
     * @param string $written "create" or "update", the request that returned $stream
     */
    private function assertTheStreamKeptItsMetadata(?StreamInfo $stream, string $written): void
    {
        $wanted = $this->configuration->streamMetadata();
        if ($wanted === null) {
            return;
        }

        $kept = $stream === null ? null : (self::configOf($stream)['metadata'] ?? null);
        $kept = is_array($kept) ? $kept : [];
        $dropped = [];
        foreach ($wanted as $name => $value) {
            if (($kept[$name] ?? null) !== $value) {
                $dropped[] = $name;
            }
        }

        if ($dropped === []) {
            return;
        }

        $whatDecided = sprintf(
            "after the %s the stream '%s' lacks the entries it sets (%s): the JetStream that holds it (on a leaf node under jetstream_domain, the hub's) is older than %s and dropped them",
            $written,
            $this->streamName,
            implode(', ', $dropped),
            self::METADATA_SINCE,
        );
        $refusal = new UnsupportedFeatureException(
            'metadata',
            self::METADATA_SINCE,
            null,
            sprintf('Stream metadata requires NATS server %s+, but %s.', self::METADATA_SINCE, $whatDecided),
        );
        $this->whatDecidedRefusals[$refusal] = $whatDecided;

        throw $refusal;
    }

    /**
     * Whether the JetStream that holds the stream is older than NATS 2.10, which has no consumer `filter_subjects`
     * and leaves a consumer created with them unfiltered (#112), judged by the stream it returned. From 2.10.0 on the
     * config of a stream in every reply (create, update, info) has `compression`, written even when it is "none";
     * 2.9 has no such setting (nats-server's `server/stream.go` at v2.9.25, and at v2.10.0 to v2.15.3; measured in the
     * create's reply of 2.9.25, 2.10.29, 2.11.17 and 2.15.3, #212). On a leaf node under jetstream_domain that is the
     * hub's JetStream, which neither the connected server's INFO nor the JetStream API level tells: 2.9 and 2.10
     * report no level.
     *
     * setup() asks it of the create's reply, and of the stream as it exists before the update, never of the update's
     * reply: by then the update would have added the patterns to the stream of a JetStream before 2.10. With
     * additional_subjects set it refuses such a JetStream right there, recording what decided for
     * {@see describeUnsupportedFeature()}: after the create the stream is written and its consumer is not, before the
     * update nothing is. Without the option the answer decides the filters the consumer gets
     * ({@see filterSubjectsKeepingThoseOf()}).
     *
     * A reply without a config cannot tell, which in practice only a test double's `Future::complete()` gives: it is
     * let through, and the client's reply check at the consumer write stays the guard.
     *
     * @param string $request "create" for the create's reply, "read" for the stream as it exists
     *
     * @throws UnsupportedFeatureException With additional_subjects set, when the JetStream is older than 2.10.
     */
    private function jetStreamPredatesFilterSubjects(?StreamInfo $stream, string $request): bool
    {
        $config = $stream === null ? [] : self::configOf($stream);
        if ($config === [] || array_key_exists('compression', $config)) {
            return false;
        }

        if ($this->configuration->additionalSubjects() === []) {
            return true;
        }

        $whatDecided = sprintf(
            "the stream '%s' %s has no 'compression' setting, which every JetStream of %s or later reports: the JetStream that holds it (on a leaf node under jetstream_domain, the hub's) is older than %s and would leave the consumer without a filter. %s",
            $this->streamName,
            $request === 'create' ? 'that the create returned' : 'as it exists',
            self::FILTER_SUBJECTS_SINCE,
            self::FILTER_SUBJECTS_SINCE,
            $request === 'create' ? 'The stream was written, its consumer was not' : 'Nothing was written',
        );
        $refusal = new UnsupportedFeatureException(
            'filter_subjects',
            self::FILTER_SUBJECTS_SINCE,
            null,
            sprintf('filter_subjects requires NATS Server >= %s, but %s.', self::FILTER_SUBJECTS_SINCE, $whatDecided),
        );
        $this->whatDecidedRefusals[$refusal] = $whatDecided;

        throw $refusal;
    }

    /**
     * Builds an actionable message for a version-gated feature the connected server is too old for.
     *
     * The features this transport enables are `filter_subjects` (via `additional_subjects`), `allow_msg_schedules`
     * (via `scheduled_messages`) and a stream's `metadata` (via `stream_metadata`), so those cases get a tailored
     * hint; anything else falls back to a generic message.
     */
    private function describeUnsupportedFeature(UnsupportedFeatureException $exception): string
    {
        $serverVersion = $exception->serverVersion ?? 'an older version';

        if ($this->configuration->additionalSubjects() !== [] && $exception->feature === 'filter_subjects') {
            return sprintf(
                "The 'additional_subjects' option requires NATS Server >= %s, but %s. Remove additional_subjects or upgrade NATS.",
                $exception->requiredVersion,
                $this->whatDecidedRefusals[$exception] ?? "the JetStream that holds the consumer (on a leaf node under jetstream_domain, the hub's) did not take its filter_subjects after the stream was written, so check the consumer's filters",
            );
        }

        if ($this->configuration->isScheduledMessagesEnabled() && $exception->feature === 'allow_msg_schedules') {
            return sprintf(
                "The 'scheduled_messages' option requires NATS Server >= %s, but %s. Disable scheduled_messages or upgrade NATS.",
                $exception->requiredVersion,
                $this->whatDecidedRefusals[$exception] ?? 'the connected server reports ' . $serverVersion,
            );
        }

        if ($exception->feature === 'metadata') {
            return sprintf(
                "The 'stream_metadata' option requires NATS Server >= %s, but %s. Remove stream_metadata or upgrade NATS.",
                $exception->requiredVersion,
                $this->whatDecidedRefusals[$exception] ?? 'the connected server reports ' . $serverVersion . ', which would drop it',
            );
        }

        return sprintf(
            "NATS Server feature '%s' requires version >= %s, but the connected server reports %s.",
            $exception->feature,
            $exception->requiredVersion,
            $serverVersion,
        );
    }

    /**
     * A refusal of scheduled_messages by {@see schedulesUnsupportedByTheServer()}, which keeps what decided it for
     * {@see describeUnsupportedFeature()}.
     *
     * @param string $decidedBy What the transport read, such as "the JetStream of this account reports API level 1".
     * @param string $because   Why that rules schedules out.
     */
    private function refusalOfSchedules(?string $version, string $decidedBy, string $because): UnsupportedFeatureException
    {
        $whatDecided = $decidedBy . ', and ' . $because;
        $refusal = new UnsupportedFeatureException(
            'allow_msg_schedules',
            self::SCHEDULES_SINCE,
            $version,
            sprintf('Message schedules require NATS server %s+, but %s.', self::SCHEDULES_SINCE, $whatDecided),
        );
        $this->whatDecidedRefusals[$refusal] = $whatDecided;

        return $refusal;
    }

    /**
     * Builds the typed stream configuration managed by this transport.
     *
     * Used directly to create the stream (via {@see JetStreamContext::addStream()}) and, on the update
     * path, via {@see StreamConfiguration::toArray()} so the managed fields have a single definition.
     * {@see StreamConfiguration::maxAge()} performs the seconds→nanoseconds conversion internally.
     *
     * @param list<string> $subjects
     */
    private function buildManagedStreamConfiguration(array $subjects): StreamConfiguration
    {
        $streamConfiguration = (new StreamConfiguration($this->streamName))
            ->subjects(...$subjects)
            ->storage($this->configuration->streamStorage());

        if ($this->configuration->streamMaxAgeSeconds() > 0) {
            $streamConfiguration->maxAge($this->configuration->streamMaxAgeSeconds());
        }

        if ($this->configuration->streamMaxBytes() !== null) {
            $streamConfiguration->maxBytes($this->configuration->streamMaxBytes());
        }

        if ($this->configuration->streamMaxMessages() !== null) {
            $streamConfiguration->maxMessages($this->configuration->streamMaxMessages());
        }

        if ($this->configuration->streamMaxMessagesPerSubject() !== null) {
            $streamConfiguration->maxMsgsPerSubject($this->configuration->streamMaxMessagesPerSubject());
        }

        if ($this->configuration->streamMaxMessageSize() !== null) {
            $streamConfiguration->maxMsgSize($this->configuration->streamMaxMessageSize());
        }

        if ($this->configuration->streamMaxConsumers() !== null) {
            $streamConfiguration->maxConsumers($this->configuration->streamMaxConsumers());
        }

        // At least 1: NatsTransportConfiguration::streamReplicas() reads an unset option as one replica. The update
        // path keeps an existing stream's count when the option is unset ({@see buildUpdatedStreamConfiguration()}).
        $streamConfiguration->replicas($this->configuration->streamReplicas());

        // Retention is set only at creation - NATS rejects changing it on an existing stream, so the
        // update path ({@see buildUpdatedStreamConfiguration()}) preserves the server value instead.
        $retention = $this->configuration->streamRetention();
        if ($retention !== null) {
            $streamConfiguration->retention($retention);
        }

        $discard = $this->configuration->streamDiscard();
        if ($discard !== null) {
            $streamConfiguration->discard($discard);
        }

        if ($this->configuration->streamDuplicateWindowSeconds() !== null) {
            $streamConfiguration->duplicateWindow($this->configuration->streamDuplicateWindowSeconds());
        }

        $compression = $this->configuration->streamCompression();
        if ($compression !== null) {
            // The client models compression as a plain string field, so unwrap the local enum here.
            $streamConfiguration->compression($compression->value);
        }

        if ($this->configuration->streamDescription() !== null) {
            $streamConfiguration->description($this->configuration->streamDescription());
        }

        if ($this->configuration->streamDenyDelete() !== null) {
            $streamConfiguration->denyDelete($this->configuration->streamDenyDelete());
        }

        if ($this->configuration->streamDenyPurge() !== null) {
            $streamConfiguration->denyPurge($this->configuration->streamDenyPurge());
        }

        if ($this->configuration->streamAllowDirect() !== null) {
            $streamConfiguration->allowDirect($this->configuration->streamAllowDirect());
        }

        if ($this->configuration->streamAllowRollupHeaders() !== null) {
            $streamConfiguration->allowRollupHeaders($this->configuration->streamAllowRollupHeaders());
        }

        // Placement has no dedicated setter on the client's StreamConfiguration, so it goes through the
        // generic escape hatch. The block is built by the configuration object so cluster-only,
        // tags-only and combined placements all serialize the way the JetStream API expects.
        $placement = $this->configuration->streamPlacement();
        if ($placement !== null) {
            $streamConfiguration->set('placement', $placement);
        }

        // As an object, through the generic setter: PHP stores a name that is a decimal integer, such as "7", as an
        // integer key, and an array with the keys 0, 1, ... is encoded as a JSON list, which the server refuses.
        $metadata = $this->configuration->streamMetadata();
        if ($metadata !== null) {
            $streamConfiguration->set('metadata', (object) $metadata);
        }

        if ($this->configuration->isScheduledMessagesEnabled()) {
            $streamConfiguration->set('allow_msg_schedules', true);
        }

        return $streamConfiguration;
    }

    /**
     * Returns the subjects this transport needs to be present on the stream.
     *
     * @return list<string>
     */
    private function buildDesiredSubjects(): array
    {
        $subjects = $this->consumerFilterSubjects();
        if ($this->configuration->isScheduledMessagesEnabled()) {
            $subjects[] = $this->delayedSubjectPattern();
        }

        return $subjects;
    }

    /**
     * The transport-managed wildcard subject that holds scheduled messages until their delivery time.
     *
     * Defined once so the add ({@see buildDesiredSubjects()}) and drop ({@see buildUpdatedStreamConfiguration()})
     * sides of the scheduled-messages toggle can never disagree on the pattern. This is distinct from the
     * per-message publish subject `{topic}.delayed.{uuid}` built in {@see send()}.
     */
    private function delayedSubjectPattern(): string
    {
        return $this->topic . '.delayed.>';
    }

    /**
     * Builds the update payload for an existing stream while preserving server-side fields.
     *
     * @param array<string, mixed> $managedOptions
     * @param list<string>         $desiredSubjects
     * @return array<string, mixed>
     */
    private function buildUpdatedStreamConfiguration(
        StreamInfo $streamInfo,
        array $managedOptions,
        array $desiredSubjects,
    ): array {
        /** @var array<string, mixed> $serverConfiguration */
        $serverConfiguration = self::configOf($streamInfo);
        unset($serverConfiguration['name']);
        $serverConfiguration = $this->normalizeStreamConfigurationForUpdate($serverConfiguration);

        // StreamInfo::fromArray() reads its subjects from this same config entry.
        $serverSubjects = $this->normalizeSubjects($serverConfiguration['subjects'] ?? []);
        $mergedSubjects = $this->mergeSubjects($serverSubjects, $desiredSubjects);

        // When scheduled messages are disabled, actively drop the transport-managed '{topic}.delayed.>'
        // subject so a stream that previously had scheduling enabled does not keep an orphaned binding.
        // mergeSubjects() only ever adds, so without this an operator turning scheduled_messages off
        // could never remove it. Only this transport's own pattern is dropped; operator-added subjects
        // are preserved. Pairs with the allow_msg_schedules=false clearing below.
        if (!$this->configuration->isScheduledMessagesEnabled()) {
            $delayedSubject = $this->delayedSubjectPattern();
            $mergedSubjects = array_values(array_filter(
                $mergedSubjects,
                static fn (string $subject): bool => $subject !== $delayedSubject,
            ));
        }

        $updatedConfiguration = array_merge($serverConfiguration, $managedOptions, [
            'subjects' => $mergedSubjects,
        ]);

        // Placement is merged field by field instead of being taken from $managedOptions as a block,
        // see resolveUpdatedStreamPlacement(). The array_merge above replaced the live block whenever an
        // option is configured, so the merge starts again from the live value.
        $placement = $this->resolveUpdatedStreamPlacement($serverConfiguration['placement'] ?? null);
        if ($placement === null) {
            unset($updatedConfiguration['placement']);
        } else {
            $updatedConfiguration['placement'] = $placement;
        }

        // Metadata is merged entry by entry too, see resolveUpdatedStreamMetadata(): the array_merge above
        // replaced the live map with the configured entries alone.
        $metadata = $this->resolveUpdatedStreamMetadata($serverConfiguration['metadata'] ?? null);
        if ($metadata === null) {
            unset($updatedConfiguration['metadata']);
        } else {
            $updatedConfiguration['metadata'] = $metadata;
        }

        // The transport authoritatively manages these retention limits. On update we always write
        // the value - including JetStream's "unlimited" sentinels (max_age 0, others -1) when the
        // option is unset - so a previously-configured limit is actually relaxed/cleared instead of
        // being preserved from the existing server configuration by the array_merge above. An unset
        // stream_max_age reads as 0 seconds, which is 0 nanoseconds.
        $updatedConfiguration['max_age'] = $this->configuration->streamMaxAgeSeconds() * self::SECONDS_TO_NANOSECONDS;
        $updatedConfiguration['max_bytes'] = $this->configuration->streamMaxBytes() ?? -1;
        $updatedConfiguration['max_msgs'] = $this->configuration->streamMaxMessages() ?? -1;
        $updatedConfiguration['max_msgs_per_subject'] = $this->configuration->streamMaxMessagesPerSubject() ?? -1;

        // NATS refuses a stream whose duplicate window is larger than a finite max age. The window is
        // usually inherited from the live server config (the transport only writes it when
        // stream_duplicate_window is set), so lowering stream_max_age on a stream that is on the
        // server's 2-minute default window produces exactly that rejection. The build-time validator
        // cannot see it, because it only compares options the caller actually supplied. Clamp the
        // window to the max age here, which is what the server itself does when a stream is created.
        $maxAgeNanoseconds = TypeCoercion::intValue($updatedConfiguration['max_age']);
        $duplicateWindowNanoseconds = TypeCoercion::intValue($updatedConfiguration['duplicate_window'] ?? 0);
        if ($maxAgeNanoseconds > 0 && $duplicateWindowNanoseconds > $maxAgeNanoseconds) {
            $updatedConfiguration['duplicate_window'] = $maxAgeNanoseconds;
        }

        // max_consumers and max_msg_size are deliberately NOT in the authoritative list above, because
        // this transport never wrote either field before these options existed. Both are therefore
        // fields an operator may have set out of band on a live stream, and resetting them would be a
        // behaviour change nobody asked for:
        //
        //  - max_consumers: NATS up to and including 2.11 refuses to change it at all, so writing the
        //    unlimited sentinel makes setup() fail permanently for anyone on the ^2.9 range this
        //    library supports whose stream has a consumer limit, and silently clears it on 2.12+.
        //  - max_msg_size: mutable on every supported version, so it fails silently rather than
        //    loudly - a stream capped at 1 MiB by an operator would be reset to unlimited on the next
        //    setup() run, with nothing in the output to say so.
        //  - placement (stream_placement_cluster / stream_placement_tags): pinned by operators in
        //    clustered deployments; dropping it would let the server migrate the stream's replicas
        //    onto arbitrary peers. Each option replaces only its own field of the live block, see
        //    resolveUpdatedStreamPlacement() above.
        //
        // Preservation works by echo, not by omission: a field left out of a STREAM.UPDATE payload is
        // read as the Go zero value and reset (verified against nats-server), so the values survive
        // only because getStream() returns them in $serverConfiguration and the array_merge above
        // carries them through.
        if (array_key_exists('storage', $serverConfiguration)) {
            $updatedConfiguration['storage'] = $serverConfiguration['storage'];
        }

        // Retention, like storage, is immutable on an existing stream: NATS rejects an update that
        // changes it. Preserve the server's value so update never attempts the change - a different
        // stream_retention in the DSN is silently ignored on an existing stream; recreate the stream to
        // change it. buildManagedStreamConfiguration() sets retention only at creation time.
        if (array_key_exists('retention', $serverConfiguration)) {
            $updatedConfiguration['retention'] = $serverConfiguration['retention'];
        }

        // deny_delete and deny_purge can be switched on but never off: NATS rejects an update that
        // cancels either one ("stream configuration update can not cancel deny message deletes" /
        // "... can not cancel deny purge"), on every supported version. Since the README shows
        // stream_deny_delete: false as a sample value, a stream that has the flag set would otherwise
        // fail every setup() from then on. Keep the server's value whenever it is already denied.
        // allow_direct and allow_rollup_hdrs were measured to be freely mutable in both directions, so
        // they stay with the array_merge above and remain changeable.
        foreach (['deny_delete', 'deny_purge'] as $oneWayFlag) {
            if (($serverConfiguration[$oneWayFlag] ?? false) === true) {
                $updatedConfiguration[$oneWayFlag] = true;
            }
        }

        // Preserve the existing replica count unless stream_replicas was explicitly configured.
        // The managed default (num_replicas = 1) would otherwise overwrite the server value via the
        // array_merge above and silently downscale a stream created with more replicas (e.g. in a
        // cluster), eliminating its high-availability/durability with no warning.
        if (!$this->configuration->hasExplicitStreamReplicas() && array_key_exists('num_replicas', $serverConfiguration)) {
            $updatedConfiguration['num_replicas'] = $serverConfiguration['num_replicas'];
        }

        // Authoritatively manage allow_msg_schedules: write true when scheduled_messages is enabled,
        // and explicitly false when it is disabled on a stream that previously had the flag set, so
        // turning the option off actually clears it instead of the array_merge preserving the server's
        // true. When the flag is off and the server never had it, leave it absent so the field is not
        // sent to a server too old to understand it (NATS < 2.12).
        if ($this->configuration->isScheduledMessagesEnabled()) {
            $updatedConfiguration['allow_msg_schedules'] = true;
        } elseif (array_key_exists('allow_msg_schedules', $serverConfiguration)) {
            $updatedConfiguration['allow_msg_schedules'] = false;
        }

        /** @var array<string, mixed> $updatedConfiguration */
        return $updatedConfiguration;
    }

    /**
     * Resolves the `metadata` map a STREAM.UPDATE carries for an existing stream, or null to leave the field out.
     *
     * The live map is the starting point, as the live block is for the placement
     * ({@see resolveUpdatedStreamPlacement()}): the server reads a missing field as the Go zero value and clears
     * it, and other tools write entries of their own there, such as the group an operator's tooling selects streams
     * by. Each entry stream_metadata names is set or removed, and nothing else changes:
     *
     *  - a name the live map has gets the configured value;
     *  - a name it does not have is added;
     *  - a name given null is removed, and one the live map does not have is no change;
     *  - every other live entry stays;
     *  - with the option unset the live map goes back as it is.
     *
     * Unlike a field of the placement, an entry can be removed: a metadata entry is a label, and removing one
     * moves nothing, while clearing a placement field lets the server move the stream's replicas. When the last
     * entry goes, the field is left out, which is how the server is told to clear the map.
     *
     * The server's own entries (`_nats.ver`, `_nats.level` and `_nats.req.level`, from 2.11 on) go back with the
     * rest: the server drops the first two from every request and sets all three again itself, and the builder
     * keeps stream_metadata from naming any, to set or to remove.
     *
     * The live map is taken as it came: its names and values are not trimmed, checked or dropped, since the server
     * has no rule on names other than the size of the map, and another tool may have written a name with space
     * around it, an empty one, or two that differ by a space only. Only the configured side is normalized (by the
     * builder: names trimmed, values strings), so a configured name sets or removes the live entry of exactly that
     * name. A live value that is no map reads as none.
     *
     * A map whose names are exactly 0, 1, ... in that order is a list to PHP and encodes as a JSON list, which the
     * server refuses, so that map goes out as an object, and its names reach the server as names. Any other map goes
     * out as the array itself, which encodes as a JSON object already: an object would lose a name that starts with
     * a NUL byte, since json_encode() leaves such a property out (PHP's mark of a private or protected one), and the
     * server stores such a name like any other (measured on nats-server 2.10.29 and 2.15.3). A list cannot hold
     * such a name.
     *
     * @param mixed $liveMetadata The `metadata` entry of the live stream config, as getStream() reports it
     * @return array<mixed>|object|null
     */
    private function resolveUpdatedStreamMetadata(mixed $liveMetadata): array|object|null
    {
        // array_replace() and not array_merge(), which would number names that are decimal integers anew.
        $metadata = array_replace(
            // An empty live map arrives as an object (normalizeStreamConfigurationForUpdate()), which reads as none.
            is_array($liveMetadata) ? $liveMetadata : [],
            $this->configuration->streamMetadata() ?? [],
        );
        foreach ($this->configuration->streamMetadataRemovals() as $name) {
            unset($metadata[$name]);
        }

        if ($metadata === []) {
            return null;
        }

        return array_is_list($metadata) ? (object) $metadata : $metadata;
    }

    /**
     * Resolves the `placement` block a STREAM.UPDATE carries for an existing stream, or null to leave
     * the field out.
     *
     * The live block is the starting point: the server reads a missing field as the Go zero value and
     * clears it, and the two options describe at most two of its fields. Each configured option
     * replaces its own field and nothing else:
     *
     *  - `stream_placement_cluster` replaces `placement.cluster`; the live tags stay.
     *  - `stream_placement_tags` replaces `placement.tags` as a whole list; the live cluster stays.
     *  - an unset option leaves its field as the server reports it. So neither option can clear the
     *    other half of a placement an operator set in NATS; clearing a field is done in NATS directly.
     *
     * nats-server compares the stored block with the new one by structure and treats any difference as
     * a request to move the stream's replicas, a reordered tag list that names the same servers
     * included, and it refuses a move together with a replica change (err_code 10123). So when the
     * configured tags name the same set as the live tags, the live array is kept as the server stores
     * it: same order, same repeated entries, same case. The comparison is case-sensitive on purpose.
     * The server matches tags case-insensitively, but it switches its `unique_tag` check off through a
     * case-sensitive prefix test on the placement tag, so folding case here could silently keep a
     * bypass the operator just removed. A tag that differs only in case is a real change; once the
     * server stores the new spelling, the next setup() sees no difference.
     *
     * The block never gains an empty `tags` list or an empty `cluster`: the accessors return null for
     * those, and Go decodes `"tags": []` as an empty non-nil slice, which the server tells apart from
     * the absent field and reads as a move as well.
     *
     * @param mixed $livePlacement The `placement` entry of the live stream config, as getStream() reports it
     * @return array<string, mixed>|null
     */
    private function resolveUpdatedStreamPlacement(mixed $livePlacement): ?array
    {
        /** @var array<string, mixed> $placement */
        $placement = is_array($livePlacement) ? $livePlacement : [];

        $cluster = $this->configuration->streamPlacementCluster();
        if ($cluster !== null) {
            $placement['cluster'] = $cluster;
        }

        $tags = $this->configuration->streamPlacementTags();
        if ($tags !== null) {
            $liveTags = $placement['tags'] ?? null;
            if (!is_array($liveTags) || !$this->sameTagSet($liveTags, $tags)) {
                $placement['tags'] = $tags;
            }
        }

        return $placement === [] ? null : $placement;
    }

    /**
     * Whether a live tag list and a configured one name the same set of tags: order and repeated
     * entries aside, each tag compared exactly. See {@see resolveUpdatedStreamPlacement()} for why case
     * is not folded. A live list holding anything but strings never matches, so it gets replaced.
     *
     * @param array<mixed> $liveTags
     * @param list<string> $configuredTags
     */
    private function sameTagSet(array $liveTags, array $configuredTags): bool
    {
        $live = [];
        foreach ($liveTags as $tag) {
            if (!is_string($tag)) {
                return false;
            }

            $live[] = $tag;
        }

        // The configured list has no repeats, TypeCoercion::stringListValue() drops them; the live one may
        // carry any. sort() reindexes, so neither side needs array_values().
        $live = array_unique($live);
        sort($live, SORT_STRING);
        sort($configuredTags, SORT_STRING);

        return $live === $configuredTags;
    }

    /**
     * Normalizes stream config fields returned by getStream() before sending them back to updateStream().
     *
     * JetStream returns some map-like fields as empty arrays when unset. Those must be
     * re-encoded as JSON objects on update or the server rejects the payload.
     *
     * @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    private function normalizeStreamConfigurationForUpdate(array $configuration): array
    {
        foreach (['consumer_limits', 'metadata'] as $objectLikeKey) {
            if (array_key_exists($objectLikeKey, $configuration) && $configuration[$objectLikeKey] === []) {
                $configuration[$objectLikeKey] = (object) [];
            }
        }

        return $configuration;
    }

    /**
     * @param mixed $subjects
     * @return list<string>
     */
    private function normalizeSubjects(mixed $subjects): array
    {
        if (!is_array($subjects)) {
            return [];
        }

        return array_values(array_filter($subjects, static fn (mixed $subject): bool => is_string($subject) && $subject !== ''));
    }

    /**
     * Adds to $existingSubjects every $desiredSubjects entry not already covered by one of them.
     *
     * JetStream refuses a stream whose subjects overlap, so a desired subject already covered by an
     * existing one (literally, or by a wildcard such as `orders.>` covering `orders.created`) must not be
     * sent again: the stream already stores it. A desired pattern that covers an existing subject is not
     * the same case ({@see matchedByOneOf()} is not called with the arguments swapped): it is still added
     * and the server still refuses the overlap, which setup() reports as usual.
     *
     * @param list<string> $existingSubjects
     * @param list<string> $desiredSubjects
     * @return list<string>
     */
    private function mergeSubjects(array $existingSubjects, array $desiredSubjects): array
    {
        $mergedSubjects = $existingSubjects;

        foreach ($desiredSubjects as $subject) {
            if (!self::matchedByOneOf($mergedSubjects, $subject)) {
                $mergedSubjects[] = $subject;
            }
        }

        return $mergedSubjects;
    }
}
