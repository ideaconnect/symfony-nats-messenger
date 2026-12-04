<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Support;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Amp\Future;
use IDCT\NATS\Transport\TransportClosedException;
use IDCT\NATS\Transport\TransportInterface;
use Revolt\EventLoop;

use function Amp\async;

/**
 * A NATS server with one JetStream stream and one pull consumer on it, reduced to what the transport needs, with a
 * per-connection subscription limit, for tests that run the real client over it (#76).
 *
 * Like nats-server, each session (one per connect()) answers the client's frames in wire order:
 *  - a PING gets a PONG, after the answers to everything written ahead of it;
 *  - a SUB beyond {@see $limit} subscriptions gets "-ERR 'maximum subscriptions exceeded'" and is not held, and the
 *    connection stays open; an UNSUB frees its slot;
 *  - a publish to the stream's subject with a reply subject is stored and acknowledged on the subscription that
 *    covers the reply subject, the client's request inbox ("<prefix>.*"), and on nothing when none does;
 *  - a pull ("$JS.API.CONSUMER.MSG.NEXT.<stream>.<consumer>", or under the API prefix the constructor was given) on an
 *    inbox the session holds gets the stored messages not delivered yet, up to its batch, each with an ack subject,
 *    and status 408 when fewer were there, as a pull that found no more messages ends; a pull on an inbox the session
 *    does not hold gets nothing, since nothing is subscribed to deliver to;
 *  - an account info request ("<prefix>INFO") gets {@see $accountInfoReply}, and nothing while that is null;
 *  - a CONSUMER.INFO request of the consumer gets {@see $consumerInfoReply}, and nothing while that is null; with
 *    {@see $lameDuckOnConsumerInfo} the server says it is going away instead (an INFO that carries `ldm`); with
 *    {@see $refuseConsumerInfo} it is refused with a permissions violation, and {@see $afterTheRefusal} says what the
 *    server does next; the first {@see $unansweredConsumerInfoQuestions} of them do not get {@see $consumerInfoReply};
 *  - a publish to an ack subject is recorded.
 * The stream's messages, the deliveries and the acknowledgements outlive a session, as on a real server.
 *
 * The test drives the rest:
 *  - {@see $rejectedSubWriteEndsAfterAnotherRead}: the writer of a refused SUB learns that its write is done only once
 *    another read has taken the -ERR, as on a socket under backpressure whose writer resumes late. While the pull
 *    waits for its write, the client's heartbeat is the only other reader;
 *  - limitErrorAndCloseOnNextWriteContaining(): the closing form. The server answers the next write that contains a
 *    needle with "-ERR 'maximum subscriptions exceeded'" alone, as nats-server does when an account's limit is lowered
 *    below what the connection holds, and closes that connection 20 ms later; a connection the client opened in the
 *    meantime stays open. serverClose() completes once that close has run;
 *  - {@see $pullsFindNoResponder}: every pull ends with status 503, as nats-server ends one when nothing is subscribed
 *    to the consumer's pull subject: the consumer is missing, or a server that stops gracefully has stopped it (#106).
 *
 * Reads block like an idle socket until something arrives, the session ends or the caller's cancellation fires, and
 * return everything that has arrived. A read of an ended session, and a write to it, fails as a closed socket does.
 */
final class SubscriptionLimitNatsServer implements TransportInterface
{
    public const LIMIT_ERR = "-ERR 'maximum subscriptions exceeded'\r\n";

    /** {@see $afterTheRefusal}: the server closes the connection. */
    public const CLOSE = 'close';

    /**
     * {@see $afterTheRefusal}: the server announces lame duck mode, naming another server to move to, then closes
     * the connection at the client's next read of the session that sent the notice, as nats-server closes it at
     * the end of its grace period. Client 2.37.1 and later stay on the server until that close
     * (php-nats-jetstream-client#265); earlier releases move to the named server at the notice itself.
     */
    public const LAME_DUCK_TO_ANOTHER_SERVER = 'lame duck to another server';

    /** The INFO of each session; %s is the server's version. */
    private const INFO = 'INFO {"server_id":"S1","server_name":"n1","version":"%s","proto":1,"jetstream":true,"max_payload":1048576,"headers":true}' . "\r\n";

    /** How many subscriptions a session holds before it refuses a SUB. */
    public int $limit = PHP_INT_MAX;

    /** Whether the write of a refused SUB ends only once another read has taken the -ERR (see the class). */
    public bool $rejectedSubWriteEndsAfterAnotherRead = false;

    /** The nonce in the INFO of each session, as a server with NKey users or in operator mode sends one. */
    public ?string $nonce = null;

    /** Whether every pull ends with status 503 (no responders), see the class. */
    public bool $pullsFindNoResponder = false;

    /**
     * The JSON a CONSUMER.INFO request of the consumer gets, or null to leave it unanswered, as a server that stops
     * gracefully leaves every JetStream API request once it has shut its eventing down (#106).
     */
    public ?string $consumerInfoReply = null;

    /**
     * The JSON an account info request ("<prefix>INFO", under the server's API prefix) gets, or null to leave it
     * unanswered, as nothing answers it on a leaf node without JetStream under any other prefix. The JetStream API
     * level (ADR-44) is its `api.level`.
     */
    public ?string $accountInfoReply = null;

    /**
     * Whether a CONSUMER.INFO request of the consumer that gets no {@see $consumerInfoReply} is followed by an INFO that
     * carries `ldm`, as a server in lame duck mode sends its clients once it has stopped JetStream, whose API answers
     * nothing from then on; the connection stays open (#106).
     */
    public bool $lameDuckOnConsumerInfo = false;

    /**
     * Whether a CONSUMER.INFO request of the consumer is refused with a permissions violation, ahead of
     * {@see $consumerInfoReply} and {@see $lameDuckOnConsumerInfo}: nats-server refuses the question of a user who may
     * pull but not ask for consumer info at once, a server going away as well as one that stays, and keeps the
     * connection open (#131).
     */
    public bool $refuseConsumerInfo = false;

    /**
     * What the server does, once, on the client's first read after the read that took that refusal: nothing while null;
     * with {@see CLOSE} it closes the connection, so that the read meets EOF, as a server that stops gracefully does;
     * with {@see LAME_DUCK_TO_ANOTHER_SERVER} it sends an INFO that carries `ldm` and `connect_urls`, as a server in
     * lame duck mode does in a cluster, then closes the connection at the client's next read of that session, as
     * nats-server does at the end of its grace period (see the constant). The client reads right after a refused
     * question only to watch the connection (client 2.30.0 and later), so that read is the diagnosis's watch (#131).
     */
    public ?string $afterTheRefusal = null;

    /**
     * How many CONSUMER.INFO requests of the consumer go unanswered before {@see $consumerInfoReply} answers, lowered
     * by one for each, as nats-server leaves a question unanswered while the consumer's leader changes and answers the
     * next one from the new leader (#201).
     */
    public int $unansweredConsumerInfoQuestions = 0;

    /**
     * Whether a STREAM.CREATE request of the stream and a CONSUMER.CREATE request of the consumer, under the server's
     * API prefix, get the reply nats-server sends once it has made them, which echoes the configuration the request
     * asked for, so that setup() runs to its end (#173), and a STREAM.INFO request of the stream gets "stream not
     * found", as before the stream is made. Off, they get nothing.
     */
    public bool $answersSetup = false;

    private readonly string $pullSubject;

    private readonly string $consumerInfoSubject;

    private readonly string $streamCreateSubject;

    private readonly string $consumerCreateSubject;

    private readonly string $streamInfoSubject;

    private readonly string $accountInfoSubject;

    /** The index of the latest session: 0 for the first connect(), 1 for the next, ... */
    private int $session = -1;

    private bool $live = false;

    /** @var list<string> What the live session has sent and the client has not read yet. */
    private array $reads = [];

    /** @var array<int, string> The subject of each subscription the live session holds, by sid. */
    private array $subscriptions = [];

    /** The most subscriptions a session held at once. */
    private int $peakSubscriptions = 0;

    /** @var list<array{session: int, op: string, subject: string}> What the server received, in order. */
    private array $received = [];

    /** @var list<array<string, mixed>> The fields of each CONNECT the server received, in order. */
    private array $connects = [];

    /** @var list<array{subject: string, headers: ?string, payload: string}> The stream's messages, in order. */
    private array $stream = [];

    /** How many of the stream's messages the consumer has delivered. */
    private int $delivered = 0;

    /** @var list<array{subject: string, payload: string}> The acknowledgements, in order. */
    private array $acks = [];

    /** The needle of the write the server answers with the limit -ERR before it closes the connection. */
    private ?string $closeOn = null;

    /** The -ERR that write is answered with. */
    private string $closeOnError = self::LIMIT_ERR;

    /** @var DeferredFuture<null>|null Completed once the server closed the connection behind the -ERR. */
    private ?DeferredFuture $serverClose = null;

    /** @var DeferredFuture<null>|null The write of a refused SUB, held until a read takes the -ERR. */
    private ?DeferredFuture $heldWrite = null;

    /** @var DeferredFuture<null> Completed (and replaced) whenever parked reads must look again. */
    private DeferredFuture $wake;

    /** Whether the client has read the refusal {@see $afterTheRefusal} acts after, on the live session. */
    private bool $refusalRead = false;

    /**
     * The session a lame-duck notice ({@see LAME_DUCK_TO_ANOTHER_SERVER}) was sent on, closed at the client's next
     * read of that same session; null while nothing is waiting to close.
     */
    private ?int $closesAtNextRead = null;

    /**
     * $apiPrefix is the prefix of the JetStream API subjects the server answers on, as a hub's JetStream answers a leaf
     * node under `$JS.<domain>.API.` (#173). A request under any other prefix gets nothing, as on a leaf node without
     * JetStream of its own. $version is the NATS release the INFO of each session reports.
     */
    public function __construct(
        private readonly string $streamName,
        private readonly string $topic,
        string $consumer,
        string $apiPrefix = '$JS.API.',
        private readonly string $version = '2.12.0',
    ) {
        $this->pullSubject = $apiPrefix . 'CONSUMER.MSG.NEXT.' . $streamName . '.' . $consumer;
        $this->consumerInfoSubject = $apiPrefix . 'CONSUMER.INFO.' . $streamName . '.' . $consumer;
        $this->streamCreateSubject = $apiPrefix . 'STREAM.CREATE.' . $streamName;
        $this->consumerCreateSubject = $apiPrefix . 'CONSUMER.CREATE.' . $streamName . '.' . $consumer;
        $this->streamInfoSubject = $apiPrefix . 'STREAM.INFO.' . $streamName;
        $this->accountInfoSubject = $apiPrefix . 'INFO';
        $this->wake = new DeferredFuture();
    }

    public function connect(string $dsn, int $timeoutMs): Future
    {
        $this->session++;
        $this->live = true;
        $this->subscriptions = [];
        $this->refusalRead = false;
        $this->reads = [$this->nonce === null ? $this->info() : str_replace('INFO {', 'INFO {"nonce":"' . $this->nonce . '",', $this->info())];
        $this->wakeReaders();

        return Future::complete();
    }

    public function upgradeTls(): Future
    {
        return Future::complete();
    }

    public function write(string $bytes): Future
    {
        if (!$this->live) {
            return Future::error(new TransportClosedException('The connection is gone'));
        }

        $frames = self::parseClientFrames($bytes);
        if ($this->closeOn !== null && str_contains($bytes, $this->closeOn)) {
            $this->closeOn = null;
            foreach ($frames as $frame) {
                $this->record($frame['op'], $frame['args'][0] ?? '');
            }
            $this->send($this->closeOnError);
            $serverClose = $this->serverClose;
            $session = $this->session;
            EventLoop::delay(0.02, function () use ($serverClose, $session): void {
                if ($this->session === $session) {
                    $this->endSession();
                }
                $serverClose?->complete();
            });

            return Future::complete();
        }

        $subscribing = false;
        $refused = false;
        foreach ($frames as $frame) {
            $subscribing = $subscribing || $frame['op'] === 'SUB';
        }

        foreach ($frames as $frame) {
            $args = $frame['args'];
            switch ($frame['op']) {
                case 'CONNECT':
                    $fields = json_decode(substr($frame['line'], strlen('CONNECT ')), true, 512, JSON_THROW_ON_ERROR);
                    assert(is_array($fields));
                    $this->connects[] = $fields;
                    break;
                case 'PING':
                    // The PING the client writes behind a SUB, in the same write, is its own: not recorded.
                    if (!$subscribing) {
                        $this->record('PING', '');
                    }
                    $this->send("PONG\r\n");
                    break;
                case 'SUB':
                    $this->record('SUB', $args[0]);
                    if (count($this->subscriptions) >= $this->limit) {
                        $refused = true;
                        $this->record('REFUSED', $args[0]);
                        $this->send(self::LIMIT_ERR);
                        break;
                    }
                    $this->subscriptions[(int) $args[count($args) - 1]] = $args[0];
                    $this->peakSubscriptions = max($this->peakSubscriptions, count($this->subscriptions));
                    break;
                case 'UNSUB':
                    $this->record('UNSUB', $args[0]);
                    unset($this->subscriptions[(int) $args[0]]);
                    break;
                case 'PUB':
                case 'HPUB':
                    $this->publish($frame);
                    break;
            }
        }

        if ($refused && $this->rejectedSubWriteEndsAfterAnotherRead) {
            $this->heldWrite = new DeferredFuture();

            return $this->heldWrite->getFuture();
        }

        return Future::complete();
    }

    public function readLine(?Cancellation $cancellation = null): Future
    {
        $session = $this->session;

        return async(function () use ($cancellation, $session): string {
            if ($this->closesAtNextRead === $session && $this->live && $this->session === $session) {
                $this->closesAtNextRead = null;
                $this->endSession();
            }

            if ($this->refusalRead && $this->live && $this->session === $session) {
                $this->refusalRead = false;
                $after = $this->afterTheRefusal;
                $this->afterTheRefusal = null;
                if ($after === self::CLOSE) {
                    $this->endSession();
                } elseif ($after === self::LAME_DUCK_TO_ANOTHER_SERVER) {
                    $this->send(str_replace('"headers":true', '"headers":true,"ldm":true,"connect_urls":["127.0.0.1:4333"]', $this->info()));
                    $this->closesAtNextRead = $session;
                }
            }

            while (true) {
                if (!$this->live || $this->session !== $session) {
                    throw new TransportClosedException('Socket closed by peer (EOF)');
                }

                if ($this->reads !== []) {
                    $chunk = implode('', $this->reads);
                    $this->reads = [];
                    if ($this->afterTheRefusal !== null && str_contains($chunk, self::refusalOf($this->consumerInfoSubject))) {
                        $this->refusalRead = true;
                    }
                    if ($this->heldWrite !== null && str_contains($chunk, '-ERR ')) {
                        $held = $this->heldWrite;
                        $this->heldWrite = null;
                        // Ended on a later tick, once the read that took the -ERR has handled it.
                        EventLoop::delay(0.01, static function () use ($held): void {
                            $held->complete();
                        });
                    }

                    return $chunk;
                }

                // An idle socket keeps the event loop running; the client's read deadlines do not.
                $keepAlive = EventLoop::delay(30, static function (): void {});
                try {
                    $this->wake->getFuture()->await($cancellation);
                } finally {
                    EventLoop::cancel($keepAlive);
                }
            }
        });
    }

    public function close(): Future
    {
        $this->endSession();

        return Future::complete();
    }

    /**
     * Sends the live session an INFO, which the client takes with its next read; the connection stays open. With
     * $lameDuck it carries `ldm`, as the notice of a server that enters lame duck mode; with $anotherServer it names
     * one (`connect_urls`), as a server in a cluster does, in that notice and whenever the cluster's members change. A
     * lone server, or one with `no_advertise`, names none.
     */
    public function announce(bool $lameDuck, bool $anotherServer): void
    {
        $fields = ($lameDuck ? ',"ldm":true' : '') . ($anotherServer ? ',"connect_urls":["127.0.0.1:4333"]' : '');
        $this->send(str_replace('"headers":true', '"headers":true' . $fields, $this->info()));
    }

    /**
     * The closing form: the next write that contains $needle is answered with the limit -ERR alone, and the server
     * closes that connection 20 ms later; a connection the client opened in the meantime stays open. One-shot.
     */
    public function limitErrorAndCloseOnNextWriteContaining(string $needle): void
    {
        $this->errorAndCloseOnNextWriteContaining($needle, self::LIMIT_ERR);
    }

    /**
     * The same with another -ERR, such as "-ERR 'User Authentication Expired'", which nats-server sends at the expiry of
     * the JWT a connection logged in with before it closes that connection; a connection the client opened in the
     * meantime stays open. One-shot.
     */
    public function errorAndCloseOnNextWriteContaining(string $needle, string $error): void
    {
        $this->closeOn = $needle;
        $this->closeOnError = $error;
        $this->serverClose = new DeferredFuture();
    }

    /**
     * Completes 20 ms after the -ERR, once the server's close of that connection has run (nothing to close when the
     * client closed it first; see {@see limitErrorAndCloseOnNextWriteContaining()}).
     *
     * @return Future<null>
     */
    public function serverClose(): Future
    {
        if ($this->serverClose === null) {
            throw new \LogicException('No close was armed');
        }

        return $this->serverClose->getFuture();
    }

    /** How many times the client connected. */
    public function sessions(): int
    {
        return $this->session + 1;
    }

    /**
     * The fields of each CONNECT the server received, in order.
     *
     * @return list<array<string, mixed>>
     */
    public function connects(): array
    {
        return $this->connects;
    }

    public function peakSubscriptions(): int
    {
        return $this->peakSubscriptions;
    }

    /**
     * What the server received, in order, optionally in one session: "PING" for a PING written on its own, "SUB
     * <subject>", "REFUSED <subject>" right after a SUB it refused, "UNSUB <sid>", "PUBLISH <subject>", "PULL <inbox>"
     * and "ACK <payload>". A subject that is an inbox is shortened to its prefix: "_INBOX.JS.FETCH" for a pull's, "_INBOX"
     * for the request inbox.
     *
     * @return list<string>
     */
    public function received(?int $session = null): array
    {
        $lines = [];
        foreach ($this->received as $entry) {
            if ($session !== null && $entry['session'] !== $session) {
                continue;
            }

            $lines[] = trim($entry['op'] . ' ' . self::shorten($entry['subject']));
        }

        return $lines;
    }

    /**
     * The inbox of every pull the server received, in order.
     *
     * @return list<string>
     */
    public function pullInboxes(): array
    {
        $inboxes = [];
        foreach ($this->received as $entry) {
            if ($entry['op'] === 'PULL') {
                $inboxes[] = $entry['subject'];
            }
        }

        return $inboxes;
    }

    /**
     * @return list<array{subject: string, payload: string}>
     */
    public function acks(): array
    {
        return $this->acks;
    }

    /**
     * @param array{op: string, line: string, args: list<string>, payload: string} $frame
     */
    private function publish(array $frame): void
    {
        $args = $frame['args'];
        $subject = $args[0];
        $withReply = count($args) === ($frame['op'] === 'PUB' ? 3 : 4);
        $replyTo = $withReply ? $args[1] : null;
        $headerLength = $frame['op'] === 'HPUB' ? (int) $args[count($args) - 2] : 0;
        $headers = $frame['op'] === 'HPUB' ? substr($frame['payload'], 0, $headerLength) : null;
        $body = substr($frame['payload'], $headerLength);

        if (str_starts_with($subject, '$JS.ACK.')) {
            $this->record('ACK', $body);
            $this->acks[] = ['subject' => $subject, 'payload' => $body];
            if ($replyTo !== null) {
                $this->reply($replyTo, '');
            }

            return;
        }

        if ($subject === $this->pullSubject && $replyTo !== null) {
            $this->record('PULL', $replyTo);
            $this->pull($replyTo, $body);

            return;
        }

        $this->record('PUBLISH', $subject);
        if ($this->answersSetup && $replyTo !== null && ($subject === $this->streamCreateSubject || $subject === $this->consumerCreateSubject)) {
            $request = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            assert(is_array($request));
            $this->reply($replyTo, (string) json_encode($subject === $this->streamCreateSubject
                ? ['config' => $request, 'state' => ['messages' => count($this->stream)]]
                : ['stream_name' => $this->streamName, 'name' => $request['config']['durable_name'] ?? null, 'config' => $request['config'] ?? []]));

            return;
        }

        if ($this->answersSetup && $replyTo !== null && $subject === $this->streamInfoSubject) {
            $this->reply($replyTo, '{"error":{"code":404,"err_code":10059,"description":"stream not found"}}');

            return;
        }

        if ($subject === $this->accountInfoSubject && $replyTo !== null) {
            if ($this->accountInfoReply !== null) {
                $this->reply($replyTo, $this->accountInfoReply);
            }

            return;
        }

        if ($subject === $this->consumerInfoSubject && $replyTo !== null) {
            if ($this->refuseConsumerInfo) {
                $this->send(self::refusalOf($subject));
            } elseif ($this->consumerInfoReply !== null && $this->answersTheQuestion()) {
                $this->reply($replyTo, $this->consumerInfoReply);
            } elseif ($this->lameDuckOnConsumerInfo) {
                $this->send(str_replace('"headers":true', '"headers":true,"ldm":true', $this->info()));
            }

            return;
        }

        if ($subject === $this->topic && $replyTo !== null) {
            $this->stream[] = ['subject' => $subject, 'headers' => $headers, 'payload' => $body];
            $this->reply($replyTo, (string) json_encode(['stream' => $this->streamName, 'seq' => count($this->stream)]));
        }
    }

    /** Whether a CONSUMER.INFO request gets its reply: not while {@see $unansweredConsumerInfoQuestions} is left. */
    private function answersTheQuestion(): bool
    {
        if ($this->unansweredConsumerInfoQuestions > 0) {
            $this->unansweredConsumerInfoQuestions--;

            return false;
        }

        return true;
    }

    private function pull(string $inbox, string $request): void
    {
        $sid = array_search($inbox, $this->subscriptions, true);
        if ($sid === false) {
            return;
        }

        if ($this->pullsFindNoResponder) {
            $status = "NATS/1.0 503\r\n\r\n";
            $this->send(sprintf("HMSG %s %d %d %d\r\n%s\r\n", $inbox, $sid, strlen($status), strlen($status), $status));

            return;
        }

        $decoded = json_decode($request, true);
        $batch = is_array($decoded) && is_int($decoded['batch'] ?? null) ? $decoded['batch'] : 1;
        $sent = 0;
        while ($sent < $batch && $this->delivered < count($this->stream)) {
            $message = $this->stream[$this->delivered];
            $this->delivered++;
            $sent++;
            $ackSubject = sprintf(
                '$JS.ACK.%s.%s.1.%d.%d.%d.%d',
                $this->streamName,
                substr($this->pullSubject, strrpos($this->pullSubject, '.') + 1),
                $this->delivered,
                $this->delivered,
                1_700_000_000_000_000_000 + $this->delivered,
                count($this->stream) - $this->delivered,
            );
            if ($message['headers'] === null) {
                $this->send(sprintf("MSG %s %d %s %d\r\n%s\r\n", $message['subject'], $sid, $ackSubject, strlen($message['payload']), $message['payload']));
            } else {
                $total = strlen($message['headers']) + strlen($message['payload']);
                $this->send(sprintf("HMSG %s %d %s %d %d\r\n%s%s\r\n", $message['subject'], $sid, $ackSubject, strlen($message['headers']), $total, $message['headers'], $message['payload']));
            }
        }

        if ($sent < $batch) {
            $status = "NATS/1.0 408 Request Timeout\r\n\r\n";
            $this->send(sprintf("HMSG %s %d %d %d\r\n%s\r\n", $inbox, $sid, strlen($status), strlen($status), $status));
        }
    }

    /** A reply on the subscription that covers $replyTo: the exact subject, or a "<base>.*" wildcard. */
    private function reply(string $replyTo, string $payload): void
    {
        foreach ($this->subscriptions as $sid => $subject) {
            $base = substr($subject, 0, -1);
            $covered = $subject === $replyTo
                || (str_ends_with($subject, '.*') && str_starts_with($replyTo, $base) && !str_contains(substr($replyTo, strlen($base)), '.'));
            if ($covered) {
                $this->send(sprintf("MSG %s %d %d\r\n%s\r\n", $replyTo, $sid, strlen($payload), $payload));

                return;
            }
        }
    }

    /** The INFO the server sends when a session starts, with its version. */
    private function info(): string
    {
        return sprintf(self::INFO, $this->version);
    }

    /** The -ERR nats-server answers a publish to $subject with when the user may not publish to it. */
    private static function refusalOf(string $subject): string
    {
        return "-ERR 'Permissions Violation for Publish to \"" . $subject . "\"'\r\n";
    }

    private function record(string $op, string $subject): void
    {
        $this->received[] = ['session' => $this->session, 'op' => $op, 'subject' => $subject];
    }

    private static function shorten(string $subject): string
    {
        if (str_starts_with($subject, '_INBOX.JS.FETCH.')) {
            return '_INBOX.JS.FETCH';
        }

        return str_starts_with($subject, '_INBOX.') ? '_INBOX' : $subject;
    }

    private function send(string $chunk): void
    {
        $this->reads[] = $chunk;
        $this->wakeReaders();
    }

    private function endSession(): void
    {
        $this->live = false;
        $this->reads = [];
        $this->subscriptions = [];
        $this->wakeReaders();
    }

    private function wakeReaders(): void
    {
        $wake = $this->wake;
        $this->wake = new DeferredFuture();
        $wake->complete();
    }

    /**
     * Splits client bytes into frames: the control line, its operation and arguments, and for PUB and HPUB the payload
     * bytes (for HPUB, headers and body together).
     *
     * @return list<array{op: string, line: string, args: list<string>, payload: string}>
     */
    private static function parseClientFrames(string $bytes): array
    {
        $frames = [];
        $offset = 0;
        $length = strlen($bytes);

        while ($offset < $length) {
            $end = strpos($bytes, "\r\n", $offset);
            if ($end === false) {
                break;
            }

            $line = substr($bytes, $offset, $end - $offset);
            $offset = $end + 2;
            $parts = explode(' ', $line);
            $op = strtoupper($parts[0]);
            $args = array_values(array_slice($parts, 1));

            $payload = '';
            if (($op === 'PUB' || $op === 'HPUB') && $args !== []) {
                $size = (int) $args[count($args) - 1];
                $payload = substr($bytes, $offset, $size);
                $offset += $size + 2;
            }

            $frames[] = ['op' => $op, 'line' => $line, 'args' => $args, 'payload' => $payload];
        }

        return $frames;
    }
}
