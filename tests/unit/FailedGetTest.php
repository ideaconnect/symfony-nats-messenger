<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit;

use Amp\Future;
use IDCT\NATS\Connection\Enum\ConnectionState;
use IDCT\NATS\Core\NatsClient;
use IDCT\NATS\Core\NatsMessage;
use IDCT\NATS\Exception\ConnectionException;
use IDCT\NATS\Exception\JetStreamException;
use IDCT\NATS\JetStream\Enum\NoRespondersCause;
use IDCT\NATS\JetStream\JetStreamContext;
use IDCT\NatsMessenger\Tests\Support\AssertsFailedGets;
use IDCT\NatsMessenger\Tests\Support\ClientInjectedNatsTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Cooldown\MultiplierCooldownStrategy;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Worker;

/**
 * What get() throws when its provisioning or its pull fails: Symfony's TransportException over the exception of the
 * client or of setup() (#249).
 *
 * ReceiverInterface::get() declares that type, and from Messenger 8.2 on it decides what the worker does: with a
 * cooldown_strategy on the transport, the worker catches a TransportException of get(), leaves that transport alone for
 * a while and goes on with its others. Any other exception ends it. get() let the client's exceptions out as they were,
 * so the option had no effect on an outage of NATS.
 */
final class FailedGetTest extends TestCase
{
    use AssertsFailedGets;

    private const DSN = 'nats://localhost:4222/orders/orders.created';

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: \Exception, 3?: string}> The options, the
     *                                       call that fails, its exception, and setup()'s message when setup() made it
     */
    public static function failures(): iterable
    {
        $refused = 'Connection to tcp://127.0.0.1:4222 failed after 3 attempts';

        yield 'a refused dial' => [[], 'connect', new ConnectionException($refused)];
        yield 'a refused dial with auto_setup' => [['auto_setup' => true], 'connect', new ConnectionException($refused)];
        yield 'a connection lost in the pull' => [[], 'fetchBatch', new ConnectionException('Reconnect is disabled')];
        yield 'a 503 without auto_setup' => [[], 'fetchBatch', new JetStreamException('JetStream pull request ended with status 503', 503)];
        yield 'a setup() that fails' => [
            ['auto_setup' => true],
            'addStream',
            new JetStreamException('insufficient storage resources available', 500, null, 10047),
            "Failed to setup NATS stream 'orders': insufficient storage resources available",
        ];
        yield 'the stream read before the first pull with scheduled_messages' => [['scheduled_messages' => true], 'getStream', new ConnectionException('Reconnect is disabled')];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('failures')]
    public function testAFailedGetThrowsATransportExceptionOverTheFailure(array $options, string $failingCall, \Exception $cause, ?string $setupsMessage = null): void
    {
        $transport = $this->transportWhose($failingCall, $cause, $options);

        $failure = self::failureOf(static fn () => iterator_to_array($transport->get(), false));

        if ($setupsMessage !== null) {
            // setup() makes an exception of its own over the client's, and get() puts the TransportException over that.
            $setupFailure = $failure->getPrevious();
            self::assertNotNull($setupFailure);
            self::assertSame(\RuntimeException::class, $setupFailure::class);
            self::assertSame($setupsMessage, $setupFailure->getMessage());
            self::assertSame($cause, $setupFailure->getPrevious());
            $cause = $setupFailure;
        }

        self::assertGetFailedOver($cause, $failure);
    }

    /**
     * Guard: the decode loop is no part of it. What the serializer throws, other than a MessageDecodingFailedException,
     * leaves get() as the same object (#126), so a cooldown_strategy does not sit out a fault of the serializer.
     */
    public function testAnExceptionOfTheSerializerLeavesGetAsItWasThrown(): void
    {
        $fault = new \RuntimeException('the schema registry did not answer');
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('decode')->willThrowException($fault);
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('fetchBatch')->willReturnCallback(static fn (): Future => Future::complete([
            new NatsMessage(subject: 'orders.created', sid: 1, replyTo: '$JS.ACK.orders.client.1.1.1.0.0', payload: 'payload'),
        ]));
        $transport = new ClientInjectedNatsTransport(self::DSN, [], $serializer);
        $transport->setClient($this->clientOver($jetStream));

        self::assertSame($fault, self::failureOf(static fn () => iterator_to_array($transport->get(), false)));
    }

    /**
     * Guard: only a \RuntimeException is a failure of the transport. A \LogicException from the pull is a bug, which a
     * cooldown would hide behind a warning, so it leaves get() as the same object.
     */
    public function testALogicExceptionFromThePullLeavesGetAsItWasThrown(): void
    {
        $bug = new \InvalidArgumentException('Batch size must be greater than zero');
        $transport = $this->transportWhose('fetchBatch', $bug, []);

        self::assertSame($bug, self::failureOf(static fn () => iterator_to_array($transport->get(), false)));
    }

    /**
     * Through Symfony's Worker with a cooldown_strategy on the NATS transport: its first pull loses the connection, the
     * worker handles the message of its other transport, leaves NATS alone for the 10 s of the cooldown, and then dials
     * and pulls again and handles the message NATS delivers. The Worker and the strategy share a clock that moves only
     * when the Worker sleeps, so no step depends on real time; the time limit, on that clock too, ends a run that never
     * gets there.
     */
    #[RequiresMethod(MultiplierCooldownStrategy::class, 'checkStatus')]
    public function testAWorkerWithACooldownStrategyGoesOnWithItsOtherTransportAndPullsAgainAfterTheCooldown(): void
    {
        $clock = new MockClock('2026-01-01 00:00:00 UTC');
        $startedAt = $clock->now()->getTimestamp();
        $serializer = new PhpSerializer();
        $state = ConnectionState::Idle;

        $pulledAt = [];
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('fetchBatch')->willReturnCallback(static function () use ($clock, $startedAt, $serializer, &$pulledAt, &$state): Future {
            $pulledAt[] = $clock->now()->getTimestamp() - $startedAt;
            if (count($pulledAt) === 1) {
                // With reconnect off, the client is closed once the connection is lost.
                $state = ConnectionState::Closed;

                return Future::error(new ConnectionException('Reconnect is disabled'));
            }

            return Future::complete([new NatsMessage(
                subject: 'orders.created',
                sid: 1,
                replyTo: '$JS.ACK.orders.client.1.1.1.0.0',
                payload: $serializer->encode(new Envelope(self::messageFrom('nats')))['body'],
            )]);
        });
        $jetStream->method('ack')->willReturnCallback(static fn (): Future => Future::complete());

        $dials = 0;
        $client = $this->clientOver($jetStream, $state, $dials);
        $nats = new ClientInjectedNatsTransport(self::DSN, [], $serializer);
        $nats->setClient($client);
        $memory = new InMemoryTransport();
        $memory->send(new Envelope(self::messageFrom('memory')));

        $handled = [];
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            \stdClass::class => [static function (\stdClass $message) use (&$handled): void {
                $handled[] = $message->from;
            }],
        ]))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));

        $worker = new Worker(
            ['nats' => $nats, 'memory' => $memory],
            $bus,
            $dispatcher,
            clock: $clock,
            cooldownStrategies: ['nats' => new MultiplierCooldownStrategy(failureThreshold: 1, delayMilliseconds: 10_000, jitter: 0, clock: $clock)],
        );
        $worker->run(['time_limit' => 60]);

        self::assertSame(['memory', 'nats'], $handled);
        self::assertSame([0, 10], $pulledAt, 'the seconds at which NATS was pulled from');
        self::assertSame(2, $dials, 'the pull after the cooldown runs on a new connection');
    }

    /**
     * A transport whose $failingCall, a method of the client or of its JetStream context, fails with $cause. Until then
     * the client connects, and there is no stream yet.
     *
     * @param array<string, mixed> $options
     */
    private function transportWhose(string $failingCall, \Exception $cause, array $options): ClientInjectedNatsTransport
    {
        $jetStream = $this->createStub(JetStreamContext::class);
        foreach (['getStream', 'addStream', 'fetchBatch'] as $call) {
            // A Future made in the callback, not here: one that no call takes would report its error as unhandled.
            $jetStream->method($call)->willReturnCallback(static fn (): Future => Future::error(
                $call === $failingCall ? $cause : new JetStreamException('stream not found', 404, null, 10059),
            ));
        }
        // The question after a 503: the consumer is missing.
        $jetStream->method('diagnoseNoResponders')->willReturnCallback(static fn (): Future => Future::complete(NoRespondersCause::ConsumerNotFound));

        if ($failingCall === 'connect') {
            $client = $this->createStub(NatsClient::class);
            $client->method('state')->willReturn(ConnectionState::Closed);
            $client->method('connect')->willReturnCallback(static fn (): Future => Future::error($cause));
        } else {
            $client = $this->clientOver($jetStream);
        }

        $transport = new ClientInjectedNatsTransport(self::DSN, $options, new PhpSerializer());
        $transport->setClient($client);

        return $transport;
    }

    /**
     * A client whose connect() succeeds and is counted in $dials, whose state() reads $state, and whose jetStream() is
     * $jetStream.
     */
    private function clientOver(JetStreamContext $jetStream, ConnectionState &$state = ConnectionState::Idle, int &$dials = 0): NatsClient
    {
        $client = $this->createStub(NatsClient::class);
        $client->method('state')->willReturnCallback(static function () use (&$state): ConnectionState {
            return $state;
        });
        $client->method('connect')->willReturnCallback(static function () use (&$state, &$dials): Future {
            $state = ConnectionState::Open;
            ++$dials;

            return Future::complete();
        });
        $client->method('disconnect')->willReturnCallback(static fn (): Future => Future::complete());
        $client->method('jetStream')->willReturn($jetStream);

        return $client;
    }

    private static function messageFrom(string $transport): \stdClass
    {
        $message = new \stdClass();
        $message->from = $transport;

        return $message;
    }
}
