<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit;

use Amp\Future;
use IDCT\NATS\Core\NatsHeaders;
use IDCT\NATS\Core\NatsMessage;
use IDCT\NATS\Exception\JetStreamException;
use IDCT\NATS\Exception\PermissionViolationException;
use IDCT\NATS\JetStream\JetStreamContext;
use IDCT\NATS\JetStream\Models\ConsumerInfo;
use IDCT\NATS\JetStream\Models\PubAck;
use IDCT\NATS\JetStream\Models\StoredMessage;
use IDCT\NatsMessenger\NatsTransport;
use IDCT\NatsMessenger\Stamp\CopiedFromStreamStamp;
use IDCT\NatsMessenger\Stamp\DeduplicationIdStamp;
use IDCT\NatsMessenger\Stamp\ListedFromStreamStamp;
use IDCT\NatsMessenger\Stamp\NatsReceivedSubjectStamp;
use IDCT\NatsMessenger\Stamp\ReceivedInNatsModeStamp;
use IDCT\NatsMessenger\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageSkipEvent;
use Symfony\Component\Messenger\EventListener\AddErrorDetailsStampListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\DecodeFailedMessageMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * The transport with the JetStream context the test gives it and no connection of its own, a switch for the Symfony
 * Messenger release it acts as around decoding failures, and setup() recorded instead of run.
 */
final class ListingNatsTransport extends NatsTransport
{
    /** Null: as the installed Symfony Messenger; true or false: as one from 8.1 on, or one before. */
    public ?bool $passesOnDecodeFailures = null;

    public int $setups = 0;

    public function setJetStreamContext(JetStreamContext $jetStream): void
    {
        $this->jetStream = $jetStream;
    }

    public function setup(): void
    {
        ++$this->setups;
    }

    protected function connect(): void
    {
        // Keep unit tests isolated from live NATS.
    }

    protected function messengerPassesOnDecodeFailures(): bool
    {
        return $this->passesOnDecodeFailures ?? parent::messengerPassesOnDecodeFailures();
    }
}

/**
 * Symfony's PhpSerializer, except that it throws a MessageDecodingFailedException for the body
 * {@see UNDECODABLE}, as a serializer of Symfony Messenger before 8.1 does for a body it cannot decode: from 8.1 on
 * PhpSerializer passes the failure on as a message itself, which would not reach the transport's own handling.
 */
final class FailingOnAnUndecodableBodySerializer implements SerializerInterface
{
    public const UNDECODABLE = 'not a serialized envelope';

    private PhpSerializer $serializer;

    public function __construct()
    {
        $this->serializer = new PhpSerializer();
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        if (($encodedEnvelope['body'] ?? null) === self::UNDECODABLE) {
            throw new MessageDecodingFailedException('Could not decode the test message.');
        }

        return $this->serializer->decode($encodedEnvelope);
    }

    public function encode(Envelope $envelope): array
    {
        return $this->serializer->encode($envelope);
    }
}

/**
 * Decorates another serializer, recording every array decode() is given, in order, before forwarding the call to
 * it: the stored-stream double's own serializer ({@see ListableReceiverTest::$serializer}) decodes for real, so
 * the decorator can wrap it without changing a test's decoding behaviour.
 */
final class DecodeRecordingSerializer implements SerializerInterface
{
    /** @var list<array<string, mixed>> */
    public array $decoded = [];

    public function __construct(private readonly SerializerInterface $inner)
    {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $this->decoded[] = $encodedEnvelope;

        return $this->inner->decode($encodedEnvelope);
    }

    public function encode(Envelope $envelope): array
    {
        return $this->inner->encode($envelope);
    }
}

/**
 * all() and find() (ListableReceiverInterface), and what a listed envelope does in ack(), reject() and send(): the
 * commands that list messages (Symfony's `messenger:show`, `messenger:failed:show`, `messenger:failed:remove` and
 * `messenger:failed:retry`) on a NATS transport (#217).
 *
 * The JetStream double serves a stream held in this test ({@see $stored}): the leader's STREAM.MSG.GET by sequence
 * and by subject from a sequence on, a consumer info with {@see $floor} and {@see $filters}, deletes by sequence and
 * publishes, and records every request it answers in {@see $requests}. It answers at most {@see MAX_READS} stream
 * reads, so that a listing that never ends fails the test instead of hanging it.
 */
final class ListableReceiverTest extends TestCase
{
    private const DSN = 'nats://localhost:4222/failed-stream/failed';

    /** The stream of {@see DSN}, the failure transport's. */
    private const STREAM = 'failed-stream';

    /** The transport "orders" of the tests of copies with a deduplication id (#230), on a stream of its own. */
    private const ORDERS_DSN = 'nats://localhost:4222/orders-stream/orders';

    private const ORDERS_STREAM = 'orders-stream';

    private const MAX_READS = 50;

    /**
     * @var array<int, array{subject: string, payload: string, headers?: string}> The stored messages, by stream
     *                                                                            sequence; headers as a wire block.
     */
    private array $stored = [];

    /** @var array<string, array<int, array{subject: string, payload: string}>> The messages published to other streams, by stream and sequence. */
    private array $otherStreams = [];

    /** @var array<string, array<string, int>> The Nats-Msg-Ids each stream stored a message under, with its sequence. */
    private array $messageIds = [];

    /** @var array<string, int> The last sequence each stream gave a publish: JetStream never gives one twice. */
    private array $lastSequences = [];

    /** @var list<string> Each publish answered as a duplicate, as "<stream> <Nats-Msg-Id>". */
    private array $duplicates = [];

    /** The consumer's ack floor: every message at or below it is acknowledged; null: the consumer info has none. */
    private ?int $floor = 0;

    /** @var list<string> The live consumer's filters; none takes the whole stream. */
    private array $filters = ['failed'];

    /** @var list<string> */
    private array $requests = [];

    private int $reads = 0;

    /** @var list<int|null> The setups of the transport {@see transport()} gave last, at each consumer info read. */
    private array $setupsAtInfo = [];

    private ?ListingNatsTransport $current = null;

    private SerializerInterface $serializer;

    protected function setUp(): void
    {
        $this->serializer = new FailingOnAnUndecodableBodySerializer();
    }

    public function testTheTransportIsListable(): void
    {
        self::assertInstanceOf(ListableReceiverInterface::class, $this->transport());
    }

    public function testAllListsTheStoredMessagesInStreamOrderWithTheirSequenceAsTheId(): void
    {
        $this->store(1, 'failed', 'first');
        $this->store(2, 'failed', 'second');

        $envelopes = iterator_to_array($this->transport()->all(), false);

        self::assertSame(['first', 'second'], array_map(self::nameOf(...), $envelopes));
        self::assertSame(['1', '2'], array_map(self::idOf(...), $envelopes));
        self::assertSame(1, $envelopes[0]->last(ListedFromStreamStamp::class)?->sequence);
        self::assertSame(2, $envelopes[1]->last(ListedFromStreamStamp::class)?->sequence);
        self::assertSame(['info', 'next failed 1', 'next failed 2', 'next failed 3'], $this->requests);
    }

    /**
     * A listing adds the stamps get() adds, minus a delivery's: no ReceivedInNatsModeStamp in nats mode, no retry count
     * from a delivery count with retry_via=nak, and no subject stamp without additional_subjects.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('modes')]
    public function testAListedEnvelopeCarriesNoStampOfADelivery(array $options): void
    {
        $this->store(1, 'failed', 'first', [new RedeliveryStamp(2)]);

        $envelope = $this->onlyEnvelope($this->transport($options)->all());

        self::assertNull($envelope->last(ReceivedInNatsModeStamp::class));
        self::assertNull($envelope->last(NatsReceivedSubjectStamp::class));
        self::assertSame(2, RedeliveryStamp::getRetryCountFromEnvelope($envelope));
        self::assertCount(1, $envelope->all(TransportMessageIdStamp::class));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function modes(): iterable
    {
        yield 'symfony mode' => [[]];
        yield 'retry_via=nak' => [['retry_via' => 'nak']];
        yield 'nats mode' => [['retry_handler' => 'nats']];
    }

    public function testAllStopsAtTheLimitWithoutReadingFurther(): void
    {
        $this->store(1, 'failed', 'first');
        $this->store(2, 'failed', 'second');
        $this->store(3, 'failed', 'third');

        $envelopes = iterator_to_array($this->transport()->all(2), false);

        self::assertSame(['first', 'second'], array_map(self::nameOf(...), $envelopes));
        self::assertSame(['info', 'next failed 1', 'next failed 2'], $this->requests);
    }

    #[DataProvider('limitsOfNothing')]
    public function testAllWithALimitBelowOneListsNothingAndReadsNothing(int $limit): void
    {
        $this->store(1, 'failed', 'first');

        self::assertSame([], iterator_to_array($this->transport()->all($limit), false));
        self::assertSame([], $this->requests);
    }

    /** @return iterable<string, array{int}> */
    public static function limitsOfNothing(): iterable
    {
        yield '0' => [0];
        yield '-1' => [-1];
    }

    /**
     * The consumer's filters, the topic and the pattern of additional_subjects, are walked each on their own and merged
     * in stream order; each envelope names the subject it was stored on.
     */
    public function testAllMergesTheWalksOfTwoFiltersInStreamOrder(): void
    {
        $this->filters = ['failed', 'failed.extra.>'];
        $this->store(1, 'failed.extra.a', 'first');
        $this->store(2, 'failed', 'second');
        $this->store(3, 'failed.extra.b', 'third');
        $this->store(4, 'failed.extra.c', 'fourth');
        $this->store(5, 'failed', 'fifth');

        $envelopes = iterator_to_array($this->transport(['additional_subjects' => ['failed.extra.>']])->all(), false);

        self::assertSame(['first', 'second', 'third', 'fourth', 'fifth'], array_map(self::nameOf(...), $envelopes));
        self::assertSame(['1', '2', '3', '4', '5'], array_map(self::idOf(...), $envelopes));
        self::assertSame(
            ['failed.extra.a', 'failed', 'failed.extra.b', 'failed.extra.c', 'failed'],
            array_map(static fn (Envelope $envelope): ?string => $envelope->last(NatsReceivedSubjectStamp::class)?->subject, $envelopes),
        );
    }

    /**
     * The live consumer's filters decide, not the configuration's: a filter another configuration's setup() added is
     * walked as well.
     */
    public function testAllWalksTheFiltersTheLiveConsumerHas(): void
    {
        $this->filters = ['failed', 'failed.other'];
        $this->store(1, 'failed.other', 'first');
        $this->store(2, 'failed', 'second');

        self::assertSame(['first', 'second'], array_map(self::nameOf(...), iterator_to_array($this->transport()->all(), false)));
    }

    public function testAllStartsAboveTheAckFloor(): void
    {
        $this->floor = 2;
        $this->store(1, 'failed', 'handled');
        $this->store(2, 'failed', 'handled too');
        $this->store(3, 'failed', 'pending');
        $this->store(4, 'failed', 'pending too');

        self::assertSame(['pending', 'pending too'], array_map(self::nameOf(...), iterator_to_array($this->transport()->all(), false)));
        self::assertSame('next failed 3', $this->requests[1]);
    }

    /**
     * A consumer info without `ack_floor.stream_seq` is taken as a floor of 0: all() walks from sequence 1, and find()
     * reads the first message.
     */
    public function testAConsumerInfoWithoutAnAckFloorIsTakenAsAFloorOfZero(): void
    {
        $this->floor = null;
        $this->store(1, 'failed', 'first');
        $this->store(2, 'failed', 'second');
        $transport = $this->transport();

        self::assertSame(['first', 'second'], array_map(self::nameOf(...), iterator_to_array($transport->all(), false)));
        self::assertSame(['info', 'next failed 1', 'next failed 2', 'next failed 3'], $this->requests);
        self::assertSame('first', self::nameOf($transport->find('1') ?? self::fail('Not found')));
    }

    /**
     * Another transport's messages on the same stream, and the delayed messages of scheduled_messages, are on subjects
     * the consumer's filters do not take.
     */
    public function testAllSkipsTheSubjectsNoFilterTakes(): void
    {
        $this->store(1, 'other', 'another transport\'s');
        $this->store(2, 'failed', 'pending');
        $this->store(3, 'failed.delayed.0d8a4c1e', 'delayed');

        self::assertSame(['pending'], array_map(self::nameOf(...), iterator_to_array($this->transport()->all(), false)));
    }

    public function testAllOfAnEmptyStreamListsNothing(): void
    {
        self::assertSame([], iterator_to_array($this->transport()->all(), false));
        self::assertSame(['info', 'next failed 1'], $this->requests);
    }

    public function testAllOfAConsumerWithoutFiltersWalksTheWholeStream(): void
    {
        $this->filters = [];
        $this->store(1, 'failed', 'first');
        $this->store(2, 'anything.else', 'second');

        self::assertSame(['first', 'second'], array_map(self::nameOf(...), iterator_to_array($this->transport()->all(), false)));
        self::assertSame('next > 1', $this->requests[1]);
    }

    /**
     * get() TERMs a marker of the server (ADR-43), which is no message of the application; a listing leaves it out, does
     * not decode it, and it does not count towards the limit.
     */
    #[DataProvider('markerReasons')]
    public function testAllLeavesOutAMarkerOfTheServer(string $reason): void
    {
        $decoding = new DecodeRecordingSerializer($this->serializer);
        $this->serializer = $decoding;
        $this->stored[1] = ['subject' => 'failed', 'payload' => '', 'headers' => self::markerHeaders($reason)];
        $this->store(2, 'failed', 'second');

        self::assertSame(['second'], array_map(self::nameOf(...), iterator_to_array($this->transport()->all(1), false)));
        self::assertSame([$this->stored[2]['payload']], array_column($decoding->decoded, 'body'));
    }

    /** @return iterable<string, array{string}> */
    public static function markerReasons(): iterable
    {
        yield 'MaxAge' => ['MaxAge'];
        yield 'Remove' => ['Remove'];
        yield 'Purge' => ['Purge'];
    }

    #[DataProvider('listings')]
    public function testAListingKeepsAMessageWithABodyAndAMarkerHeader(string $listing): void
    {
        $this->store(1, 'failed', 'first');
        $this->stored[1]['headers'] = self::markerHeaders('MaxAge');
        $transport = $this->transport();

        $envelope = $listing === 'all' ? $this->onlyEnvelope($transport->all()) : $transport->find('1') ?? self::fail('Not found');

        self::assertSame('first', self::nameOf($envelope));
    }

    /**
     * A serializer may encode a message to an empty body; a listing gives it to decode() as get() does (#245).
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('listingsOfAnEmptyBody')]
    public function testAllAndFindGiveDecodeAnEmptyBody(string $listing, array $headers): void
    {
        $accepting = $this->createStub(SerializerInterface::class);
        $accepting->method('decode')->willReturn(new Envelope(new \stdClass()));
        $decoding = new DecodeRecordingSerializer($accepting);
        $this->serializer = $decoding;
        $this->stored[1] = ['subject' => 'failed', 'payload' => ''];
        if ($headers !== []) {
            $this->stored[1]['headers'] = NatsHeaders::toWireBlock($headers);
        }
        $transport = $this->transport();

        $envelope = $listing === 'all' ? $this->onlyEnvelope($transport->all()) : $transport->find('1') ?? self::fail('Not found');

        self::assertSame([['body' => '', 'headers' => $headers, 'extra' => ['subject' => 'failed']]], $decoding->decoded);
        self::assertSame('1', self::idOf($envelope));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function listingsOfAnEmptyBody(): iterable
    {
        yield 'all(), a type header' => ['all', ['type' => 'App\\Message\\Ping']];
        yield 'all(), no header at all' => ['all', []];
        yield 'find(), a type header' => ['find', ['type' => 'App\\Message\\Ping']];
        yield 'find(), no header at all' => ['find', []];
    }

    /**
     * Lazy: `messenger:failed:remove --all` deletes each message as it is listed, and the listing reads on past it.
     */
    public function testAllReadsOnPastAMessageTheCallerDeleted(): void
    {
        $this->store(1, 'failed', 'first');
        $this->store(2, 'failed', 'second');
        $this->store(3, 'failed', 'third');
        $transport = $this->transport();

        $removed = [];
        foreach ($transport->all() as $envelope) {
            $transport->reject($envelope);
            $removed[] = self::nameOf($envelope);
        }

        self::assertSame(['first', 'second', 'third'], $removed);
        self::assertSame([], $this->stored);
    }

    /**
     * auto_setup runs before the consumer info is read: on a transport whose consumer does not exist yet, the read
     * would otherwise fail with "run messenger:setup-transports" instead of the setup creating it.
     */
    #[DataProvider('listings')]
    public function testAutoSetupRunsBeforeTheConsumerInfoIsRead(string $listing): void
    {
        $this->store(1, 'failed', 'first');
        $transport = $this->transport(['auto_setup' => true]);

        if ($listing === 'all') {
            iterator_to_array($transport->all(), false);
        } else {
            $transport->find('1');
        }

        self::assertSame([1], $this->setupsAtInfo);
    }

    /** @return iterable<string, array{string}> */
    public static function listings(): iterable
    {
        yield 'all()' => ['all'];
        yield 'find()' => ['find'];
    }

    public function testAllRunsAutoSetupBeforeItReads(): void
    {
        $transport = $this->transport(['auto_setup' => true]);

        iterator_to_array($transport->all(), false);

        self::assertSame(1, $transport->setups);
    }

    /**
     * From Symfony Messenger 8.1 on a message that cannot be decoded is listed as the decoding failure, with the listing's
     * stamps, as get() passes it on; nothing is deleted.
     */
    public function testFromMessenger81AMessageThatCannotBeDecodedIsListedAsTheFailure(): void
    {
        if (!(new \ReflectionClass(MessageDecodingFailedException::class))->hasMethod('wrap')) {
            self::markTestSkipped('The decoding failure as a message needs Symfony Messenger 8.1 or later.');
        }

        $this->stored[1] = ['subject' => 'failed', 'payload' => FailingOnAnUndecodableBodySerializer::UNDECODABLE];
        $this->store(2, 'failed', 'second');
        $transport = $this->transport();
        $transport->passesOnDecodeFailures = true;

        $envelopes = iterator_to_array($transport->all(), false);

        self::assertCount(2, $envelopes);
        self::assertInstanceOf(MessageDecodingFailedException::class, $envelopes[0]->getMessage());
        self::assertSame('1', self::idOf($envelopes[0]));
        self::assertSame(1, $envelopes[0]->last(ListedFromStreamStamp::class)?->sequence);
        self::assertNotContains('delete 1', $this->requests);
    }

    /**
     * Before Symfony Messenger 8.1, as Doctrine's all() on 7.4: the message that cannot be decoded is deleted and the
     * decode error thrown, so the next listing shows the rest.
     */
    public function testBeforeMessenger81AMessageThatCannotBeDecodedIsDeletedAndItsErrorThrown(): void
    {
        $this->stored[1] = ['subject' => 'failed', 'payload' => FailingOnAnUndecodableBodySerializer::UNDECODABLE];
        $this->store(2, 'failed', 'second');
        $transport = $this->transport();
        $transport->passesOnDecodeFailures = false;

        try {
            iterator_to_array($transport->all(), false);
            self::fail('all() should have thrown the decode error');
        } catch (MessageDecodingFailedException) {
        }

        self::assertSame([2], array_keys($this->stored));
        self::assertSame(['second'], array_map(self::nameOf(...), iterator_to_array($transport->all(), false)));
    }

    /**
     * A delete that fails, as on a stream with deny_delete, never replaces the decode error: that is the cause to report.
     */
    public function testBeforeMessenger81ADeleteThatFailsLeavesTheDecodeErrorThrown(): void
    {
        $this->stored[1] = ['subject' => 'failed', 'payload' => FailingOnAnUndecodableBodySerializer::UNDECODABLE];
        $jetStream = $this->storedStream(deleteFails: new JetStreamException('message delete not permitted', 500, null, 10057));
        $transport = $this->transport(jetStream: $jetStream);
        $transport->passesOnDecodeFailures = false;

        $this->expectException(MessageDecodingFailedException::class);

        iterator_to_array($transport->all(), false);
    }

    /**
     * Any other exception of the serializer propagates, and nothing is deleted.
     */
    #[DataProvider('messengerReleasesAroundDecodingFailures')]
    public function testAnErrorOfTheSerializerOtherThanADecodingFailurePropagates(bool $passesOn): void
    {
        $this->store(1, 'failed', 'first');
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('decode')->willThrowException(new \RuntimeException('the schema registry did not answer'));
        $transport = new ListingNatsTransport(self::DSN, [], $serializer);
        $transport->setJetStreamContext($this->storedStream());
        $transport->passesOnDecodeFailures = $passesOn;

        try {
            iterator_to_array($transport->all(), false);
            self::fail('all() should have thrown the serializer\'s error');
        } catch (\RuntimeException $error) {
            self::assertSame('the schema registry did not answer', $error->getMessage());
        }
        self::assertSame([1], array_keys($this->stored));
    }

    /** @return iterable<string, array{bool}> */
    public static function messengerReleasesAroundDecodingFailures(): iterable
    {
        yield 'before Messenger 8.1' => [false];
        yield 'Messenger 8.1 and later' => [true];
    }

    /**
     * A consumer or stream that does not exist is a TransportException that says how to create them, whichever of
     * all() and find() reads.
     */
    #[DataProvider('missingConsumers')]
    public function testAMissingConsumerSaysToSetTheTransportUp(string $missing, int $errCode, string $read): void
    {
        $transport = $this->transport(jetStream: $this->storedStream(consumerInfo: new JetStreamException($missing, 404, null, $errCode)));

        try {
            $read === 'all' ? iterator_to_array($transport->all(), false) : $transport->find('1');
            self::fail('The read should have failed');
        } catch (TransportException $refused) {
            self::assertSame(sprintf('Cannot read the messages of NATS stream "failed-stream", consumer "client": %s. Run messenger:setup-transports to create the stream and its consumer.', $missing), $refused->getMessage());
            self::assertInstanceOf(JetStreamException::class, $refused->getPrevious());
        }
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function missingConsumers(): iterable
    {
        foreach (['all', 'find'] as $read) {
            yield $read . ', no consumer' => ['consumer not found', 10014, $read];
            yield $read . ', no stream' => ['stream not found', 10059, $read];
        }
    }

    public function testAnotherFailureOfTheConsumerInfoPropagates(): void
    {
        $failure = new JetStreamException('JetStream system temporarily unavailable', 503, null, 10008);
        $transport = $this->transport(jetStream: $this->storedStream(consumerInfo: $failure));

        try {
            iterator_to_array($transport->all(), false);
            self::fail('all() should have failed');
        } catch (JetStreamException $thrown) {
            self::assertSame($failure, $thrown);
        }
    }

    /**
     * A user who may not ask for the consumer's info, or read the stream's messages, gets a TransportException that names
     * the subject to grant, as a refused pull does (#130).
     */
    #[DataProvider('refusedReads')]
    public function testARefusedReadNamesTheSubjectToGrant(string $refusedMethod, string $subject, string $read): void
    {
        $this->store(1, 'failed', 'first');
        $refusal = new PermissionViolationException('Permissions Violation', 0, null, $subject);
        $transport = $this->transport(jetStream: $this->storedStream(refused: [$refusedMethod => $refusal]));

        try {
            $read === 'all' ? iterator_to_array($transport->all(), false) : $transport->find('1');
            self::fail('The read should have been refused');
        } catch (TransportException $refused) {
            self::assertSame(sprintf('Cannot read the messages of NATS stream "failed-stream", consumer "client". Grant this user permission to publish to "%s".', $subject), $refused->getMessage());
            self::assertSame($refusal, $refused->getPrevious());
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function refusedReads(): iterable
    {
        yield 'all(), consumer info' => ['getConsumer', '$JS.API.CONSUMER.INFO.failed-stream.client', 'all'];
        yield 'all(), stream read' => ['getNextMessageForSubject', '$JS.API.STREAM.MSG.GET.failed-stream', 'all'];
        yield 'find(), consumer info' => ['getConsumer', '$JS.API.CONSUMER.INFO.failed-stream.client', 'find'];
        yield 'find(), stream read' => ['getStreamMessage', '$JS.API.STREAM.MSG.GET.failed-stream', 'find'];
    }

    /**
     * A 404 that is not "no message found", such as a stream deleted during the listing, propagates.
     */
    #[DataProvider('reads')]
    public function testAReadOfAStreamThatIsGonePropagates(string $read): void
    {
        $this->store(1, 'failed', 'first');
        $gone = new JetStreamException('stream not found', 404, null, 10059);
        $transport = $this->transport(jetStream: $this->storedStream(refused: ['getNextMessageForSubject' => $gone, 'getStreamMessage' => $gone]));

        try {
            $read === 'all' ? iterator_to_array($transport->all(), false) : $transport->find('1');
            self::fail('The read should have failed');
        } catch (JetStreamException $thrown) {
            self::assertSame($gone, $thrown);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reads(): iterable
    {
        yield 'all()' => ['all'];
        yield 'find()' => ['find'];
    }

    #[DataProvider('idsOfAStoredMessage')]
    public function testFindReadsAMessageByItsSequence(int|string $id): void
    {
        $this->store(1, 'failed', 'first');
        $this->store(2, 'failed', 'second');

        $envelope = $this->transport()->find($id);

        self::assertNotNull($envelope);
        self::assertSame('second', self::nameOf($envelope));
        self::assertSame('2', self::idOf($envelope));
        self::assertSame(2, $envelope->last(ListedFromStreamStamp::class)?->sequence);
        self::assertSame(['info', 'get 2'], $this->requests);
    }

    /** @return iterable<string, array{int|string}> */
    public static function idsOfAStoredMessage(): iterable
    {
        yield 'a string' => ['2'];
        yield 'an int' => [2];
    }

    /**
     * Anything but a positive int or a string of digits without a sign, spaces or a leading zero is no id of this
     * transport's: null, without a request. So is a delivery token of get().
     */
    #[DataProvider('foreignIds')]
    public function testFindOfAnIdThatIsNoSequenceIsNull(mixed $id): void
    {
        $this->store(1, 'failed', 'first');
        $this->store(5, 'failed', 'fifth');
        $this->store(7, 'failed', 'seventh');

        self::assertNull($this->transport()->find($id));
        self::assertSame([], $this->requests);
    }

    /** @return iterable<string, array{mixed}> */
    public static function foreignIds(): iterable
    {
        yield 'letters' => ['abc'];
        yield 'zero' => ['0'];
        yield 'a negative number' => ['-1'];
        yield 'a leading zero' => ['007'];
        yield 'an empty string' => [''];
        yield 'a plus sign' => ['+5'];
        yield 'a leading space' => [' 5'];
        yield 'a trailing newline' => ["5\n"];
        yield 'a number beyond an int' => ['99999999999999999999'];
        yield 'an int of zero' => [0];
        yield 'a negative int' => [-1];
        yield 'a float' => [1.0];
        yield 'null' => [null];
        yield 'a delivery token' => ['$JS.ACK.failed-stream.client.1.7.1.0.0'];
    }

    #[DataProvider('handledSequences')]
    public function testFindOfAMessageAtOrBelowTheAckFloorIsNull(string $id): void
    {
        $this->floor = 2;
        $this->store(1, 'failed', 'first');
        $this->store(2, 'failed', 'second');

        self::assertNull($this->transport()->find($id));
        self::assertSame(['info'], $this->requests);
    }

    /** @return iterable<string, array{string}> */
    public static function handledSequences(): iterable
    {
        yield 'below the floor' => ['1'];
        yield 'at the floor' => ['2'];
    }

    public function testFindOfAMessageAboveTheAckFloorReadsIt(): void
    {
        $this->floor = 2;
        $this->store(3, 'failed', 'third');

        self::assertSame('third', self::nameOf($this->transport()->find('3') ?? self::fail('Not found')));
    }

    public function testFindOfAMessageThatIsNoLongerStoredIsNull(): void
    {
        $this->store(1, 'failed', 'first');

        self::assertNull($this->transport()->find('2'));
        self::assertSame(['info', 'get 2'], $this->requests);
    }

    public function testFindOfAMessageOnASubjectNoFilterTakesIsNull(): void
    {
        $this->store(1, 'other', 'another transport\'s');
        $this->store(2, 'failed.delayed.0d8a4c1e', 'delayed');

        $transport = $this->transport();

        self::assertNull($transport->find('1'));
        self::assertNull($transport->find('2'));
    }

    public function testFindOfAConsumerWithoutFiltersTakesEverySubject(): void
    {
        $this->filters = [];
        $this->store(1, 'anything.else', 'first');

        self::assertSame('first', self::nameOf($this->transport()->find('1') ?? self::fail('Not found')));
    }

    #[DataProvider('markerReasons')]
    public function testFindOfAMarkerOfTheServerIsNull(string $reason): void
    {
        $decoding = new DecodeRecordingSerializer($this->serializer);
        $this->serializer = $decoding;
        $this->stored[1] = ['subject' => 'failed', 'payload' => '', 'headers' => self::markerHeaders($reason)];

        self::assertNull($this->transport()->find('1'));
        self::assertSame([], $decoding->decoded);
    }

    public function testFindAddsTheSubjectStampWithAdditionalSubjects(): void
    {
        $this->filters = ['failed', 'failed.extra.>'];
        $this->store(1, 'failed.extra.a', 'first');

        $envelope = $this->transport(['additional_subjects' => ['failed.extra.>']])->find('1');

        self::assertSame('failed.extra.a', $envelope?->last(NatsReceivedSubjectStamp::class)?->subject);
    }

    /**
     * all() and find() give decode() the subject the message was stored under as extra.subject, with or without
     * additional_subjects: without them it is the topic, as every message is stored on it.
     *
     * @param array<string, mixed> $options
     * @param list<string> $filters
     */
    #[DataProvider('listingMethodsAndSubjectsProvider')]
    public function testAllAndFindGiveDecodeTheStoredSubjectAsExtra(string $method, array $options, array $filters, string $subject): void
    {
        $this->filters = $filters;
        $this->store(1, $subject, 'first');
        $decoding = new DecodeRecordingSerializer($this->serializer);
        $this->serializer = $decoding;
        $transport = $this->transport($options);

        if ($method === 'all') {
            iterator_to_array($transport->all(), false);
        } else {
            $transport->find('1');
        }

        self::assertSame([['body' => $this->stored[1]['payload'], 'headers' => [], 'extra' => ['subject' => $subject]]], $decoding->decoded);
    }

    /** @return iterable<string, array{string, array<string, mixed>, list<string>, string}> */
    public static function listingMethodsAndSubjectsProvider(): iterable
    {
        yield 'all(), with additional_subjects' => ['all', ['additional_subjects' => ['failed.extra.>']], ['failed', 'failed.extra.>'], 'failed.extra.a'];
        yield 'all(), the topic alone' => ['all', [], ['failed'], 'failed'];
        yield 'find(), with additional_subjects' => ['find', ['additional_subjects' => ['failed.extra.>']], ['failed', 'failed.extra.>'], 'failed.extra.a'];
        yield 'find(), the topic alone' => ['find', [], ['failed'], 'failed'];
    }

    /**
     * From Symfony Messenger 8.1 on, a listed message's decoding failure carries the subject it was stored under as
     * extra too, as a successful decode of all() or find() does.
     */
    public function testFromMessenger81AllGivesTheDecodingFailureTheStoredSubjectAsExtra(): void
    {
        if (!(new \ReflectionClass(MessageDecodingFailedException::class))->hasMethod('wrap')) {
            self::markTestSkipped('Symfony Messenger before 8.1 has no MessageDecodingFailedException::wrap().');
        }

        $this->filters = ['failed', 'failed.extra.>'];
        $this->stored[1] = ['subject' => 'failed.extra.a', 'payload' => FailingOnAnUndecodableBodySerializer::UNDECODABLE];
        $transport = $this->transport(['additional_subjects' => ['failed.extra.>']]);
        $transport->passesOnDecodeFailures = true;

        $envelope = $this->onlyEnvelope($transport->all());

        $failure = $envelope->getMessage();
        self::assertInstanceOf(MessageDecodingFailedException::class, $failure);
        self::assertSame(
            ['body' => FailingOnAnUndecodableBodySerializer::UNDECODABLE, 'headers' => [], 'extra' => ['subject' => 'failed.extra.a']],
            $failure->encodedEnvelope,
        );
    }

    public function testFindRunsAutoSetupBeforeItReads(): void
    {
        $this->store(1, 'failed', 'first');
        $transport = $this->transport(['auto_setup' => true]);

        $transport->find('1');

        self::assertSame(1, $transport->setups);
    }

    /**
     * Before Symfony Messenger 8.1 find() deletes a message that cannot be decoded and throws, as all() does.
     */
    public function testBeforeMessenger81FindDeletesAMessageThatCannotBeDecoded(): void
    {
        $this->stored[1] = ['subject' => 'failed', 'payload' => FailingOnAnUndecodableBodySerializer::UNDECODABLE];
        $transport = $this->transport();
        $transport->passesOnDecodeFailures = false;

        try {
            $transport->find('1');
            self::fail('find() should have thrown the decode error');
        } catch (MessageDecodingFailedException) {
        }

        self::assertSame([], $this->stored);
    }

    /**
     * The ack() and reject() of a listed envelope delete it by its sequence, in every mode, and send nothing else: no
     * ACK, NAK or TERM of a delivery, and no PING before it, as a delete is a request that waits for its reply.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('modesAndSettlements')]
    public function testSettlingAListedEnvelopeDeletesItBySequenceOnly(array $options, string $settlement): void
    {
        $this->store(1, 'failed', 'first');
        $this->store(2, 'failed', 'second');
        $transport = $this->transport($options);
        $envelope = $transport->find('2') ?? self::fail('Not found');
        $this->requests = [];

        $transport->{$settlement}($envelope->with(new ReceivedStamp('failed')));

        self::assertSame(['delete 2'], $this->requests);
        self::assertSame([1], array_keys($this->stored));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function modesAndSettlements(): iterable
    {
        foreach (self::modes() as $mode => [$options]) {
            foreach (['ack', 'reject'] as $settlement) {
                yield $mode . ', ' . $settlement . '()' => [$options, $settlement];
            }
        }
    }

    /**
     * An envelope whose last TransportMessageIdStamp is not the listed sequence, such as the copy send() published of a
     * listed one, which got an id of its own, is settled as a delivery by that id.
     */
    public function testAnEnvelopeWhoseIdIsNotItsListedSequenceIsSettledAsADelivery(): void
    {
        $transport = $this->transport();
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp('2'),
            new ListedFromStreamStamp(2),
            new TransportMessageIdStamp('$JS.ACK.failed-stream.client.1.9.1.0.0'),
        ]);

        $transport->ack($envelope);

        self::assertSame(['ack $JS.ACK.failed-stream.client.1.9.1.0.0'], $this->requests);
    }

    /**
     * A listed envelope's id is its stream sequence, not a delivery's reply subject, so keepalive() has nobody to tell
     * that the message is still being processed.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('modesAndListings')]
    public function testKeepaliveOfAListedEnvelopeSendsNothing(array $options, string $listing): void
    {
        $this->store(1, 'failed', 'first');
        $transport = $this->transport($options);
        $envelope = $listing === 'all' ? $this->onlyEnvelope($transport->all()) : $transport->find('1') ?? self::fail('Not found');
        $this->requests = [];

        $transport->keepalive($envelope);

        self::assertSame([], $this->requests);
        self::assertSame([1], array_keys($this->stored));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function modesAndListings(): iterable
    {
        foreach (self::modes() as $mode => [$options]) {
            foreach (self::listings() as $name => [$listing]) {
                yield $mode . ', ' . $name => [$options, $listing];
            }
        }
    }

    public function testKeepaliveOfAnEnvelopeWhoseIdIsNotItsListedSequenceKeepsTheDeliveryAlive(): void
    {
        $transport = $this->transport();
        $envelope = new Envelope(new \stdClass(), [
            new TransportMessageIdStamp('2'),
            new ListedFromStreamStamp(2),
            new TransportMessageIdStamp('$JS.ACK.failed-stream.client.1.9.1.0.0'),
        ]);

        $transport->keepalive($envelope);

        self::assertSame(['inProgress $JS.ACK.failed-stream.client.1.9.1.0.0'], $this->requests);
    }

    /**
     * A message that is no longer stored (err_code 10043), deleted by another process meanwhile, counts as deleted, as
     * Doctrine's delete of a row that is gone.
     */
    #[DataProvider('settlements')]
    public function testSettlingAListedEnvelopeOfAMessageThatIsGoneSucceeds(string $settlement): void
    {
        $this->store(1, 'failed', 'first');
        $transport = $this->transport();
        $envelope = $transport->find('1') ?? self::fail('Not found');
        unset($this->stored[1]);

        $transport->{$settlement}($envelope);

        self::assertSame(['info', 'get 1', 'delete 1'], $this->requests);
    }

    /** @return iterable<string, array{string}> */
    public static function settlements(): iterable
    {
        yield 'ack()' => ['ack'];
        yield 'reject()' => ['reject'];
    }

    /**
     * A stream with deny_delete refuses the delete (err_code 10057, "message delete not permitted", measured on
     * nats-server 2.10.29 and 2.15.3): a TransportException that names the option, and the message stays.
     */
    #[DataProvider('settlements')]
    public function testADeleteTheStreamDeniesNamesTheOption(string $settlement): void
    {
        $denied = new JetStreamException('message delete not permitted', 500, null, 10057);
        $transport = $this->transport(jetStream: $this->storedStream(deleteFails: $denied));

        try {
            $transport->{$settlement}(self::listed(4));
            self::fail('The delete should have been refused');
        } catch (TransportException $refused) {
            self::assertSame('Cannot delete message 4 from NATS stream "failed-stream": the stream refuses message deletes (stream_deny_delete, which NATS cannot turn off on an existing stream). The message stays in the stream; a failure transport whose messages are removed or retried by id needs a stream without it.', $refused->getMessage());
            self::assertSame($denied, $refused->getPrevious());
        }
    }

    /**
     * Another failure of the delete propagates as it is: the same err_code with the store's error, or another one.
     */
    #[DataProvider('failedDeletes')]
    public function testAnotherFailureOfTheDeletePropagates(JetStreamException $failure): void
    {
        $transport = $this->transport(jetStream: $this->storedStream(deleteFails: $failure));

        try {
            $transport->ack(self::listed(4));
            self::fail('The delete should have failed');
        } catch (JetStreamException $thrown) {
            self::assertSame($failure, $thrown);
        }
    }

    /** @return iterable<string, array{JetStreamException}> */
    public static function failedDeletes(): iterable
    {
        yield 'the store\'s error' => [new JetStreamException('stream store EOF', 500, null, 10057)];
        yield 'a stream that is gone' => [new JetStreamException('stream not found', 404, null, 10059)];
    }

    public function testARefusedDeleteNamesTheSubjectToGrant(): void
    {
        $refusal = new PermissionViolationException('Permissions Violation', 0, null, '$JS.API.STREAM.MSG.DELETE.failed-stream');
        $transport = $this->transport(jetStream: $this->storedStream(refused: ['deleteMessage' => $refusal]));

        try {
            $transport->reject(self::listed(4));
            self::fail('The delete should have been refused');
        } catch (TransportException $refused) {
            self::assertSame('Cannot delete message 4 from NATS stream "failed-stream". Grant this user permission to publish to "$JS.API.STREAM.MSG.DELETE.failed-stream".', $refused->getMessage());
            self::assertSame($refusal, $refused->getPrevious());
        }
    }

    /**
     * A delete the server did not confirm leaves the message stored: retrying every failed message would list it again
     * and again, so it is an error.
     */
    public function testADeleteTheServerDidNotConfirmIsAnError(): void
    {
        $this->store(4, 'failed', 'fourth');
        $transport = $this->transport(jetStream: $this->storedStream(deleteConfirmed: false));

        try {
            $transport->ack(self::listed(4));
            self::fail('The delete should have failed');
        } catch (TransportException $failed) {
            self::assertSame('NATS did not confirm the delete of message 4 from stream "failed-stream".', $failed->getMessage());
        }
        self::assertSame([4], array_keys($this->stored));
    }

    /**
     * The retry Symfony sends of a listed envelope is published in every mode, to the subject it was stored on, and its
     * settling deletes the original: nothing is remembered for a NAK. With retry_via=nak or in nats mode, main left the
     * copy out and the delete lost the message (#217).
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('modesAndSettlements')]
    public function testTheRetryOfAListedEnvelopeIsPublishedAndTheOriginalDeleted(array $options, string $settlement): void
    {
        $this->filters = ['failed', 'failed.extra.>'];
        $this->store(1, 'failed.extra.a', 'first', [new SentToFailureTransportStamp('async')]);
        $transport = $this->transport(['additional_subjects' => ['failed.extra.>'], ...$options]);
        $handled = ($transport->find('1') ?? self::fail('Not found'))->with(new ReceivedStamp('failed'));
        $this->requests = [];

        $transport->send($handled->with(new DelayStamp(1000), new RedeliveryStamp(1)));
        $transport->{$settlement}($handled);

        self::assertSame(['publish failed.extra.a', 'delete 1'], $this->requests);
        self::assertSame([2], array_keys($this->stored));
        $copy = $this->serializer->decode(['body' => $this->stored[2]['payload']]);
        self::assertSame('first', self::nameOf($copy));
        self::assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($copy));
        self::assertNull($copy->last(ListedFromStreamStamp::class));
    }

    /**
     * The warning that a retry is published without its delay has a wording of its own for a listed envelope, which
     * blames neither max_deliver nor a lost TransportMessageIdStamp, and gives no advice of retry_via; logged once.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('modes')]
    public function testTheRetryOfAListedEnvelopeWarnsThatItLosesItsDelay(array $options): void
    {
        $this->store(1, 'failed', 'first');
        $logger = new RecordingLogger();
        $transport = $this->transport($options, logger: $logger);
        $handled = ($transport->find('1') ?? self::fail('Not found'))->with(new ReceivedStamp('failed'));

        $transport->send($handled->with(new DelayStamp(1000), new RedeliveryStamp(1)));
        $transport->send($handled->with(new DelayStamp(2000), new RedeliveryStamp(2)));

        self::assertSame([
            'Stream "failed-stream", subject "failed": the retry of a message read from the stream by its sequence'
            . ' (messenger:failed:retry) was published as a copy at once, without its delay of 1000 ms. The consumer'
            . ' did not deliver that message, so no NAK can carry its retry, whatever retry_via says.'
            . ' scheduled_messages: true (NATS 2.12+, not on an interest stream) makes the copy wait.',
        ], $logger->messagesAt('warning'));
    }

    /**
     * The listed wording takes nothing from the warnings of deliveries: a delivery's copy that loses its delay later in
     * the same process is still reported with its own wording.
     */
    public function testTheListedWarningLeavesTheDeliveryWarningToADelivery(): void
    {
        $this->store(1, 'failed', 'first');
        $logger = new RecordingLogger();
        $transport = $this->transport([], logger: $logger);
        $listed = ($transport->find('1') ?? self::fail('Not found'))->with(new ReceivedStamp('failed'));
        $delivered = new Envelope(new \stdClass(), [new ReceivedStamp('failed'), new TransportMessageIdStamp('$JS.ACK.failed-stream.client.1.9.1.0.0')]);

        $transport->send($listed->with(new DelayStamp(1000), new RedeliveryStamp(1)));
        $transport->send($delivered->with(new DelayStamp(1000), new RedeliveryStamp(1)));

        $warnings = $logger->messagesAt('warning');
        self::assertCount(2, $warnings);
        self::assertStringStartsWith('retry_via=copy on stream "failed-stream"', $warnings[1]);
    }

    /**
     * An envelope with a ListedFromStreamStamp but without any TransportMessageIdStamp is no listed envelope: its retry
     * is published and warned of as a delivery's, without the listed wording.
     */
    public function testAnEnvelopeWithTheListedStampButNoIdIsNoListedOne(): void
    {
        $logger = new RecordingLogger();
        $transport = $this->transport([], logger: $logger);

        $transport->send(new Envelope(new \stdClass(), [new ReceivedStamp('failed'), new ListedFromStreamStamp(1), new DelayStamp(1000), new RedeliveryStamp(1)]));

        self::assertSame(['publish failed'], $this->requests);
        $warnings = $logger->messagesAt('warning');
        self::assertCount(1, $warnings);
        self::assertStringStartsWith('retry_via=copy on stream "failed-stream"', $warnings[0]);
    }

    /**
     * Symfony's `messenger:failed:retry --force` without ids, as it runs for a listable receiver: it lists one message,
     * handles it, and lists again until nothing is left. It ends, and each handler runs once. With ack() and reject() of
     * a listed envelope settling a delivery, it never ended (7409 to 9561 handler runs in 8 s, #217): the read cap of
     * the double ends such a run.
     */
    public function testRetryingEveryFailedMessageHandlesEachOnceAndEnds(): void
    {
        $this->store(1, 'failed', 'first', [new SentToFailureTransportStamp('async')]);
        $this->store(2, 'failed', 'second', [new SentToFailureTransportStamp('async')]);
        $transport = $this->transport();

        $handled = [];
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            \stdClass::class => [static function (\stdClass $message) use (&$handled): void {
                $handled[] = $message->name;
            }],
        ]))]);

        $tester = new CommandTester(new FailedMessagesRetryCommand('failed', new ServiceLocator(['failed' => static fn (): NatsTransport => $transport]), $bus, new EventDispatcher()));
        $tester->execute(['--force' => true], ['interactive' => true]);

        self::assertSame(['first', 'second'], $handled);
        self::assertSame([], $this->stored);
        $tester->assertCommandIsSuccessful();
    }

    /**
     * `messenger:failed:retry <id> --force` with a handler that fails again, on a failure transport that retries with
     * retry_via=nak: the copy is stored and the original is gone (row 3 of #217's measurements).
     */
    public function testRetryingAFailedMessageByIdThatFailsAgainKeepsItsCopy(): void
    {
        $this->store(1, 'failed', 'first', [new SentToFailureTransportStamp('async')]);
        $transport = $this->transport(['retry_via' => 'nak']);

        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            \stdClass::class => [static function (): void {
                throw new \RuntimeException('fails again');
            }],
        ]))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new AddErrorDetailsStampListener());
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(
            self::locatorOf($transport),
            self::locatorOf(new MultiplierRetryStrategy(3, 1000, 2)),
        ));

        $tester = new CommandTester(new FailedMessagesRetryCommand('failed', new ServiceLocator(['failed' => static fn (): NatsTransport => $transport]), $bus, $dispatcher));
        $tester->execute(['id' => ['1'], '--force' => true], ['interactive' => false]);

        self::assertSame([2], array_keys($this->stored));
        $copy = $this->serializer->decode(['body' => $this->stored[2]['payload']]);
        self::assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($copy));
        self::assertSame('fails again', $copy->last(ErrorDetailsStamp::class)?->getExceptionMessage());
    }

    /**
     * A listed envelope that carries a DeduplicationIdStamp also names the stream message it was read from, in one
     * CopiedFromStreamStamp, for the Nats-Msg-Id of the copy Symfony sends of it (#230). One without carries none: an
     * envelope without a DeduplicationIdStamp never gets an id built from its stamps, so the stamp would only keep a
     * worker of an earlier release from decoding it. A message stored with the stamp of an earlier listing, such as the
     * copy of a skipped message, carries only the new one.
     */
    #[DataProvider('listings')]
    public function testAListedEnvelopeNamesTheMessageItWasReadFromOnlyWhenItCarriesADeduplicationId(string $listing): void
    {
        $this->store(1, 'failed', 'first');
        $this->store(2, 'failed', 'second', [new DeduplicationIdStamp('order-42')]);
        $this->store(3, 'failed', 'third', [new DeduplicationIdStamp('order-43'), new CopiedFromStreamStamp(self::STREAM, 1)]);
        $transport = $this->transport();

        $envelopes = $listing === 'all'
            ? iterator_to_array($transport->all(), false)
            : [$transport->find('1'), $transport->find('2'), $transport->find('3')];

        self::assertSame([[], [[self::STREAM, 2]], [[self::STREAM, 3]]], array_map(
            static fn (?Envelope $envelope): array => array_map(
                static fn (CopiedFromStreamStamp $stamp): array => [$stamp->stream, $stamp->sequence],
                $envelope?->all(CopiedFromStreamStamp::class) ?? [],
            ),
            $envelopes,
        ));
    }

    /**
     * A listed decoding failure (Symfony Messenger 8.1 and later) names the stream message it was read from in one
     * CopiedFromStreamStamp, whatever it carries: the deduplication id of the message it failed to decode may be inside
     * its encoded payload, where the transport cannot read it (#232). This one's encoded envelope has no headers, so
     * nothing outside the payload tells it has one, and it carries the stamp of an earlier listing, which the new one
     * replaces.
     */
    public function testAListedDecodingFailureNamesTheMessageItWasReadFromWhateverItCarries(): void
    {
        if (!(new \ReflectionClass(MessageDecodingFailedException::class))->hasMethod('wrap')) {
            self::markTestSkipped('The decoding failure as a message needs Symfony Messenger 8.1 or later.');
        }

        $this->store(1, 'failed', 'first');
        $failure = MessageDecodingFailedException::wrap(['body' => 'the payload a worker could not decode'], 'Message class "Order" not found during decoding.')
            ->with(new SentToFailureTransportStamp('orders'), new CopiedFromStreamStamp('older-stream', 9));
        $this->stored[2] = ['subject' => 'failed', 'payload' => (string) $this->serializer->encode($failure)['body']];
        $transport = $this->transport();

        foreach (['all' => iterator_to_array($transport->all(), false)[1] ?? null, 'find' => $transport->find('2')] as $listing => $listed) {
            self::assertInstanceOf(MessageDecodingFailedException::class, $listed?->getMessage(), $listing);
            self::assertSame([[self::STREAM, 2]], array_map(
                static fn (CopiedFromStreamStamp $stamp): array => [$stamp->stream, $stamp->sequence],
                $listed?->all(CopiedFromStreamStamp::class) ?? [],
            ), $listing);
        }
    }

    /**
     * The skip of `messenger:failed:retry`, with Symfony's own command and failure listener, on a failure copy that
     * carries a deduplication id: the listener sends the listed envelope back to the failure transport, and the command
     * then deletes the original. The copy kept the original's Nats-Msg-Id, JetStream dropped it as a duplicate, and the
     * delete lost the message (#230). Now the copy is stored under an id of its own, with the original's message and
     * stamps. The id comes from the transport the message failed on (deduplicate: true there) or from the failure
     * transport, which gives the failure copy one on its first send.
     */
    #[DataProvider('deduplicatingTransports')]
    public function testASkippedMessageWithADeduplicationIdStaysInTheFailureTransport(bool $ordersDeduplicate, bool $failedDeduplicates): void
    {
        $failed = $this->transport(['deduplicate' => $failedDeduplicates]);
        $this->sendAndFailOnOrders($this->ordersTransport(['deduplicate' => $ordersDeduplicate]), $failed, 'order 1');
        self::assertSame([1], array_keys($this->stored));
        $original = $this->decodedAt(self::STREAM, 1);

        $tester = new CommandTester($this->retryCommand($failed));
        $tester->setInputs(['skip']);
        $tester->execute(['id' => ['1']], ['interactive' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertSame([2], array_keys($this->stored), 'The copy is stored and the original deleted.');
        self::assertSame([], $this->duplicates);
        self::assertNotSame($this->messageIdAt(self::STREAM, 1), $this->messageIdAt(self::STREAM, 2));
        $copy = $this->decodedAt(self::STREAM, 2);
        self::assertSame('order 1', self::nameOf($copy));
        self::assertNotNull($original->last(DeduplicationIdStamp::class));
        self::assertSame($original->last(DeduplicationIdStamp::class)?->id, $copy->last(DeduplicationIdStamp::class)?->id);
        self::assertSame('orders', $copy->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
        self::assertSame('the payment provider did not answer', $copy->last(ErrorDetailsStamp::class)?->getExceptionMessage());
        self::assertSame(0, RedeliveryStamp::getRetryCountFromEnvelope($copy));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function deduplicatingTransports(): iterable
    {
        yield 'deduplicate on the transport the message failed on' => [true, false];
        yield 'deduplicate on the failure transport only' => [false, true];
    }

    /**
     * A redispatch through Symfony Messenger 8.2's FailedMessageRepository of a failure copy that carries a deduplication
     * id, to a transport with deduplicate: true. The copy kept the id of the message's first send there, JetStream
     * dropped it as a duplicate, and the ack() deleted the original (#230). Now the copy is stored next to the first
     * send and its retry. The redispatch drops every non-sendable stamp, ListedFromStreamStamp included, so the part of
     * the id that tells the copy apart has to travel with the message.
     */
    #[RequiresMethod(FailedMessageRepository::class, 'redispatch')]
    public function testARedispatchedMessageWithADeduplicationIdIsStoredOnItsTransport(): void
    {
        $orders = $this->ordersTransport(['deduplicate' => true]);
        $failed = $this->transport();
        $this->sendAndFailOnOrders($orders, $failed, 'order 1');
        $repository = $this->failedMessageRepository($failed, $orders);

        $repository->redispatch($repository->find('1', 'failed') ?? self::fail('Not found'), 'failed');

        self::assertSame([], $this->stored, 'The original is deleted.');
        self::assertSame([1, 2, 3], array_keys($this->otherStreams[self::ORDERS_STREAM]), 'The copy is stored next to the first send and its retry.');
        self::assertSame([], $this->duplicates);
        $copy = $this->decodedAt(self::ORDERS_STREAM, 3);
        self::assertSame('order 1', self::nameOf($copy));
        self::assertNull($copy->last(SentToFailureTransportStamp::class));
    }

    /**
     * A message a worker of "orders" (deduplicate: true) could not decode, its class not deployed there yet: from
     * Symfony Messenger 8.1 on the delivery is the decoding failure, and Symfony's failure listener stores it in the
     * failure transport, whose listing does not see the deduplication id inside its payload. The redispatch (8.2)
     * decodes the payload through Symfony's DecodeFailedMessageMiddleware, whose message then carried the id of its
     * first send, retry count 0 included: JetStream dropped it as a duplicate, and the ack() deleted the original
     * (#232). Now the copy is stored next to the first send, under an id of its own.
     */
    #[RequiresMethod(FailedMessageRepository::class, 'redispatch')]
    public function testARedispatchedMessageThatAWorkerCouldNotDecodeIsStoredOnItsTransport(): void
    {
        $orders = $this->ordersTransport(['deduplicate' => true]);
        $failed = $this->transport();
        $message = new \stdClass();
        $message->name = 'order 1';
        $orders->send(new Envelope($message));
        $this->failTheUndecodableDeliveryOf(1, $orders, $failed);
        self::assertSame([1], array_keys($this->stored), 'The failure copy is stored.');

        $serializers = new ServiceLocator(['orders' => fn (): SerializerInterface => $this->serializer, 'failed' => fn (): SerializerInterface => $this->serializer]);
        $bus = new MessageBus([
            new DecodeFailedMessageMiddleware($serializers, ['failed']),
            new SendMessageMiddleware(new SendersLocator([\stdClass::class => ['orders']], self::locatorOf($orders))),
        ]);
        $repository = new FailedMessageRepository(new ServiceLocator(['failed' => static fn (): NatsTransport => $failed]), 'failed', null, $bus);
        $listed = $repository->find('1', 'failed') ?? self::fail('Not found');
        self::assertInstanceOf(MessageDecodingFailedException::class, $listed->getMessage());

        $repository->redispatch($listed, 'failed');

        self::assertSame([], $this->stored, 'The original is deleted.');
        self::assertSame([], $this->duplicates);
        self::assertSame([1, 2], array_keys($this->otherStreams[self::ORDERS_STREAM]), 'The copy is stored next to the first send.');
        self::assertSame($this->messageIdAt(self::ORDERS_STREAM, 1) . ':copy-of:' . self::STREAM . ':1', $this->messageIdAt(self::ORDERS_STREAM, 2));
        self::assertSame('order 1', self::nameOf($this->decodedAt(self::ORDERS_STREAM, 2)));
    }

    /**
     * A redispatched message that fails again: its retry and its failure copy are messages of their own, not the
     * first round's retry and failure copy, which JetStream would drop within the duplicate window, the delete of the
     * first failure copy notwithstanding.
     */
    #[RequiresMethod(FailedMessageRepository::class, 'redispatch')]
    public function testARedispatchedMessageThatFailsAgainGetsARetryAndAFailureCopyOfItsOwn(): void
    {
        $orders = $this->ordersTransport(['deduplicate' => true]);
        $failed = $this->transport();
        $this->sendAndFailOnOrders($orders, $failed, 'order 1');
        $repository = $this->failedMessageRepository($failed, $orders);
        $repository->redispatch($repository->find('1', 'failed') ?? self::fail('Not found'), 'failed');

        $this->failTheDeliveryOf(3, $orders, $failed);
        $this->failTheDeliveryOf(4, $orders, $failed);

        self::assertSame([], $this->duplicates);
        self::assertSame([1, 2, 3, 4], array_keys($this->otherStreams[self::ORDERS_STREAM]));
        self::assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($this->decodedAt(self::ORDERS_STREAM, 4)));
        self::assertSame([2], array_keys($this->stored), 'The second failure copy is stored.');
        self::assertSame('orders', $this->decodedAt(self::STREAM, 2)->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
    }

    /**
     * A skip whose copy the stream holds already, as after a first skip whose delete never ran (the process stopped
     * between the two): Symfony's listener sends the same copy again, JetStream answers it as a duplicate, and send()
     * returns as it does for any copy sent again, so the command deletes the original. One copy stays.
     */
    public function testASkipWhoseCopyIsStoredAlreadyDeletesTheOriginalAndKeepsOneCopy(): void
    {
        $failed = $this->transport();
        $this->sendAndFailOnOrders($this->ordersTransport(['deduplicate' => true]), $failed, 'order 1');
        $listener = new SendFailedMessageToFailureTransportListener(self::locatorOf($failed));
        $listener->onMessageSkip(new WorkerMessageSkipEvent($failed->find('1') ?? self::fail('Not found'), 'orders'));
        self::assertSame([1, 2], array_keys($this->stored));

        $tester = new CommandTester($this->retryCommand($failed));
        $tester->setInputs(['skip']);
        $tester->execute(['id' => ['1']], ['interactive' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertSame([2], array_keys($this->stored));
        self::assertCount(1, $this->duplicates);
    }

    /**
     * A redispatch done again after a first one whose copy was stored and whose ack() never ran: the copy is sent
     * again, JetStream answers it as a duplicate, send() returns, and the original is deleted. One copy stays.
     */
    #[RequiresMethod(FailedMessageRepository::class, 'redispatch')]
    public function testARedispatchWhoseCopyIsStoredAlreadyDeletesTheOriginalAndKeepsOneCopy(): void
    {
        $orders = $this->ordersTransport(['deduplicate' => true]);
        $failed = $this->transport();
        $this->sendAndFailOnOrders($orders, $failed, 'order 1');
        $repository = $this->failedMessageRepository($failed, $orders);
        $this->busTo($orders)->dispatch(FailedMessageRepository::prepareForRedispatch($repository->find('1', 'failed') ?? self::fail('Not found')));
        self::assertSame([1, 2, 3], array_keys($this->otherStreams[self::ORDERS_STREAM]));

        $repository->redispatch($repository->find('1', 'failed') ?? self::fail('Not found'), 'failed');

        self::assertSame([], $this->stored);
        self::assertSame([1, 2, 3], array_keys($this->otherStreams[self::ORDERS_STREAM]));
        self::assertCount(1, $this->duplicates);
    }

    /**
     * What #53 and #95 are for, which passes without #230 too: a retry or a failure copy sent again, as when NATS
     * redelivers a delivery whose worker stopped after it sent the copy and before it settled the delivery, is
     * answered as a duplicate, and send() returns normally. Throwing there would fail a delivery whose copy is stored.
     */
    public function testARetryOrAFailureCopySentAgainIsDroppedAndTheSendReturns(): void
    {
        $orders = $this->ordersTransport(['deduplicate' => true]);
        $failed = $this->transport();
        $message = new \stdClass();
        $message->name = 'order 1';
        $orders->send(new Envelope($message));

        $this->failTheDeliveryOf(1, $orders, $failed);
        $this->failTheDeliveryOf(1, $orders, $failed);
        $this->failTheDeliveryOf(2, $orders, $failed);
        $this->failTheDeliveryOf(2, $orders, $failed);

        self::assertSame([1, 2], array_keys($this->otherStreams[self::ORDERS_STREAM]), 'One retry is stored.');
        self::assertSame([1], array_keys($this->stored), 'One failure copy is stored.');
        self::assertCount(2, $this->duplicates);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function transport(array $options = [], ?JetStreamContext $jetStream = null, ?RecordingLogger $logger = null): ListingNatsTransport
    {
        $transport = new ListingNatsTransport(self::DSN, $options, $this->serializer, $logger);
        $transport->setJetStreamContext($jetStream ?? $this->storedStream());
        $this->current = $transport;

        return $transport;
    }

    /**
     * The transport "orders" on the stream "orders-stream", whose publishes the double keeps in {@see $otherStreams}.
     *
     * @param array<string, mixed> $options
     */
    private function ordersTransport(array $options): ListingNatsTransport
    {
        $orders = new ListingNatsTransport(self::ORDERS_DSN, $options, $this->serializer);
        $orders->setJetStreamContext($this->storedStream(stream: self::ORDERS_STREAM));

        return $orders;
    }

    /**
     * The first round of a message named $name on the transport "orders": its first send, a delivery that fails and is
     * retried, and the delivery of the retry, which fails too, so that Symfony's failure listener sends $failed its copy.
     */
    private function sendAndFailOnOrders(NatsTransport $orders, NatsTransport $failed, string $name): void
    {
        $message = new \stdClass();
        $message->name = $name;
        $orders->send(new Envelope($message));

        $this->failTheDeliveryOf(1, $orders, $failed);
        $this->failTheDeliveryOf(2, $orders, $failed);
    }

    /**
     * A worker's delivery of the message stored at $sequence on "orders-stream", whose handler fails, with Symfony's
     * listeners of a failed message as `messenger:consume` wires them: one retry for "orders", and $failed as its
     * failure transport. They send the retry, or once it is used up the failure copy, through the transports' send().
     */
    private function failTheDeliveryOf(int $sequence, NatsTransport $orders, NatsTransport $failed): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new AddErrorDetailsStampListener());
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(self::locatorOf($orders), self::locatorOf(new MultiplierRetryStrategy(1, 1000, 2))));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(self::locatorOf($failed)));

        $delivery = $this->decodedAt(self::ORDERS_STREAM, $sequence)->with(
            new ReceivedStamp('orders'),
            new TransportMessageIdStamp(sprintf('$JS.ACK.%s.worker.1.%d.%d.0.0', self::ORDERS_STREAM, $sequence, $sequence)),
        );
        $dispatcher->dispatch(new WorkerMessageFailedEvent($delivery, 'orders', new \RuntimeException('the payment provider did not answer')));
    }

    /**
     * A worker's delivery of the message stored at $sequence on "orders-stream" that the worker could not decode, its
     * class not deployed there: the decoding failure that MessageDecodingFailedException::wrap() makes of the stored
     * payload, as the transport's get() delivers it from Symfony Messenger 8.1 on (without the wire headers, which a
     * signing serializer does not pass on either). Symfony's DecodeFailedMessageMiddleware fails it as unrecoverable,
     * so the listeners of {@see failTheDeliveryOf()} send the failure copy at once.
     */
    private function failTheUndecodableDeliveryOf(int $sequence, NatsTransport $orders, NatsTransport $failed): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new AddErrorDetailsStampListener());
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(self::locatorOf($orders), self::locatorOf(new MultiplierRetryStrategy(1, 1000, 2))));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(self::locatorOf($failed)));

        $error = 'Message class "Order" not found during decoding.';
        self::assertArrayHasKey($sequence, $this->otherStreams[self::ORDERS_STREAM] ?? [], sprintf('Nothing is stored at %d on %s.', $sequence, self::ORDERS_STREAM));
        $delivery = MessageDecodingFailedException::wrap(['body' => $this->otherStreams[self::ORDERS_STREAM][$sequence]['payload']], $error)->with(
            new ReceivedStamp('orders'),
            new TransportMessageIdStamp(sprintf('$JS.ACK.%s.worker.1.%d.%d.0.0', self::ORDERS_STREAM, $sequence, $sequence)),
        );
        $dispatcher->dispatch(new WorkerMessageFailedEvent($delivery, 'orders', new UnrecoverableMessageHandlingException($error)));
    }

    /**
     * Symfony's `messenger:failed:retry` over $failed, the failure transport of "orders", with the failure listener a
     * skip goes through.
     */
    private function retryCommand(NatsTransport $failed): FailedMessagesRetryCommand
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(self::locatorOf($failed)));

        return new FailedMessagesRetryCommand('failed', new ServiceLocator(['failed' => static fn (): NatsTransport => $failed]), new MessageBus(), $dispatcher);
    }

    /**
     * Symfony Messenger 8.2's repository of the failure transport $failed, with a bus that sends a redispatched message
     * to $orders.
     */
    private function failedMessageRepository(NatsTransport $failed, NatsTransport $orders): FailedMessageRepository
    {
        return new FailedMessageRepository(new ServiceLocator(['failed' => static fn (): NatsTransport => $failed]), 'failed', null, $this->busTo($orders));
    }

    /**
     * A bus that sends every message to $orders, as one routed there.
     */
    private function busTo(NatsTransport $orders): MessageBus
    {
        return new MessageBus([new SendMessageMiddleware(new SendersLocator([\stdClass::class => ['orders']], self::locatorOf($orders)))]);
    }

    /**
     * The sequence a publish to $stream is stored at: past every message stored there and every sequence given before,
     * as JetStream gives none twice.
     */
    private function nextSequence(string $stream): int
    {
        $stored = $stream === self::STREAM ? $this->stored : $this->otherStreams[$stream] ?? [];
        $last = max($this->lastSequences[$stream] ?? 0, $stored === [] ? 0 : max(array_keys($stored)));

        return $this->lastSequences[$stream] = $last + 1;
    }

    /**
     * The envelope stored at $sequence on $stream, decoded with the test's serializer.
     */
    private function decodedAt(string $stream, int $sequence): Envelope
    {
        $stored = $stream === self::STREAM ? $this->stored : $this->otherStreams[$stream] ?? [];
        self::assertArrayHasKey($sequence, $stored, sprintf('Nothing is stored at %d on %s.', $sequence, $stream));

        return $this->serializer->decode(['body' => $stored[$sequence]['payload']]);
    }

    /**
     * The Nats-Msg-Id the message at $sequence on $stream was stored under.
     */
    private function messageIdAt(string $stream, int $sequence): string
    {
        $id = array_search($sequence, $this->messageIds[$stream] ?? [], true);
        self::assertIsString($id, sprintf('No Nats-Msg-Id was stored at %d on %s.', $sequence, $stream));

        return $id;
    }

    /**
     * Stores a message named $name, encoded with the test's serializer, at $sequence.
     *
     * @param list<\Symfony\Component\Messenger\Stamp\StampInterface> $stamps
     */
    private function store(int $sequence, string $subject, string $name, array $stamps = []): void
    {
        $message = new \stdClass();
        $message->name = $name;
        $this->stored[$sequence] = ['subject' => $subject, 'payload' => (string) $this->serializer->encode(new Envelope($message, $stamps))['body']];
    }

    /**
     * The headers of a marker the server stores (ADR-43), as a wire block.
     */
    private static function markerHeaders(string $reason): string
    {
        return NatsHeaders::toWireBlock(['Nats-Marker-Reason' => $reason, 'Nats-TTL' => '1m0s', 'Nats-Rollup' => 'sub']);
    }

    /**
     * The JetStream double over {@see $stored}. A refusal or failure given for a method is thrown by it instead.
     *
     * Its publishes go to $stream: {@see $stored} for the failure transport's own stream, {@see $otherStreams} for any
     * other. As JetStream within a stream's duplicate window, a publish whose Nats-Msg-Id the stream holds already is
     * answered with a PubAck that says duplicate and the sequence of the message stored under that id, and stores
     * nothing ({@see $duplicates}). The double remembers an id for good, through deletes too: a test runs well within
     * any window.
     *
     * @param array<string, \Throwable> $refused
     */
    private function storedStream(?\Throwable $consumerInfo = null, ?\Throwable $deleteFails = null, bool $deleteConfirmed = true, array $refused = [], string $stream = self::STREAM): JetStreamContext
    {
        $jetStream = $this->createStub(JetStreamContext::class);

        $jetStream->method('getConsumer')->willReturnCallback(function (string $stream, string $consumer) use ($consumerInfo, $refused): Future {
            $this->requests[] = 'info';
            $this->setupsAtInfo[] = $this->current?->setups;
            $failure = $refused['getConsumer'] ?? $consumerInfo;
            if ($failure !== null) {
                return Future::error($failure);
            }

            $config = ['durable_name' => $consumer, 'ack_policy' => 'explicit', 'deliver_policy' => 'all'];
            if ($this->filters !== []) {
                $config['filter_subjects'] = $this->filters;
            }

            $info = [
                'stream_name' => $stream,
                'name' => $consumer,
                'config' => $config,
                'num_pending' => count($this->stored),
                'num_ack_pending' => 0,
            ];
            if ($this->floor !== null) {
                $info['ack_floor'] = ['consumer_seq' => $this->floor, 'stream_seq' => $this->floor];
            }

            return Future::complete(ConsumerInfo::fromArray($info));
        });

        $jetStream->method('getNextMessageForSubject')->willReturnCallback(function (string $stream, string $subject, int $start) use ($refused): Future {
            $this->requests[] = sprintf('next %s %d', $subject, $start);
            $this->countARead();
            if (isset($refused['getNextMessageForSubject'])) {
                return Future::error($refused['getNextMessageForSubject']);
            }

            ksort($this->stored);
            foreach ($this->stored as $sequence => $message) {
                if ($sequence >= $start && self::takes($subject, $message['subject'])) {
                    return Future::complete(new StoredMessage($message['subject'], $sequence, '2026-12-10T00:00:00Z', $message['payload'], $message['headers'] ?? null));
                }
            }

            return Future::error(new JetStreamException('no message found', 404, null, 10037));
        });

        $jetStream->method('getStreamMessage')->willReturnCallback(function (string $stream, int $sequence) use ($refused): Future {
            $this->requests[] = 'get ' . $sequence;
            $this->countARead();
            if (isset($refused['getStreamMessage'])) {
                return Future::error($refused['getStreamMessage']);
            }

            $message = $this->stored[$sequence] ?? null;

            return $message === null
                ? Future::error(new JetStreamException('no message found', 404, null, 10037))
                : Future::complete(new NatsMessage($message['subject'], 0, null, $message['payload'], $message['headers'] ?? null));
        });

        $jetStream->method('deleteMessage')->willReturnCallback(function (string $stream, int $sequence) use ($deleteFails, $deleteConfirmed, $refused): Future {
            $this->requests[] = 'delete ' . $sequence;
            $failure = $refused['deleteMessage'] ?? $deleteFails;
            if ($failure !== null) {
                return Future::error($failure);
            }

            if (!isset($this->stored[$sequence])) {
                return Future::error(new JetStreamException(sprintf('sequence %d not found', $sequence), 400, null, 10043));
            }

            if ($deleteConfirmed) {
                unset($this->stored[$sequence]);
            }

            return Future::complete($deleteConfirmed);
        });

        $jetStream->method('publish')->willReturnCallback(function (string $subject, string $payload, array $headers = [], ?string $msgId = null) use ($stream): Future {
            $this->requests[] = 'publish ' . $subject;
            if ($msgId !== null && isset($this->messageIds[$stream][$msgId])) {
                $this->duplicates[] = $stream . ' ' . $msgId;

                return Future::complete(new PubAck($stream, $this->messageIds[$stream][$msgId], true, []));
            }

            $sequence = $this->nextSequence($stream);
            if ($stream === self::STREAM) {
                $this->stored[$sequence] = ['subject' => $subject, 'payload' => $payload];
            } else {
                $this->otherStreams[$stream][$sequence] = ['subject' => $subject, 'payload' => $payload];
            }

            if ($msgId !== null) {
                $this->messageIds[$stream][$msgId] = $sequence;
            }

            return Future::complete(new PubAck($stream, $sequence, false, []));
        });

        foreach (['ack', 'ackSync', 'nak', 'term', 'inProgress'] as $settlement) {
            $jetStream->method($settlement)->willReturnCallback(function (NatsMessage $message) use ($settlement): Future {
                $this->requests[] = $settlement . ' ' . $message->replyTo;

                return Future::complete();
            });
        }

        $jetStream->method('nakWithDelay')->willReturnCallback(function (NatsMessage $message, int $delayMs): Future {
            $this->requests[] = sprintf('nakWithDelay %s %d', $message->replyTo, $delayMs);

            return Future::complete();
        });

        return $jetStream;
    }

    private function countARead(): void
    {
        if (++$this->reads > self::MAX_READS) {
            throw new \LogicException(sprintf('More than %d stream reads: a listing that never ends.', self::MAX_READS));
        }
    }

    /**
     * Whether the NATS subject filter $filter takes $subject: "*" one token, a final ">" one or more.
     */
    private static function takes(string $filter, string $subject): bool
    {
        $filterTokens = explode('.', $filter);
        $subjectTokens = explode('.', $subject);
        foreach ($filterTokens as $position => $token) {
            if ($token === '>') {
                return count($subjectTokens) > $position;
            }

            if (!isset($subjectTokens[$position]) || ($token !== '*' && $token !== $subjectTokens[$position])) {
                return false;
            }
        }

        return count($filterTokens) === count($subjectTokens);
    }

    /**
     * An envelope as all() or find() gives it for the stream sequence $sequence.
     */
    private static function listed(int $sequence): Envelope
    {
        return new Envelope(new \stdClass(), [new TransportMessageIdStamp((string) $sequence), new ListedFromStreamStamp($sequence)]);
    }

    /**
     * @param iterable<Envelope> $envelopes
     */
    private function onlyEnvelope(iterable $envelopes): Envelope
    {
        $all = iterator_to_array($envelopes, false);
        self::assertCount(1, $all);

        return $all[0];
    }

    private static function nameOf(Envelope $envelope): string
    {
        $message = $envelope->getMessage();
        self::assertInstanceOf(\stdClass::class, $message);

        return $message->name;
    }

    private static function idOf(Envelope $envelope): mixed
    {
        return $envelope->last(TransportMessageIdStamp::class)?->getId();
    }

    private static function locatorOf(object $service): ContainerInterface
    {
        return new class ($service) implements ContainerInterface {
            public function __construct(private object $service)
            {
            }

            public function get(string $id): object
            {
                return $this->service;
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
    }
}
