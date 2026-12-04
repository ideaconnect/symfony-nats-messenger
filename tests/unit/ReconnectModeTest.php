<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit;

use IDCT\NATS\Connection\Enum\ConnectionState;
use IDCT\NATS\Connection\NatsOptions;
use IDCT\NatsMessenger\Tests\Support\ClientInjectedNatsTransport;
use IDCT\NatsMessenger\Tests\Support\FaultInjectingNatsServer;
use IDCT\NatsMessenger\Tests\Support\RecordingLogger;
use IDCT\NatsMessenger\Tests\Support\RttCountingNatsClient;
use IDCT\NatsMessenger\Tests\Support\SubscriptionLimitNatsServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

use function Amp\delay;

/**
 * The transport with `reconnect: true` (#81), running the real client over the scripted server behind a connection
 * that fails the way a real one does (`tests/Support/FaultInjectingNatsServer.php`).
 *
 * With the option on, the client owns the recovery of a lost connection, and the transport steps back: it leaves a
 * recovery in flight alone, keeps a connection the client has already recovered, and only replaces a connection the
 * client does not know to be lost. The four cases a failed PING can leave the client in are driven here one by one.
 * The transport's PINGs are counted through rtt(); the client's own, the one behind each inbox's SUB, does not go
 * through it, and its heartbeat is off.
 *
 * The client's reconnect delay is 1 ms, but nothing here may depend on how fast this process runs: a machine short of
 * CPU pauses it, for hundreds of milliseconds at times, and a budget that ends during a pause ends the operation.
 * So an operation that has to succeed gets BUDGET_MS, which is never used up, and only the send a test wants to run out
 * of its budget gets a short one ({@see failureWithinAShortBudget()}), where a pause just ends it sooner. A recovery
 * the test looks at while it is in flight is held until the test releases it, not for a time.
 */
final class ReconnectModeTest extends TestCase
{
    private const DSN = 'nats://localhost:4222/orders/orders.created';

    private const BUDGET_MS = 5000;

    private const SHORT_BUDGET_MS = 50;

    private const PING_AFTER_IDLE = 30;

    /** What a test adds to the transport's clock to have the next operation PING first, without waiting that long. */
    private const PAST_PING_AFTER_IDLE = self::PING_AFTER_IDLE + 1;

    /**
     * How the client's recovery comes to be in flight when an operation starts: a PHP process runs the event loop
     * only inside a transport call, so the client notices a lost connection when an operation writes to it. That
     * operation starts the recovery and waits for it within its own budget; here the dial is held past that budget,
     * so the send fails with the client's timeout and leaves the client Connecting. The next send finds it so: the
     * transport sends no PING and dials nothing, and the send waits for the recovery, which ends only once that send
     * is under way, and goes out on the connection the client made. Without the option the transport would PING, give
     * up at connection_timeout and dial itself, which stops the client's recovery.
     */
    public function testAnOperationThatRunsIntoTheLostConnectionStartsTheRecoveryAndTheNextOneWaitsForIt(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $faults->holdNextDialUntilReleased();
            $faults->dropConnection();

            $failure = self::failureWithinAShortBudget($client, static fn () => $transport->send(new Envelope(self::message('m-2'))));
            $stateAfterTheFailure = $client->state();

            EventLoop::delay(0.01, $faults->releaseHeldDial(...));
            $transport->send(new Envelope(self::message('m-3')));
        } finally {
            $faults->releaseHeldDial();
            $transport->close();
        }

        self::assertStringContainsString('timed out', strtolower($failure->getMessage()), $failure::class . ': ' . $failure->getMessage());
        self::assertSame(ConnectionState::Connecting, $stateAfterTheFailure, 'the failed send left the recovery running');
        self::assertSame(0, $client->rtts, 'no PING during the recovery');
        self::assertSame(2, $server->sessions(), 'one connection from the client\'s recovery, none from the transport');
        self::assertSame(2, $faults->dialAttempts);
        self::assertSame(1, $client->statistics()->reconnects);
        self::assertSame(['PING', 'SUB _INBOX', 'PUBLISH orders.created'], $server->received(session: 1), 'the third send went out on the recovered connection; the second was never written to it');
    }

    /**
     * When the client recovers within the operation's own budget, the operation that ran into the lost connection
     * succeeds by itself: nothing fails, and the transport took no part in the recovery.
     */
    public function testAnOperationThatRunsIntoTheLostConnectionSucceedsWhenTheClientRecoversWithinItsBudget(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $faults->holdNextDial(30);
            $faults->dropConnection();

            $start = hrtime(true);
            $transport->send(new Envelope(self::message('m-2')));
            $elapsed = (hrtime(true) - $start) / 1e9;
            $transport->send(new Envelope(self::message('m-3')));
        } finally {
            $transport->close();
        }

        self::assertSame(0, $client->rtts);
        self::assertSame(2, $server->sessions());
        self::assertSame(1, $client->statistics()->reconnects);
        self::assertGreaterThan(0.02, $elapsed, sprintf('the send waited for the held dial, it took %.3f s', $elapsed));
        self::assertSame(['PING', 'SUB _INBOX', 'PUBLISH orders.created', 'PUBLISH orders.created'], $server->received(session: 1));
    }

    /**
     * The connection went silent (its peer is gone, nothing closed it): a send times out, the next one PINGs, the
     * PONG never comes, and the client still reports Open with no reconnect, since nothing told it the connection
     * is lost. The transport replaces it, as without the option: left to the client, every later send would time
     * out until its heartbeat had gone unanswered maxPingsOut + 1 times.
     */
    public function testASilentConnectionTheClientDoesNotKnowToBeLostIsReplaced(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults, connectionTimeout: 0.02);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $faults->goSilent();
            $failure = self::failureWithinAShortBudget($client, static fn () => $transport->send(new Envelope(self::message('m-2'))));
            $transport->send(new Envelope(self::message('m-3')));
        } finally {
            $transport->close();
        }

        self::assertStringContainsString('timed out', strtolower($failure->getMessage()), $failure::class . ': ' . $failure->getMessage());
        self::assertSame(1, $client->rtts, 'the send after the failure checked the connection');
        self::assertSame(2, $server->sessions(), 'and replaced it, since the PING went unanswered on a connection the client reports Open');
        self::assertSame(0, $client->statistics()->reconnects, 'the client never recovered anything: the transport dialled');
        self::assertContains('PUBLISH orders.created', $server->received(session: 1));
    }

    /**
     * The transport's PING fails to write: the client reads the failed write as a lost connection and recovers at
     * once, and the PING reports its failure because its PONG belonged to the lost connection. The transport keeps
     * the connection the client made instead of replacing a connection that works: two connections in all, not
     * three.
     */
    public function testAConnectionTheClientRecoveredBehindAFailedPingIsKept(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $transport->clockOffset += self::PAST_PING_AFTER_IDLE;
            $faults->failNextWriteContaining('PING');
            $transport->send(new Envelope(self::message('m-2')));
        } finally {
            $transport->close();
        }

        self::assertSame(1, $client->rtts, 'the idle connection was checked');
        self::assertSame(1, $client->statistics()->reconnects, 'the client recovered the connection behind the failed PING');
        self::assertSame(2, $server->sessions(), 'the transport kept the connection the client made');
        self::assertContains('PUBLISH orders.created', $server->received(session: 1));
    }

    /**
     * As above, with the client's dial held past connection_timeout: the wait for the PING gives up with the client
     * Connecting. The transport leaves the recovery to run, and the send waits for it within request_timeout. Without
     * the option the transport would have stopped the recovery and dialled itself.
     */
    public function testARecoveryStartedByAFailedPingIsLeftToRunAndTheOperationWaitsForIt(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults, connectionTimeout: 0.02);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $transport->clockOffset += self::PAST_PING_AFTER_IDLE;
            $faults->holdNextDial(60);
            $faults->failNextWriteContaining('PING');
            $start = hrtime(true);
            $transport->send(new Envelope(self::message('m-2')));
            $elapsed = (hrtime(true) - $start) / 1e9;
        } finally {
            $transport->close();
        }

        self::assertSame(1, $client->rtts);
        self::assertSame(1, $client->statistics()->reconnects);
        self::assertSame(2, $server->sessions(), 'the recovery was left alone and no dial of the transport\'s own ran');
        self::assertGreaterThan(0.04, $elapsed, sprintf('the send waited for the held dial, it took %.3f s', $elapsed));
        self::assertContains('PUBLISH orders.created', $server->received(session: 1));
    }

    /**
     * A worker's view of an outage the client recovers from: the pull that runs into the lost connection starts
     * the recovery, waits for it within its own budget and ends as an empty batch, nothing is thrown, and the pull
     * after it delivers what was sent meanwhile. Without the option the pull would fail and end the worker's run.
     */
    public function testAPullThatRunsIntoTheLostConnectionEndsEmptyAndTheNextOneDelivers(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults, options: ['max_batch_timeout' => 5]);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $first = iterator_to_array($transport->get(), false);
            $faults->holdNextDial(150);
            $faults->dropConnection();

            $start = hrtime(true);
            $duringRecovery = iterator_to_array($transport->get(), false);
            $elapsed = (hrtime(true) - $start) / 1e9;
            $transport->send(new Envelope(self::message('m-2')));
            $afterRecovery = iterator_to_array($transport->get(), false);
        } finally {
            $transport->close();
        }

        self::assertCount(1, $first);
        self::assertSame([], $duringRecovery, 'the pull that ran into the lost connection ended empty');
        self::assertGreaterThan(0.1, $elapsed, sprintf('after waiting for the held dial, it took %.3f s', $elapsed));
        self::assertLessThan(6.1, $elapsed, sprintf('within the pull\'s own budget, max_batch_timeout and a second, it took %.3f s', $elapsed));
        self::assertCount(1, $afterRecovery, 'the pull after the recovery delivered the message sent meanwhile');
        self::assertSame(0, $client->rtts, 'no PING: the client recovered, and a pull the server ended is no failure');
        self::assertSame(2, $server->sessions());
        self::assertSame(1, $client->statistics()->reconnects);
    }

    /**
     * An acknowledgement whose own write is the first to notice the lost connection, while the client still reports
     * it Open. From client 2.27.1 (#244) the frame goes into the reconnect buffer, ack() or reject() returns at once,
     * and the recovery sends the frame on the connection it makes. With 2.27.0 the client recovered inline and
     * retried the write, so the call waited for the whole recovery, here the held dial, with no budget of its own.
     * reject() checks the connection first with a PING, which the server still answers here: the TERM's own write is
     * the one that notices the loss.
     *
     * @param \Closure(ClientInjectedNatsTransport, Envelope): void $acknowledge
     */
    #[DataProvider('acknowledgements')]
    public function testAnAcknowledgementWhoseWriteFindsTheConnectionLostReturnsAtOnceAndTheRecoverySendsIt(\Closure $acknowledge, string $frame, int $pings): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            [$received] = iterator_to_array($transport->get(), false);
            $faults->holdNextDialUntilReleased();
            $faults->failNextWriteContaining('$JS.ACK.');

            $acknowledge($transport, $received);
            $stateAfterTheCall = $client->state();
            $faults->releaseHeldDial();
            self::waitUntil(static fn (): bool => $server->acks() !== []);
        } finally {
            $faults->releaseHeldDial();
            $transport->close();
        }

        self::assertSame(ConnectionState::Connecting, $stateAfterTheCall, 'the call returned while the dial was held, so it did not wait for the recovery: the frame was buffered');
        self::assertSame($pings, $client->rtts, 'the client noticed the loss on its own write, after the PING reject() checks the connection with');
        self::assertSame(2, $server->sessions());
        self::assertSame(1, $client->statistics()->reconnects);
        self::assertSame([$frame], array_column($server->acks(), 'payload'));
        self::assertContains('ACK ' . $frame, $server->received(session: 1), 'the frame went out on the recovered connection');
    }

    /**
     * @return iterable<string, array{\Closure(ClientInjectedNatsTransport, Envelope): void, string, int}>
     */
    public static function acknowledgements(): iterable
    {
        yield 'ack()' => [static fn (ClientInjectedNatsTransport $transport, Envelope $envelope) => $transport->ack($envelope), '+ACK', 0];
        yield 'reject(), a TERM with retry_handler symfony' => [static fn (ClientInjectedNatsTransport $transport, Envelope $envelope) => $transport->reject($envelope), '+TERM', 1];
    }

    /**
     * The server closed the connection while the handler ran, and the client, which reads the socket only while an
     * operation waits for a reply, has not read the close: a write into that connection still succeeds, and its frame
     * reaches no server. The NAK of the failed delivery used to be that write, and the message came back only after
     * ack_wait (measured on the test cluster with `docker stop`). The NAK checks the connection first: the PING's
     * wait for its PONG reads the close, the client recovers, and the NAK goes out on the new connection. The same
     * for the NAK that ack() sends for a delivery whose retry copy was left out (Symfony Messenger 7.4.22, 8.1.10).
     * Since client 2.28.0 the client also sees a close on a plain socket before it writes; the PING still covers the
     * close it cannot see, behind bytes not read yet, as behind a TLS server's close_notify.
     *
     * @param \Closure(ClientInjectedNatsTransport, Envelope): void $settle
     */
    #[DataProvider('settlementsOfAFailure')]
    public function testTheNakOfAFailedDeliveryReachesTheServerThatReplacedOneWhichClosedTheConnectionDuringTheHandler(\Closure $settle, bool $behindUnreadBytes): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults, options: ['retry_handler' => 'nats']);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            [$received] = iterator_to_array($transport->get(), false);
            $faults->closeUnread($behindUnreadBytes);

            $settle($transport, $received);
            self::waitUntil(static fn (): bool => $server->acks() !== []);
        } finally {
            $transport->close();
        }

        self::assertSame(1, $client->rtts, 'one PING, whose wait read the close');
        self::assertStringNotContainsString('-NAK', implode('', $faults->lostWrites()), 'the NAK was not written into the closed connection');
        self::assertSame(2, $server->sessions());
        self::assertSame(['-NAK'], array_column($server->acks(), 'payload'));
        self::assertContains('ACK -NAK', $server->received(session: 1), 'the NAK went out on the new connection');
    }

    /**
     * @return iterable<string, array{\Closure(ClientInjectedNatsTransport, Envelope): void, bool}>
     */
    public static function settlementsOfAFailure(): iterable
    {
        $reject = static fn (ClientInjectedNatsTransport $transport, Envelope $envelope) => $transport->reject($envelope);
        $ackAfterTheLeftOutCopy = static function (ClientInjectedNatsTransport $transport, Envelope $envelope): void {
            $received = $envelope->with(new ReceivedStamp('nats'));
            $transport->send($received->with(new RedeliveryStamp(1)));
            $transport->ack($received);
        };

        yield 'reject()' => [$reject, false];
        yield 'ack() after the retry copy was left out' => [$ackAfterTheLeftOutCopy, false];
        yield 'reject(), the close behind unread bytes' => [$reject, true];
        yield 'ack() after the retry copy was left out, the close behind unread bytes' => [$ackAfterTheLeftOutCopy, true];
    }

    /**
     * The ACK of a handled message after the server closed the connection unread. The transport checks nothing first
     * (that would cost a round trip per message), and since client 2.28.0 (#252) the client sees the close before it
     * writes: the ACK goes to the reconnect buffer and out on the connection the recovery makes. Up to client 2.27.x
     * the closed socket took it, and the message came back after ack_wait and was handled again.
     */
    public function testTheAckOfAHandledMessageReachesTheServerOnTheRecoveredConnectionWithNoCheckFirst(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            [$received] = iterator_to_array($transport->get(), false);
            $faults->closeUnread();

            $transport->ack($received);
            self::waitUntil(static fn (): bool => $server->acks() !== []);
        } finally {
            $transport->close();
        }

        self::assertSame(0, $client->rtts, 'no PING before the ACK of a handled message');
        self::assertSame([], $faults->lostWrites(), 'nothing was written into the closed connection');
        self::assertSame(2, $server->sessions());
        self::assertSame(['+ACK'], array_column($server->acks(), 'payload'));
        self::assertContains('ACK +ACK', $server->received(session: 1), 'the ACK went out on the new connection');
    }

    /**
     * Guard and limit: a close the client cannot see before it writes, behind bytes not read yet as over TLS, still
     * takes the ACK of a handled message, which the transport does not check first. The NAK or TERM of a failed
     * delivery is covered there by its PING (above).
     */
    public function testTheAckOfAHandledMessageIsStillLostToACloseBehindUnreadBytes(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            [$received] = iterator_to_array($transport->get(), false);
            $faults->closeUnread(behindUnreadBytes: true);

            $transport->ack($received);
        } finally {
            $transport->close();
        }

        self::assertSame(0, $client->rtts);
        self::assertStringContainsString('+ACK', implode('', $faults->lostWrites()));
        self::assertSame([], $server->acks());
    }

    /**
     * Symfony's retry copy of a failed delivery (retry_handler: symfony) after the server closed the connection unread
     * while the handler ran. The copy is a JetStream publish, a request: since client 2.28.0 the client sees the close
     * before the write, recovers, and the copy goes out on the new connection within request_timeout, so the worker
     * carries on. Up to client 2.27.x the frame went into the closed socket, the request waited out request_timeout
     * on the recovered connection, and its TimeoutException ended the worker.
     */
    public function testSymfonysRetryCopyAfterTheServerClosedTheConnectionDuringTheHandlerGoesOutOnTheRecoveredConnection(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            [$received] = iterator_to_array($transport->get(), false);
            $faults->closeUnread();

            // What SendFailedMessageForRetryListener sends.
            $transport->send($received->with(new ReceivedStamp('nats'), new RedeliveryStamp(1)));
        } finally {
            $transport->close();
        }

        self::assertSame(0, $client->rtts);
        self::assertSame([], $faults->lostWrites(), 'nothing was written into the closed connection');
        self::assertSame(2, $server->sessions());
        self::assertSame(1, $client->statistics()->reconnects);
        self::assertContains('PUBLISH orders.created', $server->received(session: 1), 'the retry copy went out on the new connection');
    }

    /**
     * Symfony's retry copy of a failed delivery (retry_handler: symfony) on a server that announced lame duck mode
     * while the worker pulled. Messenger sends the copy before it rejects the original, and that send leaves the
     * server first. So the TERM of the original, which starts no move itself, goes out on the new connection, and
     * the server takes it there: an acknowledgement is a publish to the delivery's reply subject.
     */
    public function testSymfonysRetryCopyLeavesAServerInLameDuckModeAndTheTermOfTheOriginalFollowsIt(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport] = self::transportOver($faults);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $server->announce(lameDuck: true, anotherServer: true);
            [$received] = iterator_to_array($transport->get(), false);
            $sessionsAfterThePull = $server->sessions();

            // What SendFailedMessageForRetryListener sends, and then the worker's reject() of the original.
            $transport->send($received->with(new ReceivedStamp('nats'), new RedeliveryStamp(1)));
            $transport->reject($received);
        } finally {
            $transport->close();
        }

        self::assertSame(1, $sessionsAfterThePull, 'the pull that read the notice ended on its connection');
        self::assertSame(2, $server->sessions(), 'the retry copy moved, the TERM did not move again');
        self::assertSame(
            ['PING', 'SUB _INBOX', 'PUBLISH orders.created', 'PING', 'ACK +TERM'],
            $server->received(session: 1),
            'the retry copy, the check before a failure is settled, and the TERM, on the new connection',
        );
        self::assertSame(['+TERM'], array_column($server->acks(), 'payload'), 'the TERM reached the server once');
    }

    /**
     * A send whose server went down after it took the frame and before it answered, as a stream's leader stopped
     * during the publish (#249, client 2.28.0). With resend_on_reconnect and a Nats-Msg-Id, the client writes the
     * same frame on the connection its recovery made, within request_timeout, and the send succeeds; JetStream would
     * drop it there if the leader had stored it. Without the option, or without an id, nothing is written again: the
     * send waits out request_timeout on the recovered connection and fails, its outcome unknown.
     */
    #[DataProvider('sendsInFlightWhenTheServerGoesDown')]
    public function testASendWhoseServerWentDownBeforeItAnsweredIsWrittenAgainOnlyWithResendOnReconnectAndAMessageId(bool $resend, bool $deduplicate, bool $writtenAgain): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults, options: ['deduplicate' => $deduplicate], resend: $resend);

        $failure = null;
        try {
            $transport->send(new Envelope(self::message('m-1')));
            $faults->dropConnectionAfterNextWriteContaining('PUB orders.created');
            $send = static fn () => $transport->send(new Envelope(self::message('m-2')));
            if ($writtenAgain) {
                $send();
            } else {
                $failure = self::failureWithinAShortBudget($client, $send);
            }
            // The recovery goes on behind a send whose budget ran out first, as this process can be paused at any moment.
            self::waitUntil(static fn (): bool => $client->statistics()->reconnects === 1);
        } finally {
            $transport->close();
        }

        $lost = implode('', $faults->lostWrites());
        self::assertStringContainsString('PUB orders.created', $lost, 'the first frame went to the server that went down');
        self::assertSame($deduplicate, str_contains($lost, 'Nats-Msg-Id'));
        self::assertSame(2, $server->sessions());
        self::assertSame(1, $client->statistics()->reconnects);
        if ($writtenAgain) {
            self::assertContains('PUBLISH orders.created', $server->received(session: 1), 'the same frame went out on the new connection');

            return;
        }

        self::assertStringContainsString('timed out', strtolower($failure->getMessage()), $failure::class . ': ' . $failure->getMessage());
        self::assertNotContains('PUBLISH orders.created', $server->received(session: 1), 'nothing was written again');
    }

    /**
     * @return iterable<string, array{bool, bool, bool}>
     */
    public static function sendsInFlightWhenTheServerGoesDown(): iterable
    {
        yield 'resend_on_reconnect, deduplicate' => [true, true, true];
        yield 'resend_on_reconnect, no message id' => [true, false, false];
        yield 'deduplicate, no resend_on_reconnect' => [false, true, false];
    }

    /**
     * A recovery that gives up: the dials are refused, the acknowledgement written while the client was recovering
     * was buffered, and the client discards the buffer when it gives up. Nothing waits for an acknowledgement, so the
     * only trace is the client's report, which goes to the logger the transport was given, at error level, and to the
     * error listener. The message comes back after ack_wait, which is the right outcome; the operator is told why.
     * The next operation finds the client Closed, dials again, which runs the client's attempt loop once more, and
     * fails with the client's exception: exhaustion propagates rather than being flattened into an empty result.
     */
    public function testAReconnectThatGivesUpWithABufferedAcknowledgementIsReportedToTheLoggerAndTheNextOperationFails(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        $logger = new RecordingLogger();
        [$transport, $client] = self::transportOver($faults, logger: $logger, connectionTimeout: 0.02);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            [$received] = iterator_to_array($transport->get(), false);
            $transport->clockOffset += self::PAST_PING_AFTER_IDLE;
            $faults->holdNextDialUntilReleased();
            $faults->refuseDials = true;
            $faults->failNextWriteContaining('PING');

            $transport->ack($received);
            $acknowledgedAtOnce = $client->state();
            $faults->releaseHeldDial();
            self::waitUntil(static fn (): bool => $client->state() === ConnectionState::Closed);
            $dialsAfterTheRecoveryGaveUp = $faults->dialAttempts;

            $failure = self::failureOf(static fn () => $transport->send(new Envelope(self::message('m-2'))));
        } finally {
            $faults->releaseHeldDial();
            $transport->close();
        }

        self::assertSame(ConnectionState::Connecting, $acknowledgedAtOnce, 'ack() returned while the client was recovering: the frame was buffered');
        self::assertSame(4, $dialsAfterTheRecoveryGaveUp, 'the first dial and the three attempts of the recovery');
        self::assertSame([], $server->acks(), 'the buffered acknowledgement never reached the server');
        $discards = array_values(array_filter($logger->messagesAt('error'), static fn (string $message): bool => str_contains($message, 'buffered publishes were discarded')));
        self::assertCount(1, $discards, 'the discard was reported at error level: ' . implode(' | ', $logger->messagesAt('error')));
        self::assertStringContainsString('Reconnect exhausted', $discards[0]);
        self::assertSame(8, $faults->dialAttempts, 'the next operation dialled again: one dial and the three attempts of its recovery, as the client runs a failed first dial through its loop');
        self::assertStringContainsString('exhausted', strtolower($failure->getMessage()), $failure::class . ': ' . $failure->getMessage());
    }

    /**
     * A server in lame duck mode keeps its connections for a grace period and then closes them, and a send waiting
     * for its PubAck at that moment loses it. The notice comes in the read of an operation, which ends on the
     * connection it started on; the send after it leaves first, with the transport's own dial, and stays where it
     * arrived. That dial goes to the server the notice named: the one in lame duck mode takes no new connection.
     */
    public function testAServerInLameDuckModeIsLeftBeforeTheNextSend(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $server->announce(lameDuck: true, anotherServer: true);
            $transport->send(new Envelope(self::message('m-2')));
            $sessionsAfterTheNotice = $server->sessions();
            $transport->send(new Envelope(self::message('m-3')));
            $transport->send(new Envelope(self::message('m-4')));
        } finally {
            $transport->close();
        }

        self::assertSame(1, $sessionsAfterTheNotice, 'the send that read the notice ended on its connection');
        self::assertSame(2, $server->sessions(), 'one move');
        self::assertSame(['tcp://127.0.0.1:4222', 'tcp://127.0.0.1:4333'], $faults->dialled, 'the move dialled the server the notice named');
        self::assertSame(0, $client->statistics()->reconnects, 'the transport dialled, the client recovered nothing');
        self::assertSame(0, $client->rtts);
        self::assertSame(['PING', 'SUB _INBOX', 'PUBLISH orders.created', 'PUBLISH orders.created'], $server->received(session: 0));
        self::assertSame(['PING', 'SUB _INBOX', 'PUBLISH orders.created', 'PUBLISH orders.created'], $server->received(session: 1));
    }

    /**
     * A worker leaves before its next pull. The acknowledgement of what the pull that read the notice delivered goes
     * out on the connection the transport has, which the server still serves.
     */
    public function testAServerInLameDuckModeIsLeftBeforeTheNextPullAndNotBeforeAnAcknowledgement(): void
    {
        $server = self::server();
        [$transport] = self::transportOver(new FaultInjectingNatsServer($server));

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $server->announce(lameDuck: true, anotherServer: true);
            [$received] = iterator_to_array($transport->get(), false);
            $transport->ack($received);
            $sessionsAfterTheAck = $server->sessions();
            $next = iterator_to_array($transport->get(), false);
        } finally {
            $transport->close();
        }

        self::assertSame(1, $sessionsAfterTheAck, 'the acknowledgement did not move');
        self::assertCount(1, $server->acks());
        self::assertSame([], $next);
        self::assertSame(2, $server->sessions());
        self::assertContains('PULL _INBOX.JS.FETCH', $server->received(session: 1), 'the next pull went to the new connection');
    }

    /**
     * A recovery in flight is the client's, also when the server it lost had announced lame duck mode: the send waits
     * for it, and the acknowledgement the client buffered meanwhile reaches the server. A dial of the transport's
     * would end the recovery and discard that buffer.
     */
    public function testARecoveryInFlightFromAServerInLameDuckModeIsLeftToTheClient(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport, $client] = self::transportOver($faults);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $server->announce(lameDuck: true, anotherServer: true);
            [$received] = iterator_to_array($transport->get(), false);
            $faults->holdNextDialUntilReleased();
            $faults->dropConnection();
            $transport->ack($received);
            $stateAfterTheAck = $client->state();

            EventLoop::delay(0.01, $faults->releaseHeldDial(...));
            $transport->send(new Envelope(self::message('m-2')));
        } finally {
            $faults->releaseHeldDial();
            $transport->close();
        }

        self::assertSame(ConnectionState::Connecting, $stateAfterTheAck, 'the acknowledgement was buffered by a client that is recovering');
        self::assertSame(2, $faults->dialAttempts, 'the client\'s dial alone');
        self::assertSame(1, $client->statistics()->reconnects);
        self::assertCount(1, $server->acks(), 'the buffered acknowledgement reached the server');
    }

    /**
     * When no server takes the move's dial, the send that started it fails with the client's exception, as a send
     * after a lost connection does, and the next one dials again.
     */
    public function testAMoveWhoseDialsAreRefusedFailsTheSendAndTheNextOneDialsAgain(): void
    {
        $server = self::server();
        $faults = new FaultInjectingNatsServer($server);
        [$transport] = self::transportOver($faults);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $server->announce(lameDuck: true, anotherServer: true);
            $transport->send(new Envelope(self::message('m-2')));
            $faults->refuseDials = true;
            $failure = self::failureOf(static fn () => $transport->send(new Envelope(self::message('m-3'))));
            $faults->refuseDials = false;
            $transport->send(new Envelope(self::message('m-4')));
        } finally {
            $transport->close();
        }

        self::assertStringContainsString('exhausted', strtolower($failure->getMessage()), $failure::class . ': ' . $failure->getMessage());
        self::assertSame(2, $server->sessions());
        self::assertSame(['PING', 'SUB _INBOX', 'PUBLISH orders.created'], $server->received(session: 1));
    }

    /**
     * A notice that names no other server, as a lone server's, leaves nowhere to go: the server still serves for its
     * grace period, and it takes no new connection. And a server that names the others without a notice, as every
     * server of a cluster does, is not leaving.
     */
    #[DataProvider('announcementsThatMoveNothing')]
    public function testAServerIsKeptUnlessItsLameDuckNoticeNamesAnotherServer(bool $lameDuck, bool $anotherServer): void
    {
        $server = self::server();
        [$transport] = self::transportOver(new FaultInjectingNatsServer($server));

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $server->announce($lameDuck, $anotherServer);
            $transport->send(new Envelope(self::message('m-2')));
            $transport->send(new Envelope(self::message('m-3')));
        } finally {
            $transport->close();
        }

        self::assertSame(1, $server->sessions());
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function announcementsThatMoveNothing(): iterable
    {
        yield 'a lame duck notice that names no other server' => [true, false];
        yield 'another server named, without a notice' => [false, true];
    }

    /**
     * Without `reconnect` the client would dial one server once, so the transport stays on a server in lame duck mode
     * until that server closes the connection, as before.
     */
    public function testWithoutReconnectAServerInLameDuckModeIsKept(): void
    {
        $server = self::server();
        $transport = new ClientInjectedNatsTransport(self::DSN, ['consumer' => 'worker', 'request_timeout' => self::BUDGET_MS / 1000], new PhpSerializer());
        $transport->setClient(new RttCountingNatsClient(new NatsOptions(
            connectTimeoutMs: self::BUDGET_MS,
            requestTimeoutMs: self::BUDGET_MS,
            reconnectEnabled: false,
            pingIntervalSeconds: 0,
        ), $server));

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $server->announce(lameDuck: true, anotherServer: true);
            $transport->send(new Envelope(self::message('m-2')));
            $transport->send(new Envelope(self::message('m-3')));
        } finally {
            $transport->close();
        }

        self::assertSame(1, $server->sessions());
    }

    private static function server(): SubscriptionLimitNatsServer
    {
        return new SubscriptionLimitNatsServer('orders', 'orders.created', 'worker');
    }

    /**
     * @param array<string, mixed> $options Merged over the transport options below.
     * @return array{ClientInjectedNatsTransport, RttCountingNatsClient}
     */
    private static function transportOver(FaultInjectingNatsServer $connection, ?RecordingLogger $logger = null, array $options = [], bool $resend = false, float $connectionTimeout = self::BUDGET_MS / 1000): array
    {
        $client = new RttCountingNatsClient(new NatsOptions(
            connectTimeoutMs: self::BUDGET_MS,
            requestTimeoutMs: self::BUDGET_MS,
            reconnectEnabled: true,
            maxReconnectAttempts: 3,
            reconnectDelayMs: 1,
            reconnectMaxDelayMs: 2,
            reconnectJitterMs: 0,
            pingIntervalSeconds: 0,
            logger: $logger,
            resendJetStreamPublishOnReconnect: $resend,
        ), $connection);
        $transport = new ClientInjectedNatsTransport(self::DSN, [
            'consumer' => 'worker',
            'max_batch_timeout' => 0.5,
            'ping_after_idle' => self::PING_AFTER_IDLE,
            'reconnect' => true,
            'max_reconnect_attempts' => 3,
            'resend_on_reconnect' => $resend,
            'request_timeout' => self::BUDGET_MS / 1000,
            'connection_timeout' => $connectionTimeout,
        ] + $options, new PhpSerializer());
        $transport->setClient($client);

        return [$transport, $client];
    }

    private static function message(string $id): \stdClass
    {
        $message = new \stdClass();
        $message->id = $id;

        return $message;
    }

    private static function failureOf(\Closure $operation): \Throwable
    {
        try {
            $operation();
        } catch (\Throwable $failure) {
            return $failure;
        }

        self::fail('expected the operation to fail');
    }

    /**
     * What a send that has to run out of its budget failed with.
     *
     * @param \Closure(): mixed $send
     */
    private static function failureWithinAShortBudget(RttCountingNatsClient $client, \Closure $send): \Throwable
    {
        $client->requestBudgetMs = self::SHORT_BUDGET_MS;
        try {
            return self::failureOf($send);
        } finally {
            $client->requestBudgetMs = null;
        }
    }

    private static function waitUntil(\Closure $condition): void
    {
        $deadline = hrtime(true) + self::BUDGET_MS * 1_000_000;
        while (!$condition()) {
            if (hrtime(true) > $deadline) {
                self::fail(sprintf('condition not reached within %d ms', self::BUDGET_MS));
            }

            delay(0.001);
        }
    }
}
