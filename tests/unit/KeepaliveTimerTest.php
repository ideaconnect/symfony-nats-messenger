<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit;

use Amp\DeferredFuture;
use Amp\Future;
use IDCT\NATS\Connection\Enum\ConnectionState;
use IDCT\NATS\Core\NatsClient;
use IDCT\NATS\Core\NatsMessage;
use IDCT\NATS\Exception\ConnectionException;
use IDCT\NATS\JetStream\JetStreamContext;
use IDCT\NATS\JetStream\Models\PubAck;
use IDCT\NatsMessenger\Tests\Support\ClientInjectedNatsTransport;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Revolt\EventLoop\CallbackType;
use Revolt\EventLoop\Driver\EventDriver;
use Revolt\EventLoop\Internal\AbstractDriver;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

/**
 * The timer that wakes the event loop once a second while messages are handled, so that `--keepalive` works with every
 * driver of the loop (#251).
 *
 * Symfony calls keepalive() from its SIGALRM handler, and PHP runs a signal handler only once it is back in PHP code.
 * stream_select() returns when a signal arrives, but the loop call of the `event` extension does not return before the
 * loop has something to do. A handler in one long asynchronous wait then held the alarm back until the wait was over,
 * and NATS delivered the message again after ack_wait.
 *
 * The timer is what the transport adds to the loop between two looks at EventLoop::getIdentifiers(). The client is a
 * stub, which starts no timer of its own, and the transport's own connect() runs over it.
 */
final class KeepaliveTimerTest extends TestCase
{
    private const DSN = 'nats://localhost:4222/orders/orders.created';

    /** @var list<list<NatsMessage>> What the next pulls deliver, in order; a pull beyond them is empty. */
    private array $pulls = [];

    private ConnectionState $state = ConnectionState::Idle;

    private bool $dialsFail = false;

    /**
     * An empty pull has no message to keep alive, so an idle worker's loop gets no timer. The timer is there while the
     * first message is handled, which is while get() stands at its first yield. It is unreferenced, or it would keep
     * a loop running that has nothing else to do. It runs once a second: with 0 the loop would never sleep and take a
     * whole CPU core, and a longer interval would hold the keepalive back for longer than the README says. The second
     * message of the pull, and the next pull, use the same one.
     */
    public function testTheFirstMessageStartsOneUnreferencedTimerAndAnEmptyPullNone(): void
    {
        $this->pulls = [[], [self::delivery(1), self::delivery(2)], [self::delivery(3)]];
        $transport = $this->transport();
        $before = EventLoop::getIdentifiers();

        self::assertSame([], self::handleAll($transport));
        self::assertSame([], self::timersSince($before), 'after an empty pull');

        $messages = $transport->get();
        self::assertInstanceOf(\Generator::class, $messages);
        self::assertInstanceOf(Envelope::class, $messages->current());
        $timers = self::timersSince($before);
        self::assertCount(1, $timers, 'while the first message is handled');
        self::assertSame(CallbackType::Repeat, EventLoop::getType($timers[0]));
        self::assertTrue(EventLoop::isEnabled($timers[0]));
        self::assertFalse(EventLoop::isReferenced($timers[0]));
        self::assertSame(1.0, self::intervalOf($timers[0]), 'seconds between two wake-ups');

        $messages->next();
        self::assertInstanceOf(Envelope::class, $messages->current());
        self::assertSame($timers, self::timersSince($before), 'while the second message is handled');

        self::assertCount(1, self::handleAll($transport));
        self::assertSame($timers, self::timersSince($before), 'after the next pull');
    }

    /**
     * close() ends the timer, and a transport used again after it gets a new one with its next message.
     */
    public function testCloseEndsTheTimerAndTheNextMessageStartsAnother(): void
    {
        $this->pulls = [[self::delivery(1)], [self::delivery(2)]];
        $transport = $this->transport();
        $before = EventLoop::getIdentifiers();

        self::assertCount(1, self::handleAll($transport));
        $first = self::timersSince($before);
        self::assertCount(1, $first);

        $transport->close();
        self::assertSame([], self::timersSince($before), 'after close()');

        self::assertCount(1, self::handleAll($transport));
        $second = self::timersSince($before);
        self::assertCount(1, $second, 'with the message after close()');
        self::assertNotSame($first, $second);
    }

    /**
     * A transport that lost its connection and could not dial again has nothing left to disconnect, and close()
     * returns early. The timer ends all the same.
     */
    public function testCloseEndsTheTimerOfATransportThatLostItsConnection(): void
    {
        $this->pulls = [[self::delivery(1)]];
        $transport = $this->transport();
        $before = EventLoop::getIdentifiers();
        self::assertCount(1, self::handleAll($transport));

        $this->state = ConnectionState::Closed;
        $this->dialsFail = true;
        $failure = null;
        try {
            self::handleAll($transport);
        } catch (TransportException $failure) {
        }
        self::assertNotNull($failure, 'the dial for the next pull fails');
        self::assertCount(1, self::timersSince($before), 'before close()');

        $transport->close();

        self::assertSame([], self::timersSince($before), 'after close()');
    }

    /**
     * The timer does not hold the transport, and ends with it: an application that drops a transport without close()
     * keeps neither.
     */
    public function testATransportOutOfScopeLeavesNoTimer(): void
    {
        $this->pulls = [[self::delivery(1)]];
        $transport = $this->transport();
        $before = EventLoop::getIdentifiers();
        self::assertCount(1, self::handleAll($transport));
        self::assertCount(1, self::timersSince($before));

        $reference = \WeakReference::create($transport);
        unset($transport);

        self::assertNull($reference->get(), 'nothing holds the transport');
        self::assertSame([], self::timersSince($before));
    }

    /**
     * A process that only sends has no message to keep alive.
     */
    public function testATransportThatOnlySendsHasNoTimer(): void
    {
        $transport = $this->transport();
        $before = EventLoop::getIdentifiers();

        $transport->send(new Envelope(new \stdClass()));

        self::assertSame(ConnectionState::Open, $this->state, 'the send dialled');
        self::assertSame([], self::timersSince($before));
    }

    /**
     * With the driver Revolt takes when the `event` extension is loaded, an alarm during one long wait reaches
     * keepalive() while the message is still handled. The wait ends when keepalive() has sent the acknowledgement, or
     * after 10 s. The bound is on how long it took: without the timer the alarm's handler runs as soon as the 10 s
     * wake the loop, before any code here could look, so the acknowledgement is sent in both cases.
     *
     * In a process of its own, as the driver is set for the whole process and only before anything has used the loop.
     */
    #[RunInSeparateProcess]
    #[RequiresPhpExtension('event')]
    #[RequiresPhpExtension('pcntl')]
    public function testWithTheEventExtensionAnAlarmDuringOneLongWaitReachesKeepalive(): void
    {
        EventLoop::setDriver(new EventDriver());

        $waited = new DeferredFuture();
        $jetStream = $this->jetStream();
        $jetStream->method('inProgress')->willReturnCallback(static function (NatsMessage $message) use ($waited): Future {
            $waited->complete('acknowledged in progress: ' . $message->replyTo);

            return Future::complete();
        });
        $this->pulls = [[self::delivery(1)]];
        $transport = $this->transport($jetStream);
        $messages = $transport->get();
        self::assertInstanceOf(\Generator::class, $messages);
        $envelope = $messages->current();
        self::assertInstanceOf(Envelope::class, $envelope);

        // Referenced, so it also keeps the loop running while the wait below has nothing else in it.
        $limit = EventLoop::delay(10, static fn () => $waited->isComplete() || $waited->complete('the limit of the wait'));
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static fn () => $transport->keepalive($envelope));
        $start = hrtime(true);
        pcntl_alarm(1);
        try {
            $end = $waited->getFuture()->await();
            $elapsed = (hrtime(true) - $start) / 1e9;
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            EventLoop::cancel($limit);
        }

        self::assertSame('acknowledged in progress: ' . self::delivery(1)->replyTo, $end);
        self::assertLessThan(5, $elapsed, sprintf('an alarm set for 1 s reached keepalive() after %.1f s', $elapsed));
    }

    private function transport(?JetStreamContext $jetStream = null): ClientInjectedNatsTransport
    {
        $client = $this->createStub(NatsClient::class);
        $client->method('state')->willReturnCallback(fn (): ConnectionState => $this->state);
        $client->method('connect')->willReturnCallback(function (): Future {
            if ($this->dialsFail) {
                return Future::error(new ConnectionException('Connection to tcp://localhost:4222 failed'));
            }
            $this->state = ConnectionState::Open;

            return Future::complete();
        });
        $client->method('disconnect')->willReturnCallback(function (): Future {
            $this->state = ConnectionState::Closed;

            return Future::complete();
        });
        $client->method('jetStream')->willReturn($jetStream ?? $this->jetStream());

        $transport = new ClientInjectedNatsTransport(self::DSN, ['batching' => 2], new PhpSerializer());
        $transport->setClient($client);

        return $transport;
    }

    private function jetStream(): JetStreamContext&\PHPUnit\Framework\MockObject\Stub
    {
        $jetStream = $this->createStub(JetStreamContext::class);
        $jetStream->method('fetchBatch')->willReturnCallback(fn (): Future => Future::complete(array_shift($this->pulls) ?? []));
        $jetStream->method('publish')->willReturnCallback(static fn (): Future => Future::complete(new PubAck('orders', 1, false, [])));

        return $jetStream;
    }

    private static function delivery(int $sequence): NatsMessage
    {
        return new NatsMessage(
            subject: 'orders.created',
            sid: 1,
            replyTo: sprintf('$JS.ACK.orders.client.1.%1$d.%1$d.0.0', $sequence),
            payload: (new PhpSerializer())->encode(new Envelope(new \stdClass()))['body'],
        );
    }

    /**
     * Pulls once and goes through what the pull delivered, as a worker does.
     *
     * @return list<Envelope>
     */
    private static function handleAll(ClientInjectedNatsTransport $transport): array
    {
        $handled = [];
        foreach ($transport->get() as $envelope) {
            $handled[] = $envelope;
        }

        return $handled;
    }

    /**
     * @param list<string> $before
     *
     * @return list<string> The callbacks the event loop has now and did not have at $before
     */
    private static function timersSince(array $before): array
    {
        return array_values(array_diff(EventLoop::getIdentifiers(), $before));
    }

    /**
     * The seconds between two runs of a timer. EventLoop does not tell them, so this reads Revolt's internals: the
     * driver's private list of callbacks, which holds the timer under its id with its interval. Should a Revolt release
     * move either, give EventLoop::setDriver() a Driver of our own that notes what repeat() gets and passes every call
     * on to a real one. That is public API only, but needs a process of its own, as setDriver() refuses once the loop
     * has run.
     */
    private static function intervalOf(string $timer): float
    {
        $callbacks = (new \ReflectionProperty(AbstractDriver::class, 'callbacks'))->getValue(EventLoop::getDriver());

        return $callbacks[$timer]->interval;
    }
}
