<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit;

use Amp\Future;
use IDCT\NATS\Connection\ConnectionStats;
use IDCT\NATS\Connection\Enum\ConnectionEvent;
use IDCT\NATS\Connection\Enum\ConnectionState;
use IDCT\NATS\Connection\NatsOptions;
use IDCT\NATS\Core\NatsClient;
use IDCT\NATS\Core\NatsMessage;
use IDCT\NATS\Exception\JetStreamException;
use IDCT\NATS\JetStream\Enum\NoRespondersCause;
use IDCT\NATS\JetStream\JetStreamContext;
use IDCT\NATS\JetStream\Models\ConsumerInfo;
use IDCT\NatsMessenger\Tests\Support\AssertsFailedGets;
use IDCT\NatsMessenger\Tests\Support\ClientInjectedNatsTransport;
use IDCT\NatsMessenger\Tests\Support\FaultInjectingNatsServer;
use IDCT\NatsMessenger\Tests\Support\RecordingLogger;
use IDCT\NatsMessenger\Tests\Support\RttCountingNatsClient;
use IDCT\NatsMessenger\Tests\Support\SubscriptionLimitNatsServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

/**
 * A pull that gets 503 from a server that is going away: a graceful stop or lame duck mode (#106).
 *
 * nats-server answers a pull with 503 (no responders) whenever nothing is subscribed to the consumer's pull subject: for
 * a consumer that does not exist, and also while a server that is going away has stopped the consumer and not yet closed
 * the connection, on a server released before nats-server 2.14.10 and 2.15.3, whose order the scripted server here plays
 * (those two close the client connections before they stop JetStream). A graceful stop of NATS 2.15 takes about 10 ms
 * for each durable consumer on a file stream; lame duck mode on such a server stops JetStream at once and keeps the
 * connections for its grace period (10 s by default). A worker whose pull
 * landed there read the 503 as a missing consumer and ended, with or without `reconnect: true`. After a 503 the transport
 * asks the client why (JetStreamContext::diagnoseNoResponders(), client 2.29): ServerGoingAway is an empty batch, and
 * so is ConsumerFound, as while the consumer's leader changes in a cluster; NoAnswer is asked once more, as a question
 * that arrives during that change is never answered and the next one reaches the new leader (#201); any other cause
 * keeps the 503's reading.
 *
 * The first tests double the client and its JetStream context, to drive each cause and each state of the connection; the
 * others run the real client over the scripted server (`tests/Support/SubscriptionLimitNatsServer.php`) behind a
 * connection that can close right after the question went out (`tests/Support/FaultInjectingNatsServer.php`), as the
 * stopping server closes it, or with the server announcing lame duck mode. An operation that has to succeed gets
 * BUDGET_MS, which it never uses up; only the question a test wants to go unanswered on a connection that stays gets a
 * short budget, where a paused process just ends it sooner. The last ones refuse the question, as nats-server refuses a
 * user who may pull but not ask for consumer info (#131).
 */
final class GracefulStopPullTest extends TestCase
{
    use AssertsFailedGets;

    private const DSN = 'nats://localhost:4222/orders/orders.created';

    private const BUDGET_MS = 5000;

    private const SHORT_BUDGET_MS = 50;

    /**
     * The request timeout of a test whose operation must end long before it: three times the 10 s after which the
     * scripted connection lets a held dial go on by itself (tests/Support/FaultInjectingNatsServer.php).
     */
    private const LONG_BUDGET_MS = 30_000;

    /** The request timeout of the test whose refused question has to reach its deadline. */
    private const DEADLINE_MS = 300;

    private const PULL_503 = 'JetStream pull request ended with status 503';

    private const CONSUMER_NOT_FOUND = '{"type":"io.nats.jetstream.api.v1.consumer_info_response","error":{"code":404,"err_code":10014,"description":"consumer not found"}}';

    private const CONSUMER_FOUND = '{"type":"io.nats.jetstream.api.v1.consumer_info_response","stream_name":"orders","name":"worker","num_pending":0,"num_ack_pending":0}';

    private const QUESTION = '$JS.API.CONSUMER.INFO.orders.worker';

    /**
     * The options of a test that moves the transport's clock by tens of seconds between pulls: no connection check
     * after ping_after_idle, which is not what such a test is about.
     */
    private const CLOCK_JUMPS = ['ping_after_idle' => 0];

    /**
     * A server going away is an empty batch: without `reconnect` the client has closed the connection with the server,
     * and the operation after the pull checks the connection first (here a dial, as the client is Closed). With
     * auto_setup nothing is provisioned on the server that is going away. Before #106 the 503 ended the worker, or,
     * with auto_setup, setup() ran against that server and failed.
     */
    #[DataProvider('autoSetupModes')]
    public function testA503FromAServerGoingAwayIsAnEmptyBatch(bool $autoSetup): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $client->expects(self::never())->method('statistics');
        $jetStream = $this->createMock(JetStreamContext::class);
        $client->method('jetStream')->willReturn($jetStream);
        $jetStream->expects(self::once())->method('fetchBatch')->willReturn(Future::error(new JetStreamException(self::PULL_503, 503)));
        // Made when called, so that the data set without auto_setup leaves no failed Future nobody awaits.
        $jetStream->expects(self::exactly($autoSetup ? 1 : 0))->method('getConsumer')->willReturnCallback(static fn (): Future => Future::error(self::consumerNotFound()));
        $jetStream->expects(self::exactly($autoSetup ? 1 : 0))->method('addStream')->willReturn(Future::complete());
        $jetStream->expects(self::exactly($autoSetup ? 1 : 0))->method('addConsumer')->willReturn(Future::complete(self::consumerInfo()));
        $this->diagnose($jetStream, [static function () use (&$state): NoRespondersCause {
            $state = ConnectionState::Closed;

            return NoRespondersCause::ServerGoingAway;
        }]);

        $transport = $this->transport($client, ['auto_setup' => $autoSetup]);

        self::assertSame([], iterator_to_array($transport->get()));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function autoSetupModes(): iterable
    {
        yield 'without auto_setup' => [false];
        yield 'with auto_setup' => [true];
    }

    /**
     * With `reconnect`, the operation after an empty batch from a server going away checks the connection first, as
     * after `409 Server Shutdown`, when the client has a connection to check; a recovery in flight is left to the
     * client.
     */
    #[DataProvider('connectionsAfterAServerGoingAway')]
    public function testTheOperationAfterAServerGoingAwayChecksTheConnectionTheClientHas(ConnectionState $stateAfter, int $reconnectsAfter, int $checks): void
    {
        $state = ConnectionState::Idle;
        $reconnects = 0;
        $client = $this->client($state);
        $client->method('statistics')->willReturnCallback(static function () use (&$reconnects): ConnectionStats {
            return new ConnectionStats(0, 0, 0, 0, $reconnects);
        });
        $client->expects(self::exactly($checks))->method('rtt')->willReturn(Future::complete(0.001));
        $jetStream = $this->createMock(JetStreamContext::class);
        $client->method('jetStream')->willReturn($jetStream);
        $jetStream->expects(self::exactly(2))->method('fetchBatch')->willReturnOnConsecutiveCalls(
            Future::error(new JetStreamException(self::PULL_503, 503)),
            Future::error(new JetStreamException('JetStream pull request ended with status 408: Request Timeout', 408)),
        );
        $this->diagnose($jetStream, [static function () use (&$state, &$reconnects, $stateAfter, $reconnectsAfter): NoRespondersCause {
            $state = $stateAfter;
            $reconnects = $reconnectsAfter;

            return NoRespondersCause::ServerGoingAway;
        }]);

        $transport = $this->transport($client, ['reconnect' => true]);

        self::assertSame([], iterator_to_array($transport->get()));
        self::assertSame([], iterator_to_array($transport->get()));
    }

    /**
     * @return iterable<string, array{ConnectionState, int, int}>
     */
    public static function connectionsAfterAServerGoingAway(): iterable
    {
        yield 'the client is recovering the connection: the next pull leaves the recovery to it' => [ConnectionState::Connecting, 0, 0];
        yield 'the client has replaced the connection: the next pull checks the new one' => [ConnectionState::Open, 1, 1];
        yield 'a lame duck server keeps the connection: the next pull checks it' => [ConnectionState::Open, 0, 1];
    }

    /**
     * An answer that the consumer or its stream is missing, or another JetStream error, comes from a server that stays,
     * and the 503 keeps its reading as a missing consumer: without auto_setup get() fails over it. An answer also
     * shows that the connection works, so the next operation does not check it first.
     */
    #[DataProvider('answers')]
    public function testA503KeepsItsReadingWhenTheServerAnswers(NoRespondersCause $answer): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $client->expects(self::never())->method('rtt');
        $jetStream = $this->createMock(JetStreamContext::class);
        $client->method('jetStream')->willReturn($jetStream);
        $pull = new JetStreamException(self::PULL_503, 503);
        $jetStream->expects(self::exactly(2))->method('fetchBatch')->willReturnOnConsecutiveCalls(
            Future::error($pull),
            Future::error(new JetStreamException('JetStream pull request ended with status 408: Request Timeout', 408)),
        );
        $this->diagnose($jetStream, [$answer]);

        $transport = $this->transport($client);

        self::assertGetFailedOver($pull, self::failureOf(static fn () => iterator_to_array($transport->get())));
        self::assertSame([], iterator_to_array($transport->get()));
    }

    /**
     * @return iterable<string, array{NoRespondersCause}>
     */
    public static function answers(): iterable
    {
        yield '404 consumer not found' => [NoRespondersCause::ConsumerNotFound];
        yield '404 stream not found' => [NoRespondersCause::StreamNotFound];
        yield 'another JetStream error' => [NoRespondersCause::JetStreamError];
    }

    /**
     * A question unanswered at first and then answered that way keeps the 503's reading as well: the server that
     * answered stays, and the consumer or its stream is missing. Without auto_setup the 503 propagates, and the next
     * operation does not check the connection, which the answer showed to work (#201).
     */
    #[DataProvider('answers')]
    public function testA503KeepsItsReadingWhenTheQuestionAskedAgainIsAnsweredWithoutTheConsumer(NoRespondersCause $answer): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $client->expects(self::never())->method('rtt');
        $jetStream = $this->createMock(JetStreamContext::class);
        $client->method('jetStream')->willReturn($jetStream);
        $pull = new JetStreamException(self::PULL_503, 503);
        $jetStream->expects(self::exactly(2))->method('fetchBatch')->willReturnOnConsecutiveCalls(
            Future::error($pull),
            Future::error(new JetStreamException('JetStream pull request ended with status 408: Request Timeout', 408)),
        );
        $this->diagnose($jetStream, [NoRespondersCause::NoAnswer, $answer]);

        $transport = $this->transport($client);

        self::assertGetFailedOver($pull, self::failureOf(static fn () => iterator_to_array($transport->get())));
        self::assertSame([], iterator_to_array($transport->get()));
    }

    /**
     * An answer with the consumer, to the first question or to the one asked again after the first went unanswered, is
     * an empty batch (#201): the consumer exists, and nothing served its pulls for a moment, as while its leader
     * changes in a cluster, where a question that arrives during the change is never answered and the next one reaches
     * the new leader. With auto_setup nothing is provisioned again: the consumer is looked up, and the stream and the
     * consumer made, for the first setup only. The answer shows that the connection works, so the next pull does not
     * check it first. Before #201 either answer kept the 503's reading, and a crash of the server that led a worker's
     * consumer ended the worker after request_timeout, with `reconnect: true` too.
     *
     * @param list<NoRespondersCause> $causes
     */
    #[DataProvider('questionsThatFindTheConsumer')]
    public function testA503WhoseQuestionFindsTheConsumerIsAnEmptyBatch(array $causes, bool $autoSetup): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $client->expects(self::never())->method('rtt');
        $jetStream = $this->createMock(JetStreamContext::class);
        $client->method('jetStream')->willReturn($jetStream);
        $jetStream->expects(self::exactly(2))->method('fetchBatch')->willReturnOnConsecutiveCalls(
            Future::error(new JetStreamException(self::PULL_503, 503)),
            Future::error(new JetStreamException('JetStream pull request ended with status 408: Request Timeout', 408)),
        );
        // Made when called, so that the data sets without auto_setup leave no failed Future nobody awaits.
        $jetStream->expects(self::exactly($autoSetup ? 1 : 0))->method('getConsumer')->willReturnCallback(static fn (): Future => Future::error(self::consumerNotFound()));
        $jetStream->expects(self::exactly($autoSetup ? 1 : 0))->method('addStream')->willReturn(Future::complete());
        $jetStream->expects(self::exactly($autoSetup ? 1 : 0))->method('addConsumer')->willReturn(Future::complete(self::consumerInfo()));
        $this->diagnose($jetStream, $causes);

        $transport = $this->transport($client, ['auto_setup' => $autoSetup]);

        self::assertSame([], iterator_to_array($transport->get()));
        self::assertSame([], iterator_to_array($transport->get()));
    }

    /**
     * @return iterable<string, array{list<NoRespondersCause>, bool}>
     */
    public static function questionsThatFindTheConsumer(): iterable
    {
        foreach (['without auto_setup' => false, 'with auto_setup' => true] as $mode => $autoSetup) {
            yield 'the first question, ' . $mode => [[NoRespondersCause::ConsumerFound], $autoSetup];
            yield 'the question asked again, ' . $mode => [[NoRespondersCause::NoAnswer, NoRespondersCause::ConsumerFound], $autoSetup];
        }
    }

    /**
     * No answer on a connection that stays, as for a user the server lets pull but not ask for consumer info, and none
     * to the question asked once more either, keeps the 503's reading: an empty batch would hide a missing consumer
     * behind a worker that never stops polling. The question is asked twice, not more (#201), and the operation after
     * it checks the connection first, as after any operation that failed on it.
     */
    #[DataProvider('reconnectModes')]
    public function testA503KeepsItsReadingWhenNothingAnswersTwiceOnAConnectionThatStays(bool $reconnect): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $client->method('statistics')->willReturn(new ConnectionStats(0, 0, 0, 0, 0));
        $client->expects(self::once())->method('rtt')->willReturn(Future::complete(0.001));
        $jetStream = $this->createMock(JetStreamContext::class);
        $client->method('jetStream')->willReturn($jetStream);
        $pull = new JetStreamException(self::PULL_503, 503);
        $jetStream->expects(self::exactly(2))->method('fetchBatch')->willReturnOnConsecutiveCalls(
            Future::error($pull),
            Future::error(new JetStreamException('JetStream pull request ended with status 408: Request Timeout', 408)),
        );
        $this->diagnose($jetStream, [NoRespondersCause::NoAnswer, NoRespondersCause::NoAnswer]);

        $transport = $this->transport($client, ['reconnect' => $reconnect]);

        self::assertGetFailedOver($pull, self::failureOf(static fn () => iterator_to_array($transport->get())));
        self::assertSame([], iterator_to_array($transport->get()));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function reconnectModes(): iterable
    {
        yield 'without reconnect' => [false];
        yield 'with reconnect' => [true];
    }

    /**
     * Only a 503 calls for the diagnosis: a pull that found no messages, one whose consumer was deleted while it
     * waited and any other status keep their readings, and nothing asks for the consumer.
     */
    #[DataProvider('otherStatuses')]
    public function testOnlyA503AsksWhyThePullGotNoResponders(JetStreamException $pull, bool $empty): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $jetStream = $this->createMock(JetStreamContext::class);
        $client->method('jetStream')->willReturn($jetStream);
        $jetStream->expects(self::once())->method('fetchBatch')->willReturn(Future::error($pull));
        $jetStream->expects(self::never())->method('diagnoseNoResponders');

        $transport = $this->transport($client);

        if ($empty) {
            self::assertSame([], iterator_to_array($transport->get()));
        } else {
            self::assertGetFailedOver($pull, self::failureOf(static fn () => iterator_to_array($transport->get())));
        }
    }

    /**
     * @return iterable<string, array{JetStreamException, bool}>
     */
    public static function otherStatuses(): iterable
    {
        yield '404 no messages' => [new JetStreamException('JetStream pull request ended with status 404: No Messages', 404), true];
        yield '409 consumer deleted' => [new JetStreamException('JetStream pull request ended with status 409: Consumer Deleted', 409), false];
        yield '500' => [new JetStreamException('backend unavailable', 500), false];
    }

    /**
     * With auto_setup, the pull after provisioning again gets the same reading: its 503 from a server going away is an
     * empty batch, as on the first pull.
     */
    public function testA503OfThePullAfterProvisioningAgainFromAServerGoingAwayIsAnEmptyBatch(): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $jetStream = $this->createMock(JetStreamContext::class);
        $client->method('jetStream')->willReturn($jetStream);
        $jetStream->expects(self::exactly(2))->method('fetchBatch')->willReturnCallback(static fn (): Future => Future::error(new JetStreamException(self::PULL_503, 503)));
        // setup() on first use, and again after the first pull's 503: the consumer is missing each time.
        $jetStream->expects(self::exactly(2))->method('getConsumer')->willReturnCallback(static fn (): Future => Future::error(self::consumerNotFound()));
        $jetStream->expects(self::exactly(2))->method('addStream')->willReturn(Future::complete());
        $jetStream->expects(self::exactly(2))->method('addConsumer')->willReturn(Future::complete(self::consumerInfo()));
        $this->diagnose($jetStream, [
            NoRespondersCause::ConsumerNotFound,
            static function () use (&$state): NoRespondersCause {
                $state = ConnectionState::Closed;

                return NoRespondersCause::ServerGoingAway;
            },
        ]);

        $transport = $this->transport($client, ['auto_setup' => true]);

        self::assertSame([], iterator_to_array($transport->get()));
    }

    /**
     * With auto_setup, the pull after provisioning again gets the same reading when its 503's question finds the
     * consumer, the first question or the one asked again after the first went unanswered: an empty batch, as on the
     * first pull, and nothing is provisioned a third time (#201). The answer shows that the connection works, so the next
     * pull does not check it first. Before #201 the retry's 503 propagated.
     *
     * @param list<NoRespondersCause> $retryCauses
     */
    #[DataProvider('retryQuestionsThatFindTheConsumer')]
    public function testA503OfThePullAfterProvisioningAgainWhoseQuestionFindsTheConsumerIsAnEmptyBatch(array $retryCauses): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $client->expects(self::never())->method('rtt');
        $jetStream = $this->createMock(JetStreamContext::class);
        $client->method('jetStream')->willReturn($jetStream);
        $pulls = [
            new JetStreamException(self::PULL_503, 503),
            new JetStreamException(self::PULL_503, 503),
            new JetStreamException('JetStream pull request ended with status 408: Request Timeout', 408),
        ];
        // Each failed Future made when called, so that a run that stops early leaves none that nobody awaits.
        $jetStream->expects(self::exactly(3))->method('fetchBatch')->willReturnCallback(static function () use (&$pulls): Future {
            $pull = array_shift($pulls);
            self::assertNotNull($pull);

            return Future::error($pull);
        });
        // setup() on first use, and again after the first pull's 503: the consumer is missing each time.
        $jetStream->expects(self::exactly(2))->method('getConsumer')->willReturnCallback(static fn (): Future => Future::error(self::consumerNotFound()));
        $jetStream->expects(self::exactly(2))->method('addStream')->willReturn(Future::complete());
        $jetStream->expects(self::exactly(2))->method('addConsumer')->willReturn(Future::complete(self::consumerInfo()));
        $this->diagnose($jetStream, [NoRespondersCause::ConsumerNotFound, ...$retryCauses]);

        $transport = $this->transport($client, ['auto_setup' => true]);

        self::assertSame([], iterator_to_array($transport->get()));
        self::assertSame([], iterator_to_array($transport->get()));
    }

    /**
     * @return iterable<string, array{list<NoRespondersCause>}>
     */
    public static function retryQuestionsThatFindTheConsumer(): iterable
    {
        yield 'the first question' => [[NoRespondersCause::ConsumerFound]];
        yield 'the question asked again' => [[NoRespondersCause::NoAnswer, NoRespondersCause::ConsumerFound]];
    }

    /**
     * Pulls whose 503 finds the consumer, one get() after another, as for an account that imports consumer info but
     * not the pull subject (#216): each is an empty batch, with one warning at the first, until the run has lasted
     * three times request_timeout, the client's, which its question waits for. The pull that finds it so throws a
     * TransportException that names the pull subject nothing serves, with the 503 as its previous exception. Before
     * #216 such a worker polled for ever without a word. The clock moves in whole seconds, each several seconds from
     * the bound.
     *
     * @param list<int> $emptyAt
     */
    #[DataProvider('runsOfPullsThatFindTheConsumer')]
    public function testPullsWhoseQuestionFindsTheConsumerStopTheWorkerOnceTheyLastThreeTimesTheRequestTimeout(int $requestTimeoutMs, array $emptyAt, int $throwsAt): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state, $requestTimeoutMs);
        $jetStream = $this->jetStream($client);
        $client->method('jetStream')->willReturn($jetStream);
        $jetStream->expects(self::exactly(count($emptyAt) + 1))->method('fetchBatch')->willReturnCallback(static fn (): Future => Future::error(new JetStreamException(self::PULL_503, 503)));
        $this->diagnose($jetStream, array_fill(0, count($emptyAt) + 1, NoRespondersCause::ConsumerFound));
        $logger = new RecordingLogger();
        $transport = $this->transport($client, self::CLOCK_JUMPS, $logger);

        self::emptyAt($transport, $emptyAt);
        $failure = self::failureAt($transport, $throwsAt);

        $bound = 3 * $requestTimeoutMs / 1000;
        self::assertInstanceOf(TransportException::class, $failure);
        self::assertStringContainsString('stream "orders", consumer "worker"', $failure->getMessage());
        self::assertStringContainsString('"$JS.API.CONSUMER.MSG.NEXT.orders.worker"', $failure->getMessage());
        self::assertStringContainsString('consumer info finds the consumer', $failure->getMessage());
        self::assertStringContainsString('import or export of that subject, or a subject mapping', $failure->getMessage());
        self::assertSame(1, preg_match('/: for (\d+\.\d) s every pull/', $failure->getMessage(), $lasted));
        self::assertGreaterThanOrEqual($throwsAt, (float) $lasted[1], 'the run is measured from its first pull');
        self::assertLessThan($throwsAt + 5, (float) $lasted[1], 'the run is measured from its first pull');
        $previous = $failure->getPrevious();
        self::assertInstanceOf(JetStreamException::class, $previous);
        self::assertSame(503, $previous->getCode());
        self::assertSame(self::PULL_503, $previous->getMessage());
        $warnings = self::runWarnings($logger);
        self::assertCount(1, $warnings, 'one warning for the run, at its first pull');
        self::assertStringContainsString('stream "orders", consumer "worker"', $warnings[0]);
        self::assertStringContainsString(sprintf('the worker stops if it lasts %d s.', $bound), $warnings[0]);
    }

    /**
     * @return iterable<string, array{int, list<int>, int}>
     */
    public static function runsOfPullsThatFindTheConsumer(): iterable
    {
        yield 'request_timeout 10 s: stops at 30 s' => [10_000, [0, 5, 10, 15, 20, 25], 35];
        yield 'request_timeout 4 s: stops at 12 s' => [4_000, [0, 3, 6, 9], 15];
        yield 'request_timeout 20 s: stops at 60 s' => [20_000, [0, 15, 30, 45, 55], 65];
    }

    /**
     * A get() whose pull ends any other way than with a 503 that finds the consumer ends the run: the next such pull
     * starts a new one, with a warning of its own, and is far from the bound again (#216). Here a run begins at 0 s,
     * the pull at 5 s ends otherwise, and the pulls at 40 s and 41 s, long past the bound of the first run, are empty.
     */
    #[DataProvider('pullsThatEndOtherwise')]
    public function testAPullThatEndsOtherwiseEndsTheRunOfPullsWhoseQuestionFindsTheConsumer(\Closure $otherPull, int $delivered): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $jetStream = $this->jetStream($client);
        $client->method('jetStream')->willReturn($jetStream);
        $pulls = [
            static fn (): Future => Future::error(new JetStreamException(self::PULL_503, 503)),
            $otherPull,
            static fn (): Future => Future::error(new JetStreamException(self::PULL_503, 503)),
            static fn (): Future => Future::error(new JetStreamException(self::PULL_503, 503)),
        ];
        $jetStream->expects(self::exactly(4))->method('fetchBatch')->willReturnCallback(static function () use (&$pulls): Future {
            $pull = array_shift($pulls);
            self::assertNotNull($pull);

            return $pull();
        });
        $this->diagnose($jetStream, array_fill(0, 3, NoRespondersCause::ConsumerFound));
        $logger = new RecordingLogger();
        $transport = $this->transport($client, self::CLOCK_JUMPS, $logger);

        self::emptyAt($transport, [0]);
        $transport->clockOffset = 5.0;
        self::assertCount($delivered, iterator_to_array($transport->get()));
        self::emptyAt($transport, [40, 41]);

        self::assertCount(2, self::runWarnings($logger), 'a warning for each run');
    }

    /**
     * @return iterable<string, array{\Closure(): Future<list<NatsMessage>>, int}>
     */
    public static function pullsThatEndOtherwise(): iterable
    {
        yield '408' => [static fn (): Future => Future::error(new JetStreamException('JetStream pull request ended with status 408: Request Timeout', 408)), 0];
        yield '409 Leadership Change' => [static fn (): Future => Future::error(new JetStreamException('JetStream pull request ended with status 409: Leadership Change', 409)), 0];
        yield 'a pull that delivers' => [static fn (): Future => Future::complete([new NatsMessage(
            subject: 'orders.created',
            sid: 1,
            replyTo: '$JS.ACK.orders.worker.1.1.1.0.0',
            payload: (new PhpSerializer())->encode(new Envelope(new \stdClass()))['body'],
        )]), 1];
    }

    /**
     * With auto_setup, the pull after provisioning again counts toward the run as well: in each get() the first 503's
     * question finds no consumer, the consumer is provisioned again, and the next pull's 503 finds it (#216).
     */
    public function testThePullAfterProvisioningAgainCountsTowardTheRunOfPullsWhoseQuestionFindsTheConsumer(): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $jetStream = $this->jetStream($client);
        $client->method('jetStream')->willReturn($jetStream);
        $jetStream->expects(self::exactly(4))->method('fetchBatch')->willReturnCallback(static fn (): Future => Future::error(new JetStreamException(self::PULL_503, 503)));
        // setup() on first use, and again after the first pull's 503 of each get(): the consumer is missing each time.
        $jetStream->expects(self::exactly(3))->method('getConsumer')->willReturnCallback(static fn (): Future => Future::error(self::consumerNotFound()));
        $jetStream->expects(self::exactly(3))->method('addStream')->willReturn(Future::complete());
        $jetStream->expects(self::exactly(3))->method('addConsumer')->willReturn(Future::complete(self::consumerInfo()));
        $this->diagnose($jetStream, [
            NoRespondersCause::ConsumerNotFound,
            NoRespondersCause::ConsumerFound,
            NoRespondersCause::ConsumerNotFound,
            NoRespondersCause::ConsumerFound,
        ]);
        $transport = $this->transport($client, ['auto_setup' => true] + self::CLOCK_JUMPS);

        self::emptyAt($transport, [0]);
        $failure = self::failureAt($transport, 35);

        self::assertInstanceOf(TransportException::class, $failure);
        self::assertStringContainsString('"$JS.API.CONSUMER.MSG.NEXT.orders.worker"', $failure->getMessage());
    }

    /**
     * The subject the TransportException names is the one the context sends its pulls to: under a JetStream domain or
     * an API prefix, the domain's or the prefix's (#216).
     *
     * @param array<string, string> $options
     */
    #[DataProvider('apiSubjects')]
    public function testTheRunOfPullsWhoseQuestionFindsTheConsumerNamesThePullSubjectOfTheContext(array $options, ?string $domain, ?string $apiPrefix, string $subject): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $jetStream = $this->jetStream($client, $domain, $apiPrefix);
        $client->method('jetStream')->willReturn($jetStream);
        $jetStream->expects(self::exactly(2))->method('fetchBatch')->willReturnCallback(static fn (): Future => Future::error(new JetStreamException(self::PULL_503, 503)));
        $this->diagnose($jetStream, [NoRespondersCause::ConsumerFound, NoRespondersCause::ConsumerFound]);
        $transport = $this->transport($client, $options + self::CLOCK_JUMPS);

        self::emptyAt($transport, [0]);
        $failure = self::failureAt($transport, 35);

        self::assertInstanceOf(TransportException::class, $failure);
        self::assertStringContainsString('"' . $subject . '"', $failure->getMessage());
    }

    /**
     * @return iterable<string, array{array<string, string>, string|null, string|null, string}>
     */
    public static function apiSubjects(): iterable
    {
        yield 'jetstream_domain' => [['jetstream_domain' => 'hub'], 'hub', null, '$JS.hub.API.CONSUMER.MSG.NEXT.orders.worker'];
        yield 'jetstream_api_prefix' => [['jetstream_api_prefix' => 'JS.origin.API'], null, 'JS.origin.API', 'JS.origin.API.CONSUMER.MSG.NEXT.orders.worker'];
    }

    /**
     * A transport without a logger stops the run all the same: the warning is left out, nothing else (#216).
     */
    public function testWithoutALoggerTheRunOfPullsWhoseQuestionFindsTheConsumerStillStopsTheWorker(): void
    {
        $state = ConnectionState::Idle;
        $client = $this->client($state);
        $jetStream = $this->jetStream($client);
        $client->method('jetStream')->willReturn($jetStream);
        $jetStream->expects(self::exactly(2))->method('fetchBatch')->willReturnCallback(static fn (): Future => Future::error(new JetStreamException(self::PULL_503, 503)));
        $this->diagnose($jetStream, [NoRespondersCause::ConsumerFound, NoRespondersCause::ConsumerFound]);
        $transport = $this->transport($client, self::CLOCK_JUMPS);

        self::emptyAt($transport, [0]);
        $failure = self::failureAt($transport, 35);

        self::assertInstanceOf(TransportException::class, $failure);
        self::assertStringContainsString('"$JS.API.CONSUMER.MSG.NEXT.orders.worker"', $failure->getMessage());
    }

    /**
     * The real client without `reconnect`, over a connection the server closes right after the question went out, as a
     * server that stops gracefully closes it: the pull is an empty batch, and the next one dials a new connection and
     * pulls there. Fails before #106 with the 503.
     */
    public function testWithTheRealClientAPullOnAStoppingServerIsAnEmptyBatchAndTheNextOneDialsAgain(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport] = self::transportOver($faults, reconnect: false);

        try {
            self::assertSame([], iterator_to_array($transport->get()));

            $server->pullsFindNoResponder = true;
            $faults->dropConnectionAfterNextWriteContaining(self::QUESTION);
            $duringTheStop = iterator_to_array($transport->get());

            $server->pullsFindNoResponder = false;
            $afterIt = iterator_to_array($transport->get());
        } finally {
            $transport->close();
        }

        self::assertSame([], $duringTheStop);
        self::assertSame([], $afterIt);
        self::assertStringContainsString(self::QUESTION, implode('', $faults->lostWrites()), 'the client asked for the consumer');
        self::assertSame(2, $server->sessions(), 'the pull after the stop went out on a new connection');
        self::assertSame(['PULL _INBOX.JS.FETCH'], array_values(array_filter($server->received(session: 1), static fn (string $line): bool => str_starts_with($line, 'PULL'))));
    }

    /**
     * The real client with `reconnect`: it recovers the connection on its own, and would keep the question waiting
     * across the reconnect, up to request_timeout, which is BUDGET_MS here. Its diagnosis ends once it is recovering or
     * has recovered, long before that: the pull is an empty batch, and the next one goes out on the recovered
     * connection.
     */
    public function testWithTheRealClientAndReconnectAPullOnAStoppingServerIsAnEmptyBatchWithoutWaitingForTheRequestTimeout(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults, reconnect: true);

        try {
            self::assertSame([], iterator_to_array($transport->get()));

            $server->pullsFindNoResponder = true;
            $faults->dropConnectionAfterNextWriteContaining(self::QUESTION);
            $start = hrtime(true);
            $duringTheStop = iterator_to_array($transport->get());
            $elapsed = (hrtime(true) - $start) / 1e9;

            $server->pullsFindNoResponder = false;
            $afterIt = iterator_to_array($transport->get());
        } finally {
            $transport->close();
        }

        self::assertSame([], $duringTheStop);
        self::assertSame([], $afterIt);
        self::assertLessThan(self::BUDGET_MS / 2000, $elapsed, sprintf('the pull waited %.3f s for the unanswered question', $elapsed));
        self::assertSame(1, $client->statistics()->reconnects);
        self::assertSame(2, $server->sessions());
        self::assertSame(['PULL _INBOX.JS.FETCH'], array_values(array_filter($server->received(session: 1), static fn (string $line): bool => str_starts_with($line, 'PULL'))));
    }

    /**
     * The real client, with and without `reconnect`, against a server in lame duck mode: it has stopped JetStream,
     * leaves the question unanswered, says it is going away (an INFO with `ldm`) and keeps the connection open for its
     * grace period. The pull is an empty batch long before request_timeout (BUDGET_MS here), and so is the next pull,
     * which asks nothing, as the client already knows; the connection stays and is checked before the next pull. With
     * client 2.28 the question waited for request_timeout on a connection that stays and the 503 then propagated, and
     * before #106 the 503 propagated at once.
     */
    #[DataProvider('reconnectModes')]
    public function testWithTheRealClientAPullOnAServerInLameDuckModeIsAnEmptyBatchWhileTheConnectionStays(bool $reconnect): void
    {
        $server = self::server();
        [$transport, $client] = self::transportOver(new FaultInjectingNatsServer($server), reconnect: $reconnect);

        try {
            self::assertSame([], iterator_to_array($transport->get()));

            $server->pullsFindNoResponder = true;
            $server->lameDuckOnConsumerInfo = true;
            $start = hrtime(true);
            $first = iterator_to_array($transport->get());
            $elapsed = (hrtime(true) - $start) / 1e9;
            $second = iterator_to_array($transport->get());
        } finally {
            $transport->close();
        }

        self::assertSame([], $first);
        self::assertSame([], $second);
        self::assertLessThan(self::BUDGET_MS / 2000, $elapsed, sprintf('the pull waited %.3f s for the unanswered question', $elapsed));
        self::assertTrue($client->serverInfo()?->lameDuckMode);
        self::assertSame(1, $server->sessions(), 'the connection stayed');
        self::assertSame(1, $client->rtts, 'the pull after the first checked the connection first');
        $questions = array_filter($server->received(), static fn (string $line): bool => $line === 'PUBLISH ' . self::QUESTION);
        self::assertCount(1, $questions, 'the second pull asked nothing');
    }

    /**
     * The real client against a server that stays, with the consumer missing: the question gets 404 and the 503
     * propagates, as before #106.
     */
    public function testWithTheRealClientA503FromAServerThatAnswersTheQuestionPropagates(): void
    {
        $server = self::server();
        $server->pullsFindNoResponder = true;
        $server->consumerInfoReply = self::CONSUMER_NOT_FOUND;
        [$transport] = self::transportOver(new FaultInjectingNatsServer($server), reconnect: false);

        try {
            $failure = self::failureOf(static fn () => iterator_to_array($transport->get()));
        } finally {
            $transport->close();
        }

        $pull = $failure->getPrevious();
        self::assertInstanceOf(JetStreamException::class, $pull);
        self::assertSame(503, $pull->getCode());
        self::assertSame(self::PULL_503, $pull->getMessage());
        self::assertGetFailedOver($pull, $failure);
        self::assertSame(['PULL _INBOX.JS.FETCH', 'PUBLISH ' . self::QUESTION], array_values(array_filter(
            $server->received(),
            static fn (string $line): bool => str_starts_with($line, 'PULL') || str_starts_with($line, 'PUBLISH'),
        )));
        self::assertSame(1, $server->sessions());
    }

    /**
     * The real client against a server that leaves the question unanswered and keeps the connection: the 503
     * propagates once the client's request, and the one asked again, have timed out, and the next operation checks the
     * connection first.
     */
    public function testWithTheRealClientA503WhoseQuestionGoesUnansweredOnAConnectionThatStaysPropagates(): void
    {
        $server = self::server();
        $server->pullsFindNoResponder = true;
        [$transport, $client] = self::transportOver(new FaultInjectingNatsServer($server), reconnect: false);

        try {
            $client->requestBudgetMs = self::SHORT_BUDGET_MS;
            try {
                $failure = self::failureOf(static fn () => iterator_to_array($transport->get()));
            } finally {
                $client->requestBudgetMs = null;
            }

            $server->pullsFindNoResponder = false;
            $transport->send(new Envelope(new \stdClass()));
        } finally {
            $transport->close();
        }

        self::assertSame(self::PULL_503, $failure->getMessage());
        self::assertSame(1, $client->rtts, 'the send after it checked the connection first');
        self::assertSame(1, $server->sessions());
    }

    /**
     * The real client against a server that leaves the first question unanswered and answers the next one with the
     * consumer, as while the consumer's leader changes in a cluster: a question that arrives during the change is never
     * answered, and the next one reaches the new leader (#201). The first question runs out of a short budget
     * (SHORT_BUDGET_MS), the one asked again gets all the time it could need. The pull is an empty batch, and so is the
     * next one, once pulls are served again. The question goes out twice, on the one session. Before #201 the 503
     * propagated once the first question had timed out.
     */
    #[DataProvider('reconnectModes')]
    public function testWithTheRealClientA503WhoseQuestionAskedAgainFindsTheConsumerIsAnEmptyBatch(bool $reconnect): void
    {
        $server = self::server();
        [$transport, $client] = self::transportOver(new FaultInjectingNatsServer($server), reconnect: $reconnect);

        try {
            self::assertSame([], iterator_to_array($transport->get()));

            $server->pullsFindNoResponder = true;
            $server->consumerInfoReply = self::CONSUMER_FOUND;
            $server->unansweredConsumerInfoQuestions = 1;
            $client->nextRequestBudgetsMs = [self::SHORT_BUDGET_MS];
            $start = hrtime(true);
            $duringTheChange = iterator_to_array($transport->get());
            $elapsed = (hrtime(true) - $start) / 1e9;

            $server->pullsFindNoResponder = false;
            $afterIt = iterator_to_array($transport->get());
        } finally {
            $transport->close();
        }

        self::assertSame([], $duringTheChange);
        self::assertSame([], $afterIt);
        self::assertLessThan(self::BUDGET_MS / 2000, $elapsed, sprintf('the pull waited %.3f s: the first question did not get the short budget', $elapsed));
        $questions = array_filter($server->received(), static fn (string $line): bool => $line === 'PUBLISH ' . self::QUESTION);
        self::assertCount(2, $questions, 'the question was asked once more');
        self::assertSame(1, $server->sessions());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function serversGoingAwayAfterTheRefusal(): iterable
    {
        yield 'the server closes the connection' => [SubscriptionLimitNatsServer::CLOSE, 0];
        yield 'lame duck mode, with another server to move to' => [SubscriptionLimitNatsServer::LAME_DUCK_TO_ANOTHER_SERVER, 1];
    }

    /**
     * The real client with `reconnect`, and a user who may pull but not ask for consumer info (#131): after the pull's
     * 503 the server refuses the question at once, and the client watches the connection for the rest of the
     * question's time. On the watch's next read the server closes the connection, or announces lame duck mode naming
     * another server and then closes the connection at the client's next read of that session, as nats-server closes
     * it at the end of its grace period; either way the client reconnects, and the dial of the next server is held.
     * The pull is an empty batch while that dial is held, the client Connecting, long before request_timeout
     * (LONG_BUDGET_MS). Once the test lets the dial go on, the next pull delivers a message, and the transport
     * acknowledges it. The lame duck case also asserts one `LameDuck` connection event; the close case asserts none.
     *
     * Fails with client 2.30.0, whose diagnosis returned only once the reconnect was over: get() waited for the dial,
     * here until the scripted connection let it go after 10 s, and a worker inside it did not react to
     * messenger:stop-workers or a SIGTERM. A diagnosis that waited for the question's deadline would fail it too.
     */
    #[DataProvider('serversGoingAwayAfterTheRefusal')]
    public function testWithTheRealClientAndReconnectARefusedQuestionOnAServerGoingAwayIsAnEmptyBatchWhileTheNextDialIsHeld(string $goingAway, int $lameDucks): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        $events = [];
        [$transport, $client] = self::transportOver(
            $faults,
            reconnect: true,
            requestTimeoutMs: self::LONG_BUDGET_MS,
            connectionListener: function (ConnectionEvent $event) use (&$events): void {
                $events[] = $event;
            },
        );

        try {
            self::assertSame([], iterator_to_array($transport->get()));

            $server->pullsFindNoResponder = true;
            $server->refuseConsumerInfo = true;
            $server->afterTheRefusal = $goingAway;
            $faults->holdNextDialUntilReleased();
            $duringTheOutage = iterator_to_array($transport->get());
            $stateThen = $client->state();

            $server->pullsFindNoResponder = false;
            $server->refuseConsumerInfo = false;
            $faults->releaseHeldDial();
            $transport->send(new Envelope(new \stdClass()));
            $delivered = iterator_to_array($transport->get());
            foreach ($delivered as $envelope) {
                $transport->ack($envelope);
            }
        } finally {
            $transport->close();
        }

        self::assertSame([], $duringTheOutage);
        self::assertSame(ConnectionState::Connecting, $stateThen, 'get() returned while the dial of the next server was held');
        self::assertCount(1, $delivered, 'the pull after the reconnect delivered the message');
        self::assertCount(1, $server->acks(), 'the transport acknowledged it');
        self::assertSame(2, $server->sessions());
        self::assertSame(1, $client->statistics()->reconnects);
        $questions = array_filter($server->received(), static fn (string $line): bool => $line === 'PUBLISH ' . self::QUESTION);
        self::assertCount(1, $questions, 'the question was asked once, on the connection the pull came on');
        $lameDuckEvents = array_filter($events, static fn (ConnectionEvent $event): bool => $event === ConnectionEvent::LameDuck);
        self::assertCount($lameDucks, $lameDuckEvents, 'the notice reached the client only when the server sent one');
    }

    /**
     * The control of the test above: the same refused question on a connection that stays. The client watches the
     * connection until the question's own deadline (request_timeout, DEADLINE_MS here), the transport asks once more
     * and the client watches it until that question's deadline too (#201), and the 503 then propagates, as for a
     * missing consumer: the refusal alone does not make an empty batch. No dial is made.
     */
    #[DataProvider('reconnectModes')]
    public function testWithTheRealClientARefusedQuestionOnAConnectionThatStaysReachesItsDeadlineAndThe503Propagates(bool $reconnect): void
    {
        $server = self::server();
        $server->pullsFindNoResponder = true;
        $server->refuseConsumerInfo = true;
        $faults = new FaultInjectingNatsServer($server);
        [$transport] = self::transportOver($faults, reconnect: $reconnect, requestTimeoutMs: self::DEADLINE_MS);

        try {
            $start = hrtime(true);
            $failure = self::failureOf(static fn () => iterator_to_array($transport->get()));
            $elapsed = (hrtime(true) - $start) / 1e9;
        } finally {
            $transport->close();
        }

        $pull = $failure->getPrevious();
        self::assertInstanceOf(JetStreamException::class, $pull);
        self::assertSame(503, $pull->getCode());
        self::assertSame(self::PULL_503, $pull->getMessage());
        self::assertGetFailedOver($pull, $failure);
        self::assertGreaterThanOrEqual(2 * self::DEADLINE_MS / 1000 * 0.9, $elapsed, sprintf('the pull ended after %.3f s, before the deadline of the question asked again', $elapsed));
        $questions = array_filter($server->received(), static fn (string $line): bool => $line === 'PUBLISH ' . self::QUESTION);
        self::assertCount(2, $questions, 'the question was asked once more');
        self::assertSame(1, $server->sessions());
        self::assertSame(1, $faults->dialAttempts);
    }

    /**
     * How often one test may read the client's state: the transport looks at it a few times in each of these tests, and
     * a loop that never ends then fails within moments instead of hanging.
     */
    private const MAX_STATE_READS = 100;

    /**
     * A client double whose state() reads $state, whose connect() opens it, once (none of these tests dials again), and
     * whose options() have the given request_timeout, which the run of pulls that find the consumer is bounded by.
     *
     * @return NatsClient&MockObject
     */
    private function client(ConnectionState &$state, int $requestTimeoutMs = 10_000): NatsClient
    {
        $reads = 0;
        $client = $this->createMock(NatsClient::class);
        $client->method('options')->willReturn(new NatsOptions(requestTimeoutMs: $requestTimeoutMs));
        $client->method('state')->willReturnCallback(static function () use (&$state, &$reads): ConnectionState {
            if (++$reads > self::MAX_STATE_READS) {
                throw new \LogicException(sprintf('state() read more than %d times: a loop that never ends.', self::MAX_STATE_READS));
            }

            return $state;
        });
        $client->expects(self::once())->method('connect')->willReturnCallback(static function () use (&$state): Future {
            $state = ConnectionState::Open;

            return Future::complete();
        });

        return $client;
    }

    /**
     * Each diagnoseNoResponders() call, for the transport's stream and consumer and without a timeout of its own (so the
     * client's request_timeout), takes the next cause: a cause, or a closure that returns one.
     *
     * @param list<NoRespondersCause|\Closure(): NoRespondersCause> $causes
     */
    private function diagnose(JetStreamContext&MockObject $jetStream, array $causes): void
    {
        $jetStream->expects(self::exactly(count($causes)))->method('diagnoseNoResponders')->with('orders', 'worker', null)->willReturnCallback(
            static function () use (&$causes): Future {
                $cause = array_shift($causes);
                self::assertNotNull($cause);

                return Future::complete($cause instanceof \Closure ? $cause() : $cause);
            },
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function transport(NatsClient $client, array $options = [], ?LoggerInterface $logger = null): ClientInjectedNatsTransport
    {
        $transport = new ClientInjectedNatsTransport(self::DSN, ['consumer' => 'worker'] + $options, new PhpSerializer(), $logger);
        $transport->setClient($client);

        return $transport;
    }

    /**
     * A double of the JetStream context for the given domain or API prefix that answers apiSubject() as the real one
     * does: every other method is doubled, as by createMock(), whose apiSubject() returns ''.
     *
     * @return JetStreamContext&MockObject
     */
    private function jetStream(NatsClient $client, ?string $domain = null, ?string $apiPrefix = null): JetStreamContext
    {
        $doubled = [];
        foreach ((new \ReflectionClass(JetStreamContext::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isStatic() && !$method->isConstructor() && $method->getName() !== 'apiSubject') {
                $doubled[] = $method->getName();
            }
        }

        return $this->getMockBuilder(JetStreamContext::class)
            ->setConstructorArgs([$client, 3, 250, $domain, $apiPrefix])
            ->onlyMethods($doubled)
            ->getMock();
    }

    /**
     * Calls get() at each of the moments, in seconds on the transport's clock, asserting that each is an empty batch.
     *
     * @param list<int> $moments
     */
    private static function emptyAt(ClientInjectedNatsTransport $transport, array $moments): void
    {
        foreach ($moments as $at) {
            $transport->clockOffset = (float) $at;
            self::assertSame([], iterator_to_array($transport->get()), sprintf('get() at %d s', $at));
        }
    }

    /**
     * Calls get() at the moment, in seconds on the transport's clock, and returns what it threw.
     */
    private static function failureAt(ClientInjectedNatsTransport $transport, int $at): \Throwable
    {
        $transport->clockOffset = (float) $at;

        return self::failureOf(static fn () => iterator_to_array($transport->get()));
    }

    /**
     * The warnings logged about a run of pulls whose 503 finds the consumer.
     *
     * @return list<string>
     */
    private static function runWarnings(RecordingLogger $logger): array
    {
        return array_values(array_filter(
            $logger->messagesAt('warning'),
            static fn (string $message): bool => str_contains($message, 'got no responders (503)'),
        ));
    }

    private static function server(): SubscriptionLimitNatsServer
    {
        return new SubscriptionLimitNatsServer('orders', 'orders.created', 'worker');
    }

    /**
     * @return array{ClientInjectedNatsTransport, RttCountingNatsClient}
     */
    private static function transportOver(FaultInjectingNatsServer $connection, bool $reconnect, int $requestTimeoutMs = self::BUDGET_MS, ?\Closure $connectionListener = null): array
    {
        $client = new RttCountingNatsClient(new NatsOptions(
            connectTimeoutMs: self::BUDGET_MS,
            requestTimeoutMs: $requestTimeoutMs,
            reconnectEnabled: $reconnect,
            maxReconnectAttempts: 3,
            reconnectDelayMs: 1,
            reconnectMaxDelayMs: 2,
            reconnectJitterMs: 0,
            pingIntervalSeconds: 0,
            connectionListener: $connectionListener,
        ), $connection);
        $transport = new ClientInjectedNatsTransport(self::DSN, [
            'consumer' => 'worker',
            'max_batch_timeout' => 0.5,
            'ping_after_idle' => 30,
            'reconnect' => $reconnect,
            'max_reconnect_attempts' => 3,
            'request_timeout' => $requestTimeoutMs / 1000,
            'connection_timeout' => self::BUDGET_MS / 1000,
        ], new PhpSerializer());
        $transport->setClient($client);

        return [$transport, $client];
    }

    private static function consumerNotFound(): JetStreamException
    {
        return new JetStreamException('consumer not found', 404, null, 10014);
    }

    private static function consumerInfo(): ConsumerInfo
    {
        return new ConsumerInfo(
            streamName: 'orders',
            name: 'worker',
            push: false,
            raw: ['config' => ['ack_policy' => 'explicit', 'deliver_policy' => 'all', 'filter_subject' => 'orders.created']],
        );
    }
}
