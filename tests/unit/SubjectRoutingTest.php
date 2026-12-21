<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit;

use Amp\Future;
use IDCT\NATS\Connection\Enum\ConnectionState;
use IDCT\NATS\Core\NatsClient;
use IDCT\NATS\Core\NatsMessage;
use IDCT\NATS\Exception\JetStreamException;
use IDCT\NATS\Exception\UnsupportedFeatureException;
use IDCT\NATS\JetStream\Configuration\ConsumerConfiguration;
use IDCT\NATS\JetStream\Configuration\StreamConfiguration;
use IDCT\NATS\JetStream\JetStreamContext;
use IDCT\NATS\JetStream\Models\AccountInfo;
use IDCT\NATS\JetStream\Models\ConsumerInfo;
use IDCT\NATS\JetStream\Models\StreamInfo;
use IDCT\NATS\Protocol\ServerInfo;
use IDCT\NatsMessenger\Stamp\DeduplicationIdStamp;
use IDCT\NatsMessenger\Stamp\NatsReceivedSubjectStamp;
use IDCT\NatsMessenger\Stamp\NatsSubjectStamp;
use IDCT\NatsMessenger\Tests\Support\JetStreamInjectedNatsTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Per-message subjects: the topic is the default publish subject, a NatsSubjectStamp names another, and
 * additional_subjects adds the patterns the stream and the durable consumer cover next to the topic.
 */
final class SubjectRoutingTest extends TestCase
{
    private const DSN = 'nats://localhost:4222/test-stream/test-topic';

    private const EXTRA = 'test-topic.updated.>';

    /** The refusal of additional_subjects when the create's reply shows a JetStream before NATS 2.10. */
    private const REFUSED_AFTER_THE_CREATE = "The 'additional_subjects' option requires NATS Server >= 2.10, but the stream"
        . " 'test-stream' that the create returned has no 'compression' setting, which every JetStream of 2.10 or later"
        . " reports: the JetStream that holds it (on a leaf node under jetstream_domain, the hub's) is older than 2.10 and"
        . ' would leave the consumer without a filter. The stream was written, its consumer was not. Remove'
        . ' additional_subjects or upgrade NATS.';

    /** The refusal of additional_subjects when the stream as it exists shows a JetStream before NATS 2.10. */
    private const REFUSED_BEFORE_THE_UPDATE = "The 'additional_subjects' option requires NATS Server >= 2.10, but the stream"
        . " 'test-stream' as it exists has no 'compression' setting, which every JetStream of 2.10 or later reports: the"
        . " JetStream that holds it (on a leaf node under jetstream_domain, the hub's) is older than 2.10 and would leave"
        . ' the consumer without a filter. Nothing was written. Remove additional_subjects or upgrade NATS.';

    public function testSendPublishesToTheStampedSubject(): void
    {
        $transport = $this->transportExpectingPublishTo('test-topic.updated.42');

        $transport->send(new Envelope(new \stdClass(), [new NatsSubjectStamp('test-topic.updated.42')]));
    }

    public function testSendPublishesToTheTopicWithoutAStamp(): void
    {
        $transport = $this->transportExpectingPublishTo('test-topic');

        $transport->send(new Envelope(new \stdClass()));
    }

    public function testSendAcceptsAStampNamingTheTopicWithoutAdditionalSubjects(): void
    {
        $transport = $this->transportExpectingPublishTo('test-topic', []);

        $transport->send(new Envelope(new \stdClass(), [new NatsSubjectStamp('test-topic')]));
    }

    #[DataProvider('subjectsTheConsumerReadsProvider')]
    public function testSendPublishesToAStampedSubjectTheConsumerReads(string $additionalSubjects, string $subject): void
    {
        $transport = $this->transportExpectingPublishTo($subject, ['additional_subjects' => $additionalSubjects]);

        $transport->send(new Envelope(new \stdClass(), [new NatsSubjectStamp($subject)]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function subjectsTheConsumerReadsProvider(): iterable
    {
        yield '> for one token' => ['test-topic.updated.>', 'test-topic.updated.42'];
        yield '> for several tokens' => ['test-topic.updated.>', 'test-topic.updated.42.price'];
        yield '* for one token' => ['test-topic.*.updated', 'test-topic.42.updated'];
    }

    #[DataProvider('subjectsTheConsumerDoesNotReadProvider')]
    public function testSendPublishesToTheTopicWhenTheConsumerDoesNotReadTheStampedSubject(?string $additionalSubjects, string $subject): void
    {
        $transport = $this->transportExpectingPublishTo('test-topic', ['additional_subjects' => $additionalSubjects]);

        $transport->send(new Envelope(new \stdClass(), [new NatsSubjectStamp($subject)]));
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function subjectsTheConsumerDoesNotReadProvider(): iterable
    {
        yield 'no pattern matches' => [self::EXTRA, 'other-topic.updated.1'];
        yield 'no additional_subjects' => [null, 'test-topic.updated.42'];
        yield '> stands for at least one token' => ['test-topic.updated.>', 'test-topic.updated'];
        yield '* stands for one token, not two' => ['test-topic.updated.*', 'test-topic.updated.42.price'];
    }

    /**
     * Symfony's retry listener re-sends the envelope the worker received, with its ReceivedStamp and the
     * subject stamp get() added, plus a retry count.
     */
    public function testSendPublishesARetryToTheSubjectTheMessageArrivedOn(): void
    {
        $transport = $this->transportExpectingPublishTo('test-topic.updated.42');

        $transport->send(new Envelope(new \stdClass(), [
            new ReceivedStamp('test'),
            new NatsReceivedSubjectStamp('test-topic.updated.42'),
            new RedeliveryStamp(1),
        ]));
    }

    public function testSendIgnoresTheReceivedSubjectWhenTheEnvelopeIsNotARetry(): void
    {
        $transport = $this->transportExpectingPublishTo('test-topic');

        $transport->send(new Envelope(new \stdClass(), [
            new ReceivedStamp('test'),
            new NatsReceivedSubjectStamp('test-topic.updated.42'),
        ]));
    }

    /**
     * A retry count alone does not make a retry: no worker received this envelope (an application stamped a
     * fresh dispatch itself), so it is published like one.
     */
    public function testSendIgnoresTheReceivedSubjectWithoutAReceivedStamp(): void
    {
        $transport = $this->transportExpectingPublishTo('test-topic');

        $transport->send(new Envelope(new \stdClass(), [
            new NatsReceivedSubjectStamp('test-topic.updated.42'),
            new RedeliveryStamp(1),
        ]));
    }

    /**
     * The envelope Symfony's failure listener sends: the one the worker received, its retries used up, with
     * the failure stamp and a RedeliveryStamp(0) appended. The received subject belongs to the transport the
     * message failed on; the failure transport publishes to its own topic.
     */
    public function testSendPublishesAFailureTransportCopyToTheTopic(): void
    {
        $transport = $this->transportExpectingPublishTo('test-topic');

        $transport->send(new Envelope(new \stdClass(), [
            new ReceivedStamp('source'),
            new NatsReceivedSubjectStamp('source-topic.updated.42'),
            new RedeliveryStamp(3),
            new SentToFailureTransportStamp('source'),
            new DelayStamp(0),
            new RedeliveryStamp(0),
        ]));
    }

    /**
     * A message retried on the failure transport (messenger:failed:retry, the handler failing again, that
     * transport's retry strategy): it keeps the failure stamp of its first trip, and is a retry like any
     * other, so it goes back to the subject it arrived on, as nats mode leaves it to NATS for the same reason.
     */
    public function testSendPublishesARetryOnTheFailureTransportToTheSubjectItArrivedOn(): void
    {
        $transport = $this->transportExpectingPublishTo('test-topic.retried.42');

        $transport->send(new Envelope(new \stdClass(), [
            new ReceivedStamp('failed'),
            new NatsReceivedSubjectStamp('test-topic.retried.42'),
            new SentToFailureTransportStamp('source'),
            new RedeliveryStamp(0),
            new RedeliveryStamp(1),
        ]));
    }

    /**
     * The consumer delivered the message from that subject, so its filters on the server match it, even when this
     * transport's own options do not list it (the durable widened by hand, say).
     */
    public function testSendPublishesARetryToTheReceivedSubjectEvenWhenTheOptionsDoNotListIt(): void
    {
        $transport = $this->transportExpectingPublishTo('test-topic.edited.42');

        $transport->send(new Envelope(new \stdClass(), [
            new ReceivedStamp('test'),
            new NatsReceivedSubjectStamp('test-topic.edited.42'),
            new RedeliveryStamp(1),
        ]));
    }

    public function testSendPrefersTheStampOverTheReceivedSubject(): void
    {
        $transport = $this->transportExpectingPublishTo('test-topic');

        $transport->send(new Envelope(new \stdClass(), [
            new ReceivedStamp('test'),
            new NatsReceivedSubjectStamp('test-topic.updated.42'),
            new RedeliveryStamp(1),
            new NatsSubjectStamp('test-topic'),
        ]));
    }

    /**
     * The message waits under the topic, where the consumer never reads, and is delivered to the stamped subject.
     */
    public function testSendSchedulesADelayedStampedMessageUnderTheTopicForTheStampedSubject(): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())
            ->method('publish')
            ->with(
                self::matchesRegularExpression('/^test-topic\.delayed\.[0-9a-f-]{36}$/'),
                'encoded',
                self::callback(static fn (array $headers): bool => ($headers['Nats-Schedule-Target'] ?? null) === 'test-topic.updated.42'
                    && str_starts_with((string) ($headers['Nats-Schedule'] ?? ''), '@at ')),
            )
            ->willReturn(Future::complete());
        self::answerTheApiLevel($jetStream);
        $transport = $this->transport($jetStream, ['scheduled_messages' => true]);

        $transport->send(new Envelope(new \stdClass(), [new NatsSubjectStamp('test-topic.updated.42'), new DelayStamp(5000)]));
    }

    public function testSendSchedulesADelayedMessageForTheTopicWhenTheConsumerDoesNotReadTheStampedSubject(): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())
            ->method('publish')
            ->with(
                self::matchesRegularExpression('/^test-topic\.delayed\.[0-9a-f-]{36}$/'),
                'encoded',
                self::callback(static fn (array $headers): bool => ($headers['Nats-Schedule-Target'] ?? null) === 'test-topic'
                    && str_starts_with((string) ($headers['Nats-Schedule'] ?? ''), '@at ')),
            )
            ->willReturn(Future::complete());
        self::answerTheApiLevel($jetStream);
        $transport = $this->transport($jetStream, ['scheduled_messages' => true]);

        $transport->send(new Envelope(new \stdClass(), [new NatsSubjectStamp('other-topic.updated.1'), new DelayStamp(5000)]));
    }

    /**
     * JetStream deduplicates per stream whatever the subject, so a Nats-Msg-Id naming the topic dropped the copy
     * one transport sent to a second stamped subject under the same deduplication id.
     */
    public function testSendGivesTheCopiesForTwoStampedSubjectsMessageIdsOfTheirOwn(): void
    {
        $transport = $this->transport($this->jetStreamRecordingMessageIds($messageIds));

        $transport->send(new Envelope(new \stdClass(), [new DeduplicationIdStamp('order-42'), new NatsSubjectStamp('test-topic.updated.1')]));
        $transport->send(new Envelope(new \stdClass(), [new DeduplicationIdStamp('order-42'), new NatsSubjectStamp('test-topic.updated.2')]));

        self::assertSame(['order-42:test-topic.updated.1:0', 'order-42:test-topic.updated.2:0'], $messageIds);
    }

    public function testSendGivesATransportThatDoesNotReadTheStampedSubjectAMessageIdOfItsOwn(): void
    {
        $orders = $this->transport($this->jetStreamRecordingMessageIds($ordersIds));
        $audit = new JetStreamInjectedNatsTransport('nats://localhost:4222/test-stream/audit-topic', [], $this->encodingSerializer());
        $audit->setJetStreamContext($this->jetStreamRecordingMessageIds($auditIds));

        $audit->send($orders->send(new Envelope(new \stdClass(), [new DeduplicationIdStamp('order-42'), new NatsSubjectStamp('test-topic.updated.42')])));

        self::assertSame(['order-42:test-topic.updated.42:0'], $ordersIds);
        self::assertSame(['order-42:audit-topic:0'], $auditIds);
    }

    #[DataProvider('deduplicateProvider')]
    public function testAStampedMessageRoutedToTwoTransportsGoesToItsSubjectFromOneAndToTheTopicFromTheOther(bool $deduplicate): void
    {
        $orders = $this->transportExpectingPublishTo('test-topic.updated.42', ['deduplicate' => $deduplicate]);
        $auditJetStream = $this->createMock(JetStreamContext::class);
        $auditJetStream->expects(self::once())
            ->method('publish')
            ->with('audit-topic', 'encoded', [])
            ->willReturn(Future::complete());
        $audit = new JetStreamInjectedNatsTransport('nats://localhost:4222/audit-stream/audit-topic', ['deduplicate' => $deduplicate], $this->encodingSerializer());
        $audit->setJetStreamContext($auditJetStream);
        $bus = new MessageBus([new SendMessageMiddleware(new SendersLocator(
            [\stdClass::class => ['orders', 'audit']],
            new ServiceLocator(['orders' => static fn () => $orders, 'audit' => static fn () => $audit]),
        ))]);

        $bus->dispatch(new Envelope(new \stdClass(), [new NatsSubjectStamp('test-topic.updated.42')]));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function deduplicateProvider(): iterable
    {
        yield 'deduplicate off' => [false];
        yield 'deduplicate on' => [true];
    }

    /**
     * The id names the schedule's target, not the `{topic}.delayed.{uuid}` subject the message waits on, whose fresh
     * uuid would make every id unique.
     */
    public function testSendNamesTheScheduleTargetInTheMessageIdOfADelayedStampedMessage(): void
    {
        $jetStream = $this->jetStreamRecordingMessageIds($messageIds);
        self::answerTheApiLevel($jetStream);
        $transport = $this->transport($jetStream, ['scheduled_messages' => true]);

        $transport->send(new Envelope(new \stdClass(), [
            new DeduplicationIdStamp('order-42'),
            new NatsSubjectStamp('test-topic.updated.42'),
            new DelayStamp(5000),
        ]));

        self::assertSame(['order-42:test-topic.updated.42:0'], $messageIds);
    }

    public function testSendNamesTheReceivedSubjectInTheMessageIdOfARetry(): void
    {
        $transport = $this->transport($this->jetStreamRecordingMessageIds($messageIds));

        $transport->send(new Envelope(new \stdClass(), [
            new DeduplicationIdStamp('order-42'),
            new ReceivedStamp('test'),
            new NatsReceivedSubjectStamp('test-topic.updated.42'),
            new RedeliveryStamp(1),
        ]));

        self::assertSame(['order-42:test-topic.updated.42:1'], $messageIds);
    }

    public function testSendNamesTheTopicInTheMessageIdOfAFailureTransportCopy(): void
    {
        $transport = $this->transport($this->jetStreamRecordingMessageIds($messageIds));

        $transport->send(new Envelope(new \stdClass(), [
            new DeduplicationIdStamp('order-42'),
            new ReceivedStamp('source'),
            new NatsReceivedSubjectStamp('source-topic.updated.42'),
            new RedeliveryStamp(3),
            new SentToFailureTransportStamp('source'),
            new DelayStamp(0),
            new RedeliveryStamp(0),
        ]));

        self::assertSame(['order-42:test-topic:0:failed:source'], $messageIds);
    }

    public function testGetStampsTheSubjectTheMessageArrivedOn(): void
    {
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('fetchBatch')->willReturn(Future::complete([
            new NatsMessage(subject: 'test-topic.updated.42', sid: 1, replyTo: '$JS.ACK.test-stream.client.1.1.1.0.0', payload: 'encoded'),
        ]));
        $transport = $this->transport($jetStream);

        $envelopes = [...$transport->get()];

        self::assertCount(1, $envelopes);
        self::assertSame('test-topic.updated.42', $envelopes[0]->last(NatsReceivedSubjectStamp::class)?->subject);
    }

    public function testGetAddsNoReceivedSubjectStampWithoutAdditionalSubjects(): void
    {
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('fetchBatch')->willReturn(Future::complete([
            new NatsMessage(subject: 'test-topic', sid: 1, replyTo: '$JS.ACK.test-stream.client.1.1.1.0.0', payload: 'encoded'),
        ]));
        $transport = $this->transport($jetStream, ['additional_subjects' => null]);

        $envelopes = [...$transport->get()];

        self::assertCount(1, $envelopes);
        self::assertNull($envelopes[0]->last(NatsReceivedSubjectStamp::class));
    }

    /**
     * decode() is given the subject each message arrived on as extra.subject, whether it is the topic or one of
     * additional_subjects: the same subject the stamp names after decoding.
     */
    public function testGetGivesDecodeTheArrivalSubjectOfEachMessageAsExtra(): void
    {
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('fetchBatch')->willReturn(Future::complete([
            new NatsMessage(subject: 'test-topic', sid: 1, replyTo: '$JS.ACK.test-stream.client.1.1.1.0.0', payload: 'encoded'),
            new NatsMessage(subject: 'test-topic.updated.42', sid: 2, replyTo: '$JS.ACK.test-stream.client.1.2.1.0.0', payload: 'encoded'),
        ]));
        $serializer = $this->recordingSerializer($decoded);
        $transport = new JetStreamInjectedNatsTransport(self::DSN, ['additional_subjects' => self::EXTRA], $serializer);
        $transport->setJetStreamContext($jetStream);

        iterator_to_array($transport->get(), false);

        self::assertSame([
            ['body' => 'encoded', 'headers' => [], 'extra' => ['subject' => 'test-topic']],
            ['body' => 'encoded', 'headers' => [], 'extra' => ['subject' => 'test-topic.updated.42']],
        ], $decoded);
    }

    /**
     * Without additional_subjects every message arrives on the topic, and decode() still gets it as extra.subject.
     */
    public function testGetGivesDecodeTheTopicAsExtraWithoutAdditionalSubjects(): void
    {
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('fetchBatch')->willReturn(Future::complete([
            new NatsMessage(subject: 'test-topic', sid: 1, replyTo: '$JS.ACK.test-stream.client.1.1.1.0.0', payload: 'encoded'),
        ]));
        $serializer = $this->recordingSerializer($decoded);
        $transport = new JetStreamInjectedNatsTransport(self::DSN, ['additional_subjects' => null], $serializer);
        $transport->setJetStreamContext($jetStream);

        iterator_to_array($transport->get(), false);

        self::assertSame([
            ['body' => 'encoded', 'headers' => [], 'extra' => ['subject' => 'test-topic']],
        ], $decoded);
    }

    /**
     * From Symfony Messenger 8.1 on, a decoding failure's encodedEnvelope carries the arrival subject too, since it
     * is built from the same $encoded array decode() was given.
     */
    public function testFromMessenger81TheDecodingFailureCarriesTheArrivalSubjectAsExtra(): void
    {
        if (!(new \ReflectionClass(MessageDecodingFailedException::class))->hasMethod('wrap')) {
            self::markTestSkipped('Symfony Messenger before 8.1 has no MessageDecodingFailedException::wrap().');
        }

        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('fetchBatch')->willReturn(Future::complete([
            new NatsMessage(subject: 'test-topic.updated.42', sid: 1, replyTo: '$JS.ACK.test-stream.client.1.1.1.0.0', payload: 'broken'),
        ]));
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('decode')->willThrowException(new MessageDecodingFailedException('decode failed'));
        $transport = new JetStreamInjectedNatsTransport(self::DSN, ['additional_subjects' => self::EXTRA], $serializer);
        $transport->setJetStreamContext($jetStream);

        $envelopes = [...$transport->get()];

        self::assertCount(1, $envelopes);
        $failure = $envelopes[0]->getMessage();
        self::assertInstanceOf(MessageDecodingFailedException::class, $failure);
        self::assertSame(['body' => 'broken', 'headers' => [], 'extra' => ['subject' => 'test-topic.updated.42']], $failure->encodedEnvelope);
    }

    public function testSetupCreatesTheStreamAndConsumerWithTheAdditionalSubjects(): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())
            ->method('addStream')
            ->with(self::callback(static fn (StreamConfiguration $config): bool => ($config->toArray()['subjects'] ?? null) === ['test-topic', self::EXTRA, 'test-topic.delayed.>']))
            ->willReturn(Future::complete());
        $jetStream->expects(self::once())
            ->method('addConsumer')
            ->with('test-stream', self::callback(static function (ConsumerConfiguration $config): bool {
                $options = $config->toArray();

                return ($options['filter_subjects'] ?? null) === ['test-topic', self::EXTRA]
                    && !array_key_exists('filter_subject', $options);
            }))
            ->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => [self::EXTRA, 'test-topic']])));
        self::answerTheApiLevel($jetStream);
        $transport = $this->transport($jetStream, ['scheduled_messages' => true]);

        $transport->setup();
    }

    /**
     * The create's reply is the stream of a JetStream before NATS 2.10, which has no `compression`: on a leaf node of
     * 2.15.3 under jetstream_domain in front of a hub of 2.9.25, and on a plain 2.9.25 server. The connected server's
     * release does not decide. setup() refuses before it reads or writes the consumer, which the hub would leave
     * without a filter, and the message says the stream was written. The setup asks for no API level either.
     */
    #[DataProvider('connectedServersOfAJetStreamBeforeNats210Provider')]
    public function testSetupRefusesAdditionalSubjectsWhenTheCreatedStreamShowsAJetStreamBeforeNats210(string $connected): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())->method('addStream')->willReturn(Future::complete(self::streamReply(compression: false)));
        $jetStream->expects(self::never())->method('updateStream');
        $jetStream->expects(self::never())->method('getConsumer');
        $jetStream->expects(self::never())->method('addConsumer');
        $jetStream->expects(self::never())->method('accountInfo');
        $transport = $this->transport($jetStream);
        $transport->setClient($this->clientOfAServerReporting($connected));

        $this->assertSetupRefuses(self::REFUSED_AFTER_THE_CREATE, $transport);
    }

    /**
     * The stream exists, and as it exists it is the stream of a JetStream before NATS 2.10: setup() refuses on what it
     * read, before the update, which would add the patterns to it, and before the consumer. Nothing is written.
     */
    #[DataProvider('connectedServersOfAJetStreamBeforeNats210Provider')]
    public function testSetupRefusesAdditionalSubjectsBeforeItUpdatesTheExistingStreamOfAJetStreamBeforeNats210(string $connected): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())->method('addStream')->willReturnCallback(static fn (): Future => Future::error(new JetStreamException('stream name already in use with a different configuration', 400)));
        $jetStream->expects(self::once())->method('getStream')->willReturn(Future::complete(self::streamReply(compression: false)));
        $jetStream->expects(self::never())->method('updateStream');
        $jetStream->expects(self::never())->method('getConsumer');
        $jetStream->expects(self::never())->method('addConsumer');
        $jetStream->expects(self::never())->method('accountInfo');
        $transport = $this->transport($jetStream);
        $transport->setClient($this->clientOfAServerReporting($connected));

        $this->assertSetupRefuses(self::REFUSED_BEFORE_THE_UPDATE, $transport);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function connectedServersOfAJetStreamBeforeNats210Provider(): iterable
    {
        yield 'a leaf node of 2.15.3 in front of a hub of 2.9.25' => ['2.15.3'];
        yield 'a plain server of 2.9.25' => ['2.9.25'];
    }

    /**
     * `messenger:setup-transports` calls setup() on a transport that has not connected yet: the create goes out on the
     * connection setup() opens, and its reply decides.
     */
    public function testTheFirstSetupOfATransportThatHasNotConnectedRefusesAdditionalSubjectsOnAJetStreamBeforeNats210(): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())->method('addStream')->willReturn(Future::complete(self::streamReply(compression: false)));
        $jetStream->expects(self::never())->method('addConsumer');
        $transport = new JetStreamInjectedNatsTransport(self::DSN, ['additional_subjects' => self::EXTRA], $this->encodingSerializer());
        $transport->connectsTo($this->clientOfAServerReporting('2.9.25'), $jetStream);

        $this->assertSetupRefuses(self::REFUSED_AFTER_THE_CREATE, $transport);
    }

    /**
     * The stream shows a JetStream of NATS 2.10 or later, `compression` in its config, behind a connected server of
     * 2.9.25: a leaf node of 2.9 in front of a newer hub. setup() goes on, asks for no API level, and the consumer gets
     * the topic and the pattern. The stream is the create's reply, or the stream as it exists before the update.
     */
    #[DataProvider('createdOrExistingProvider')]
    public function testSetupGoesOnWithAdditionalSubjectsWhenTheStreamShowsNats210ThoughTheConnectedServerIsOlder(bool $exists): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        self::writeTheStream($jetStream, $exists, compression: true);
        $jetStream->expects(self::never())->method('accountInfo');
        $jetStream->expects(self::once())
            ->method('addConsumer')
            ->with('test-stream', self::callback(static function (ConsumerConfiguration $config): bool {
                $options = $config->toArray();

                return ($options['filter_subjects'] ?? null) === ['test-topic', self::EXTRA] && !array_key_exists('filter_subject', $options);
            }))
            ->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => ['test-topic', self::EXTRA]])));
        $transport = $this->transport($jetStream);
        $transport->setClient($this->clientOfAServerReporting('2.9.25'));

        $transport->setup();
    }

    /**
     * Without additional_subjects, behind the same leaf node of 2.9: the consumer keeps the filter another process
     * gave it, as on any JetStream of 2.10 or later. Up to 5.16.0 the connected server's release decided, and the
     * setup narrowed the consumer to the topic, so `legacy.>` was no longer delivered, without an error.
     */
    #[DataProvider('createdOrExistingProvider')]
    public function testSetupKeepsTheFiltersOfAnExistingConsumerWhenTheStreamShowsNats210ThoughTheConnectedServerIsOlder(bool $exists): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        self::writeTheStream($jetStream, $exists, compression: true);
        $jetStream->method('getConsumer')->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => ['test-topic', 'legacy.>']])));
        $jetStream->expects(self::once())
            ->method('addConsumer')
            ->with('test-stream', self::callback(static function (ConsumerConfiguration $config): bool {
                $options = $config->toArray();

                return ($options['filter_subjects'] ?? null) === ['test-topic', 'legacy.>'] && !array_key_exists('filter_subject', $options);
            }))
            ->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => ['test-topic', 'legacy.>']])));
        $transport = $this->transport($jetStream, ['additional_subjects' => null]);
        $transport->setClient($this->clientOfAServerReporting('2.9.25'));

        $transport->setup();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function createdOrExistingProvider(): iterable
    {
        yield "the create's reply" => [false];
        yield 'the stream as it exists' => [true];
    }

    public function testSetupGoesOnWithAdditionalSubjectsOnNats210(): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())->method('addStream')->willReturn(Future::complete());
        $jetStream->method('addConsumer')->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => ['test-topic', self::EXTRA]])));
        $transport = $this->transport($jetStream);
        $transport->setClient($this->clientOfAServerReporting('2.10.0'));

        $transport->setup();
    }

    /**
     * A stream reply without a config cannot tell which JetStream holds the stream (in practice only a test double's
     * `Future::complete()` gives one): it is let through, even behind a connected server of 2.9.25, and the client's
     * reply check at the consumer write stays the guard.
     */
    #[DataProvider('streamRepliesThatCannotTellProvider')]
    public function testSetupLetsAStreamReplyThatCannotTellThroughWithAdditionalSubjects(?StreamInfo $reply): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())->method('addStream')->willReturn(Future::complete($reply));
        $jetStream->expects(self::once())
            ->method('addConsumer')
            ->with('test-stream', self::callback(static fn (ConsumerConfiguration $config): bool => ($config->toArray()['filter_subjects'] ?? null) === ['test-topic', self::EXTRA]))
            ->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => ['test-topic', self::EXTRA]])));
        $transport = $this->transport($jetStream);
        $transport->setClient($this->clientOfAServerReporting('2.9.25'));

        $transport->setup();
    }

    /**
     * @return iterable<string, array{?StreamInfo}>
     */
    public static function streamRepliesThatCannotTellProvider(): iterable
    {
        yield 'no reply' => [null];
        yield 'a reply without a config' => [new StreamInfo(name: 'test-stream', subjects: [], raw: [])];
    }

    /**
     * The client's own refusal of `filter_subjects` (its reply check of the consumer write) is not the transport's:
     * the message says the JetStream that holds the consumer did not take the filters, and no longer calls the
     * connected server's release too old.
     */
    public function testSetupDescribesAFilterSubjectsRefusalOfTheClientWithoutBlamingTheConnectedServer(): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())->method('addStream')->willReturn(Future::complete(self::streamReply(compression: true)));
        $jetStream->expects(self::once())
            ->method('addConsumer')
            ->willReturnCallback(static fn (): Future => Future::error(new UnsupportedFeatureException('filter_subjects', '2.10', '2.15.3', 'the client refused it')));
        $transport = $this->transport($jetStream);
        $transport->setClient($this->clientOfAServerReporting('2.15.3'));

        $this->assertSetupRefuses(
            "The 'additional_subjects' option requires NATS Server >= 2.10, but the JetStream that holds the consumer (on a"
            . " leaf node under jetstream_domain, the hub's) did not take its filter_subjects after the stream was written,"
            . " so check the consumer's filters. Remove additional_subjects or upgrade NATS.",
            $transport,
        );
    }

    /**
     * additional_subjects does not take over the message of another feature the server lacks: on NATS 2.11, whose
     * JetStream reports API level 1, scheduled_messages is refused with its own message.
     */
    public function testSetupKeepsTheScheduledMessagesRefusalWithAdditionalSubjects(): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        self::answerTheApiLevel($jetStream, 1);
        $jetStream->expects(self::never())->method('addStream');
        $jetStream->expects(self::never())->method('addConsumer');
        $transport = $this->transport($jetStream, ['scheduled_messages' => true]);
        $transport->setClient($this->clientOfAServerReporting('2.11.17'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("The 'scheduled_messages' option requires NATS Server >= 2.12, but the JetStream of this account reports API level 1, and message schedules need API level 2. Disable scheduled_messages or upgrade NATS.");

        $transport->setup();
    }

    /**
     * A JetStream before NATS 2.10, a stream without `compression`, gets `filter_subject` with the topic, as from
     * 5.14.0, whatever filter its consumer has: it ignores `filter_subjects`, which the union with the live filter
     * would need, and would leave the consumer unfiltered (measured on nats-server 2.9.25 with client 2.30.1), and it
     * takes a changed filter. The stream decides, not the connected server: a topic renamed through a leaf node of
     * 2.15.3 in front of a hub of 2.9.25 sets up as on a plain 2.9.25 server, where 5.16.0 sent the union and failed.
     */
    #[DataProvider('jetStreamsBeforeNats210Provider')]
    public function testSetupSendsTheTopicAloneToAJetStreamBeforeNats210(string $connected, bool $exists): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        self::writeTheStream($jetStream, $exists, compression: false);
        $jetStream->method('getConsumer')->willReturn(Future::complete($this->consumerInfo(['filter_subject' => 'old-topic'])));
        $jetStream->expects(self::once())
            ->method('addConsumer')
            ->with('test-stream', self::callback(static function (ConsumerConfiguration $config): bool {
                $options = $config->toArray();

                return ($options['filter_subject'] ?? null) === 'test-topic' && !array_key_exists('filter_subjects', $options);
            }))
            ->willReturn(Future::complete($this->consumerInfo(['filter_subject' => 'test-topic'])));
        $transport = $this->transport($jetStream, ['additional_subjects' => null]);
        $transport->setClient($this->clientOfAServerReporting($connected));

        $transport->setup();
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function jetStreamsBeforeNats210Provider(): iterable
    {
        yield "a leaf node of 2.15.3 in front of a hub of 2.9.25, the create's reply" => ['2.15.3', false];
        yield 'a leaf node of 2.15.3 in front of a hub of 2.9.25, the stream as it exists' => ['2.15.3', true];
        yield 'a plain server of 2.9.25' => ['2.9.25', false];
    }

    /**
     * Without additional_subjects too: a topic renamed in the DSN, the stream and the consumer name kept, is added
     * beside the old one on NATS 2.10 and later, where 5.14.0 replaced it. The old filter stays until someone removes
     * it (README, "Removing a pattern").
     */
    public function testSetupAddsARenamedTopicBesideTheOldOneOnAnExistingConsumer(): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->method('addStream')->willReturn(Future::complete());
        $jetStream->method('getConsumer')->willReturn(Future::complete($this->consumerInfo(['filter_subject' => 'old-topic'])));
        $jetStream->expects(self::once())
            ->method('addConsumer')
            ->with('test-stream', self::callback(static function (ConsumerConfiguration $config): bool {
                $options = $config->toArray();

                return ($options['filter_subjects'] ?? null) === ['test-topic', 'old-topic'] && !array_key_exists('filter_subject', $options);
            }))
            ->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => ['test-topic', 'old-topic']])));
        $transport = $this->transport($jetStream, ['additional_subjects' => null]);
        $transport->setClient($this->clientOfAServerReporting('2.10.29'));

        $transport->setup();
    }

    public function testSetupAddsTheAdditionalSubjectsToAnExistingStream(): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())
            ->method('addStream')
            ->willReturn(Future::error(new JetStreamException('stream already exists', 400)));
        $jetStream->expects(self::once())
            ->method('getStream')
            ->willReturn(Future::complete(new StreamInfo(
                name: 'test-stream',
                subjects: ['test-topic', 'operator.subject'],
                raw: ['config' => ['name' => 'test-stream', 'subjects' => ['test-topic', 'operator.subject'], 'storage' => 'file', 'compression' => 'none']],
            )));
        $jetStream->expects(self::once())
            ->method('updateStream')
            ->with('test-stream', self::callback(static fn (array $options): bool => ($options['subjects'] ?? null) === ['test-topic', 'operator.subject', self::EXTRA]))
            ->willReturn(Future::complete());
        $jetStream->expects(self::once())
            ->method('addConsumer')
            ->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => ['test-topic', self::EXTRA]])));
        $transport = $this->transport($jetStream);

        $transport->setup();
    }

    /**
     * mergeSubjects() leaves out a desired subject (the topic, an additional_subjects entry, or the
     * scheduled-messages delayed pattern) that a subject already on the stream covers, literally or through a
     * wildcard: an operator's stream made with `orders.>` or `orders.*` already stores the topic `orders.created`,
     * and sending it again made JetStream refuse the update as an overlap (err_code 10052, #241).
     *
     * @param list<string> $existingSubjects
     * @param list<string> $expectedSubjects
     * @param list<string> $expectedFilters
     */
    #[DataProvider('wildcardStreamMergeProvider')]
    public function testSetupLeavesOutADesiredSubjectAWildcardOnTheStreamAlreadyCovers(
        array $existingSubjects,
        string $topic,
        ?string $additionalSubjects,
        bool $scheduledMessages,
        array $expectedSubjects,
        array $expectedFilters,
    ): void {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())
            ->method('addStream')
            ->willReturnCallback(static fn (): Future => Future::error(new JetStreamException('stream already exists', 400)));
        // Called once to decide the overlap, or twice when scheduled_messages is on: once more beforehand, to
        // check that the stream to update keeps delayed messages ({@see assertTheStreamToSetUpKeepsDelayedMessages()}).
        $jetStream->expects(self::atLeastOnce())
            ->method('getStream')
            ->with('test-stream')
            ->willReturn(Future::complete(self::existingStreamWithSubjects($existingSubjects)));
        $jetStream->expects(self::once())
            ->method('updateStream')
            ->with('test-stream', self::callback(static fn (array $options): bool => ($options['subjects'] ?? null) === $expectedSubjects))
            ->willReturn(Future::complete());
        $jetStream->expects(self::once())
            ->method('addConsumer')
            ->with('test-stream', self::callback(static function (ConsumerConfiguration $config) use ($expectedFilters): bool {
                $options = $config->toArray();

                return count($expectedFilters) === 1
                    ? ($options['filter_subject'] ?? null) === $expectedFilters[0] && !array_key_exists('filter_subjects', $options)
                    : ($options['filter_subjects'] ?? null) === $expectedFilters && !array_key_exists('filter_subject', $options);
            }))
            ->willReturn(Future::complete($this->consumerInfo(
                count($expectedFilters) === 1 ? ['filter_subject' => $expectedFilters[0]] : ['filter_subjects' => $expectedFilters],
            )));
        if ($scheduledMessages) {
            self::answerTheApiLevel($jetStream);
        }
        $transport = $this->transport(
            $jetStream,
            ['additional_subjects' => $additionalSubjects, 'scheduled_messages' => $scheduledMessages],
            sprintf('nats://localhost:4222/test-stream/%s', $topic),
        );

        $transport->setup();
    }

    /**
     * @return iterable<string, array{list<string>, string, ?string, bool, list<string>, list<string>}>
     */
    public static function wildcardStreamMergeProvider(): iterable
    {
        yield 'the topic covered by a > wildcard' => [['orders.>'], 'orders.created', null, false, ['orders.>'], ['orders.created']];
        yield 'the topic covered by a * wildcard' => [['orders.*'], 'orders.created', null, false, ['orders.*'], ['orders.created']];
        yield 'scheduled messages, the delayed pattern covered too' => [['orders.>'], 'orders.created', null, true, ['orders.>'], ['orders.created']];
        yield 'scheduled messages, the delayed pattern not covered' => [['orders.*'], 'orders.created', null, true, ['orders.*', 'orders.created.delayed.>'], ['orders.created']];
        yield 'an additional_subjects entry covered by the wildcard too' => [['orders.>'], 'orders.created', 'orders.updated.>', false, ['orders.>'], ['orders.created', 'orders.updated.>']];
        yield "another transport's pattern already on the shared stream" => [['jobs', 'orders.>'], 'orders.created', null, false, ['jobs', 'orders.>'], ['orders.created']];
    }

    /**
     * mergeSubjects() only ever adds: a desired pattern that *covers* a subject already on the stream (the other
     * direction) is still sent, since dropping or replacing an operator's subject is not setup()'s call to make
     * (README, "Removing a pattern"). JetStream refuses the overlap as before, and setup() reports it.
     *
     * @param list<string> $existingSubjects
     * @param list<string> $expectedSubjects
     */
    #[DataProvider('overlapStillRefusedOnUpdateProvider')]
    public function testSetupStillRefusesWhenADesiredPatternCoversAnExistingSubject(
        array $existingSubjects,
        string $topic,
        string $additionalSubjects,
        array $expectedSubjects,
    ): void {
        $overlapMessage = sprintf('subject "%s" overlaps with "%s"', $additionalSubjects, $existingSubjects[0]);
        $rejection = new JetStreamException($overlapMessage, 400, errCode: 10052);
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())
            ->method('addStream')
            ->willReturnCallback(static fn (): Future => Future::error(new JetStreamException('stream already exists', 400)));
        $jetStream->expects(self::once())
            ->method('getStream')
            ->with('test-stream')
            ->willReturn(Future::complete(self::existingStreamWithSubjects($existingSubjects)));
        $jetStream->expects(self::once())
            ->method('updateStream')
            ->with('test-stream', self::callback(static fn (array $options): bool => ($options['subjects'] ?? null) === $expectedSubjects))
            ->willReturnCallback(static fn (): Future => Future::error($rejection));
        $jetStream->expects(self::never())->method('addConsumer');
        $transport = $this->transport(
            $jetStream,
            ['additional_subjects' => $additionalSubjects],
            sprintf('nats://localhost:4222/test-stream/%s', $topic),
        );

        try {
            $transport->setup();
            self::fail('setup() should have refused the overlap');
        } catch (\RuntimeException $refusal) {
            self::assertSame("Failed to setup NATS stream 'test-stream': {$overlapMessage}", $refusal->getMessage());
            self::assertSame($rejection, $refusal->getPrevious());
            self::assertSame(10052, $rejection->getErrCode());
        }
    }

    /**
     * @return iterable<string, array{list<string>, string, string, list<string>}>
     */
    public static function overlapStillRefusedOnUpdateProvider(): iterable
    {
        yield 'a partial overlap' => [['orders.*.updated'], 'orders.created', 'orders.eu.>', ['orders.*.updated', 'orders.created', 'orders.eu.>']];
        yield 'a desired pattern that covers a literal on the stream' => [['orders.eu.created'], 'orders.created', 'orders.eu.>', ['orders.eu.created', 'orders.created', 'orders.eu.>']];
        yield 'a desired pattern that covers a wildcard on the stream' => [['orders.*'], 'jobs', 'orders.>', ['orders.*', 'jobs', 'orders.>']];
    }

    /**
     * @param list<string> $existingFilters
     */
    #[DataProvider('existingConsumerFiltersProvider')]
    public function testSetupKeepsTheFiltersOfAnExistingConsumer(?string $additionalSubjects, array $existingFilters): void
    {
        $written = ['test-topic', 'test-topic.updated.>'];
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->method('addStream')->willReturn(Future::complete());
        $jetStream->method('getConsumer')->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => $existingFilters])));
        $jetStream->expects(self::once())
            ->method('addConsumer')
            ->with('test-stream', self::callback(static fn (ConsumerConfiguration $config): bool => ($config->toArray()['filter_subjects'] ?? null) === $written))
            ->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => $written])));
        $transport = $this->transport($jetStream, ['additional_subjects' => $additionalSubjects]);

        $transport->setup();
    }

    /**
     * @return iterable<string, array{?string, list<string>}>
     */
    public static function existingConsumerFiltersProvider(): iterable
    {
        yield 'a pattern the configuration lacks' => [null, ['test-topic', 'test-topic.updated.>']];
        yield 'a pattern a configured one covers' => ['test-topic.updated.>', ['test-topic', 'test-topic.updated.eu.>']];
        yield 'a pattern that covers a configured one' => ['test-topic.updated.eu.>', ['test-topic', 'test-topic.updated.>']];
    }

    /**
     * JetStream's consumer create is an update when the durable exists (the Behat scenario `Setup widens the
     * filters of an existing consumer when a pattern is added` shows it on a live server), so the reply normally
     * carries the filters setup() wrote. The check after it is a guard: a server before NATS 2.10 does not know `filter_subjects` and
     * creates the consumer unfiltered.
     */
    public function testSetupRejectsAConsumerTheServerCreatedWithoutTheFilterSubjects(): void
    {
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('addStream')->willReturn(Future::complete());
        $jetStream->method('addConsumer')->willReturn(Future::complete($this->consumerInfo([])));
        $transport = $this->transport($jetStream);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Consumer filter subjects [] do not match the topic and additional_subjects [test-topic, test-topic.updated.>].');

        $transport->setup();
    }

    /**
     * The same guard against a reply whose filters are not the configured ones, whatever the server's reason.
     */
    public function testSetupRejectsAConsumerWithDifferentFilterSubjects(): void
    {
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('addStream')->willReturn(Future::complete());
        $jetStream->method('addConsumer')->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => ['test-topic', 'test-topic.other.>']])));
        $transport = $this->transport($jetStream);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Consumer filter subjects [test-topic, test-topic.other.>] do not match the topic and additional_subjects [test-topic, test-topic.updated.>].');

        $transport->setup();
    }

    /**
     * The filters are compared as strings: a reply with `10` does not cover a configured `1e1`, though PHP's loose
     * comparison takes the two for the same number. The message lists both sides in their own order, the reply's
     * as the server gave it.
     */
    public function testSetupComparesTheFilterSubjectsAsStrings(): void
    {
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('addStream')->willReturn(Future::complete());
        $jetStream->method('addConsumer')->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => ['test-topic', '10']])));
        $transport = $this->transport($jetStream, ['additional_subjects' => '1e1,10']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Consumer filter subjects [test-topic, 10] do not match the topic and additional_subjects [test-topic, 1e1, 10].');

        $transport->setup();
    }

    /**
     * NATS keeps filter_subject and filter_subjects apart; the check reads whichever the reply carries, and takes
     * an empty filter_subjects for absent.
     *
     * @param array<string, mixed> $filter
     */
    #[DataProvider('reportedFilterShapesProvider')]
    public function testSetupAcceptsEitherFilterFieldTheServerReports(?string $additionalSubjects, array $filter): void
    {
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('addStream')->willReturn(Future::complete());
        $jetStream->method('addConsumer')->willReturn(Future::complete($this->consumerInfo($filter)));
        $transport = $this->transport($jetStream, ['additional_subjects' => $additionalSubjects]);

        $transport->setup();

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{?string, array<string, mixed>}>
     */
    public static function reportedFilterShapesProvider(): iterable
    {
        yield 'topic in filter_subject' => [null, ['filter_subject' => 'test-topic']];
        yield 'topic in a one-element filter_subjects' => [null, ['filter_subjects' => ['test-topic']]];
        yield 'empty filter_subjects next to filter_subject' => [null, ['filter_subjects' => [], 'filter_subject' => 'test-topic']];
        yield 'topic and extra in filter_subjects, in another order' => [self::EXTRA, ['filter_subjects' => [self::EXTRA, 'test-topic']]];
        yield 'empty filter_subject next to filter_subjects' => [self::EXTRA, ['filter_subject' => '', 'filter_subjects' => ['test-topic', self::EXTRA]]];
        yield 'a filter reported as a number' => ['10', ['filter_subjects' => ['test-topic', 10]]];
    }

    public function testSetupRejectsAConsumerReportingNoFilter(): void
    {
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('addStream')->willReturn(Future::complete());
        $jetStream->method('addConsumer')->willReturn(Future::complete($this->consumerInfo(['filter_subjects' => []])));
        $transport = $this->transport($jetStream, ['additional_subjects' => null]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Consumer filter subject does not match the configured topic.');

        $transport->setup();
    }

    /**
     * Without additional_subjects the consumer keeps the filter_subject field it always had.
     */
    public function testSetupKeepsASingleFilterSubjectWithoutAdditionalSubjects(): void
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->method('addStream')->willReturn(Future::complete());
        $jetStream->expects(self::once())
            ->method('addConsumer')
            ->with('test-stream', self::callback(static function (ConsumerConfiguration $config): bool {
                $options = $config->toArray();

                return ($options['filter_subject'] ?? null) === 'test-topic' && !array_key_exists('filter_subjects', $options);
            }))
            ->willReturn(Future::complete($this->consumerInfo(['filter_subject' => 'test-topic'])));
        $transport = $this->transport($jetStream, ['additional_subjects' => null]);

        $transport->setup();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function transportExpectingPublishTo(string $subject, ?array $options = null): JetStreamInjectedNatsTransport
    {
        $jetStream = $this->createMock(JetStreamContext::class);
        $jetStream->expects(self::once())
            ->method('publish')
            ->with($subject, 'encoded', [])
            ->willReturn(Future::complete());

        return $this->transport($jetStream, $options ?? []);
    }

    /**
     * @param list<?string>|null $messageIds
     */
    private function jetStreamRecordingMessageIds(?array &$messageIds): JetStreamContext
    {
        $messageIds = [];
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('publish')->willReturnCallback(
            static function (string $subject, string $payload, array $headers = [], ?string $msgId = null) use (&$messageIds): Future {
                $messageIds[] = $msgId;

                return Future::complete();
            },
        );

        return $jetStream;
    }

    /**
     * A serializer double that records every array decode() is given, in order, and decodes each into an empty
     * envelope.
     *
     * @param list<array<string, mixed>>|null $decoded
     */
    private function recordingSerializer(?array &$decoded): SerializerInterface
    {
        $decoded = [];
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('decode')->willReturnCallback(function (array $encodedEnvelope) use (&$decoded): Envelope {
            $decoded[] = $encodedEnvelope;

            return new Envelope(new \stdClass());
        });

        return $serializer;
    }

    /**
     * Gives a JetStream double the account info of a JetStream of that API level (ADR-44), by default 4 (NATS 2.14),
     * which has message schedules: setup() and a delayed send() with scheduled_messages ask for it.
     */
    private static function answerTheApiLevel(JetStreamContext $jetStream, int $level = 4): void
    {
        self::assertInstanceOf(Stub::class, $jetStream);
        $jetStream->method('accountInfo')->willReturnCallback(static fn (): Future => Future::complete(
            AccountInfo::fromArray(['memory' => 0, 'storage' => 0, 'streams' => 0, 'consumers' => 0, 'api' => ['level' => $level, 'required' => 0]]),
        ));
    }

    private function clientOfAServerReporting(?string $version): NatsClient
    {
        $client = $this->createStub(NatsClient::class);
        $client->method('state')->willReturn(ConnectionState::Open);
        $client->method('serverInfo')->willReturn($version === null ? null : new ServerInfo('id', 'name', $version, true, 1048576, true));

        return $client;
    }

    /**
     * The transport's stream as a JetStream returns it: with `compression` in its config, as every JetStream of NATS
     * 2.10 or later writes it, or without, as NATS 2.9 does.
     */
    private static function streamReply(bool $compression): StreamInfo
    {
        $config = ['name' => 'test-stream', 'subjects' => ['test-topic', self::EXTRA], 'storage' => 'file', 'retention' => 'limits'];

        return StreamInfo::fromArray(['config' => $compression ? $config + ['compression' => 'none'] : $config]);
    }

    /**
     * The transport's stream as it already exists, with an operator-chosen list of subjects (a wildcard among
     * them, or another transport's own pattern), as {@see getExistingStream()} reads it before an update.
     *
     * @param list<string> $subjects
     */
    private static function existingStreamWithSubjects(array $subjects): StreamInfo
    {
        return new StreamInfo(
            name: 'test-stream',
            subjects: $subjects,
            raw: ['config' => ['name' => 'test-stream', 'subjects' => $subjects, 'storage' => 'file', 'compression' => 'none']],
        );
    }

    /**
     * Scripts the stream's write on a JetStream double: the create returns the stream, or the stream exists, the
     * read returns it and the update gives no reply.
     */
    private static function writeTheStream(JetStreamContext $jetStream, bool $exists, bool $compression): void
    {
        self::assertInstanceOf(Stub::class, $jetStream);
        if (!$exists) {
            $jetStream->method('addStream')->willReturn(Future::complete(self::streamReply($compression)));

            return;
        }

        $jetStream->method('addStream')->willReturnCallback(static fn (): Future => Future::error(new JetStreamException('stream name already in use with a different configuration', 400)));
        $jetStream->method('getStream')->willReturn(Future::complete(self::streamReply($compression)));
        $jetStream->method('updateStream')->willReturn(Future::complete());
    }

    /**
     * Runs setup() and checks that it fails with the whole message $expected, from an UnsupportedFeatureException.
     */
    private function assertSetupRefuses(string $expected, JetStreamInjectedNatsTransport $transport): void
    {
        try {
            $transport->setup();
            self::fail('setup() should have refused additional_subjects');
        } catch (\RuntimeException $refusal) {
            self::assertSame($expected, $refusal->getMessage());
            self::assertInstanceOf(UnsupportedFeatureException::class, $refusal->getPrevious());
        }
    }

    private function encodingSerializer(): SerializerInterface
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('encode')->willReturn(['body' => 'encoded']);

        return $serializer;
    }

    /**
     * A transport with additional_subjects set to {@see self::EXTRA} unless the options override it, on
     * {@see self::DSN} unless $dsn overrides it (a topic other than 'test-topic', for a test that reads the
     * stream's existing subjects against it).
     *
     * @param array<string, mixed> $options
     */
    private function transport(JetStreamContext $jetStream, array $options = [], string $dsn = self::DSN): JetStreamInjectedNatsTransport
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('encode')->willReturn(['body' => 'encoded']);
        $serializer->method('decode')->willReturn(new Envelope(new \stdClass()));

        $transport = new JetStreamInjectedNatsTransport($dsn, $options + ['additional_subjects' => self::EXTRA], $serializer);
        $transport->setJetStreamContext($jetStream);

        return $transport;
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function consumerInfo(array $filter): ConsumerInfo
    {
        return new ConsumerInfo(
            streamName: 'test-stream',
            name: 'client',
            push: false,
            raw: ['config' => ['ack_policy' => 'explicit', 'deliver_policy' => 'all'] + $filter],
        );
    }
}
