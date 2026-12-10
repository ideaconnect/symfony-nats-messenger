<?php

/**
 * Delayed messages - with `scheduled_messages: true`, a message sent with a DelayStamp is held by the NATS server
 * and delivered when its time has come. That needs NATS 2.12 or later, and on an older server the transport
 * refuses to schedule instead of losing the message (5.9.0).
 *
 * A server before 2.12 has no message schedules, and says nothing about it: it accepts the stream's setting and
 * ignores it, and a message published with a schedule is stored on its delayed subject and never delivered. So
 * the transport reads the version the server gave when the connection opened. Up to 5.8.1 the setup succeeded on
 * such a server, and every delayed message was lost that way, Symfony's retry copies among them.
 *
 * The example reads the server's version and shows what applies to it:
 *
 * - On NATS 2.12 and later, a message sent with a delay of 1.5 s arrives 1.5 to 2.5 s later: the server delivers
 *   at whole seconds, and the transport rounds up, so that a message is never early.
 * - On NATS 2.12 and later, a stream with interest retention stores nothing published to a subject no consumer has
 *   interest in, the delayed subjects included, so setup() refuses `scheduled_messages` there (5.9.1), before it
 *   creates the stream. With the stream made by hand and a consumer on the delayed subjects that nobody pulls from,
 *   setup() goes on and the delayed message arrives. Up to 5.9.0 the setup passed, and every delayed message on such
 *   a stream was lost, Symfony's retry copies among them.
 * - On NATS 2.12 and later, with `stream_max_age: 3`: a waiting delayed message is a message of the stream, which
 *   removes it once it is 3 s old, before it is due (#218). So the send of a message with a delay of 6 s is refused
 *   and stores nothing, one with 2 s, the longest delay that fits (`stream_max_age` less a second), arrives 2 to 3 s
 *   later, and Symfony's retry copy of 10 s, under Symfony's own Worker, waits 2 s instead, with one warning. Up to
 *   5.18.1 both long ones were acknowledged and then lost.
 * - On an older server, setup() with `scheduled_messages` is refused and creates no stream. On a stream that was
 *   set up without the option, the send of a delayed message is refused too, and stores nothing.
 *
 * On both, a message without a delay is delivered at once.
 *
 * For Symfony's retry delays on a server without schedules, use `retry_via: nak` (examples/retry-via-nak.php).
 *
 * Mirrors the README "Delayed / Scheduled Messages" section. Needs the test server (composer nats:start).
 * Run: php examples/delayed-messages.php
 */

declare(strict_types=1);

require __DIR__ . '/_retry_via.php';

use IDCT\NATS\Exception\JetStreamException;
use IDCT\NATS\JetStream\Configuration\ConsumerConfiguration;
use IDCT\NATS\JetStream\Configuration\StreamConfiguration;
use IDCT\NATS\JetStream\Enum\AckPolicy;
use IDCT\NATS\JetStream\Enum\RetentionPolicy;
use IDCT\NATS\JetStream\JetStreamContext;
use IDCT\NatsMessenger\NatsTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

$transportOn = static fn (string $stream, string $query): NatsTransport => new NatsTransport(exampleDsn($stream, $query), ['max_batch_timeout' => 0.2], new PhpSerializer());

/**
 * Receives through the transport until $count messages arrived, or $seconds passed, acknowledging each.
 *
 * @return list<array{text: string, after: float}> each message, with the seconds since $since
 */
$receive = static function (NatsTransport $transport, int $count, float $since, float $seconds): array {
    $arrived = [];
    $deadline = microtime(true) + $seconds;
    while (count($arrived) < $count && microtime(true) < $deadline) {
        foreach ($transport->get() as $envelope) {
            $message = $envelope->getMessage();
            $arrived[] = ['text' => $message instanceof ExampleMessage ? $message->text : '?', 'after' => microtime(true) - $since];
            $transport->ack($envelope);
        }
    }

    return $arrived;
};

$version = serverVersion();
$stream = exampleStream('delayed');

if (serverHasMessageSchedules()) {
    $transport = $transportOn($stream, 'scheduled_messages=true');
    try {
        $transport->setup();

        $sentAt = microtime(true);
        $transport->send(new Envelope(new ExampleMessage('in a moment'), [new DelayStamp(1500)]));
        $transport->send(new Envelope(new ExampleMessage('now')));
        $arrived = $receive($transport, 2, $sentAt, 8.0);

        $texts = array_map(static fn (array $message): string => $message['text'], $arrived);
        if ($texts !== ['now', 'in a moment'] || $arrived[0]['after'] >= 1.0 || $arrived[1]['after'] < 1.45 || $arrived[1]['after'] >= 5.0) {
            throw new RuntimeException(sprintf('expected the message without a delay at once and the delayed one 1.5 to 2.5 s after it was sent; got %s', json_encode($arrived)));
        }

        printf(
            "OK delayed-messages: on NATS %s, which has message schedules, a message sent with a delay of 1.5 s arrived %.2f s later, and one without a delay %.2f s later\n",
            $version,
            $arrived[1]['after'],
            $arrived[0]['after'],
        );
    } finally {
        $transport->close();
        deleteExampleStream($stream);
    }

    // A stream with interest retention: refused until a consumer has interest in the delayed subjects.
    $stream = exampleStream('delayed_interest');
    $query = 'scheduled_messages=true&stream_retention=interest';
    $transport = $transportOn($stream, $query);
    try {
        $refusal = '';
        try {
            $transport->setup();
        } catch (RuntimeException $refused) {
            $refusal = $refused->getMessage();
        }
        if (!str_contains($refusal, 'the stream has interest retention and no consumer has interest in')) {
            throw new RuntimeException('expected setup() to refuse scheduled_messages on an interest stream nothing has interest in, it said: ' . $refusal);
        }
        // Refused before it was created: NATS never turns a stream's schedules off once a write turned them on.
        $created = withJetStream($stream, static function (JetStreamContext $jetStream) use ($stream): bool {
            try {
                $jetStream->getStream($stream)->await();

                return true;
            } catch (JetStreamException) {
                return false;
            }
        });
        if ($created) {
            throw new RuntimeException('expected the refused setup() to leave no stream behind');
        }

        // The stream made by hand, with the delayed subjects, and the pinning consumer of NATS ADR-51: durable, on the
        // delayed subjects, and nobody pulls from it. setup() then turns the stream's schedules on.
        withJetStream($stream, static function (JetStreamContext $jetStream) use ($stream): void {
            $jetStream->addStream(StreamConfiguration::create($stream)
                ->subjects($stream . '.messages', $stream . '.messages.delayed.>')
                ->retention(RetentionPolicy::Interest))->await();
            $jetStream->addConsumer($stream, ConsumerConfiguration::create()
                ->durable('delayed_pin')
                ->filterSubject($stream . '.messages.delayed.>')
                ->ackPolicy(AckPolicy::Explicit))->await();
        });
        $transport = $transportOn($stream, $query);
        $transport->setup();

        $sentAt = microtime(true);
        $transport->send(new Envelope(new ExampleMessage('in a moment, on an interest stream'), [new DelayStamp(1500)]));
        $arrived = $receive($transport, 1, $sentAt, 8.0);
        if (count($arrived) !== 1 || $arrived[0]['after'] < 1.45 || $arrived[0]['after'] >= 5.0) {
            throw new RuntimeException('expected the delayed message on the interest stream 1.5 to 2.5 s after it was sent; got ' . json_encode($arrived));
        }

        printf(
            "OK delayed-messages: on a stream with interest retention, setup() refused scheduled_messages while no consumer had interest in the delayed subjects; with a consumer on them that nobody pulls from it went on, and a message sent with a delay of 1.5 s arrived %.2f s later. The refusal:\n    %s\n",
            $arrived[0]['after'],
            $refusal,
        );
    } finally {
        $transport->close();
        deleteExampleStream($stream);
    }

    // A stream that keeps its messages 3 s: a waiting delayed message is one of them, so a delay must stay at least a
    // second below stream_max_age (#218).
    $stream = exampleStream('delayed_max_age');
    $logger = new ExampleLogger();
    $transport = retryTransport($stream, 'scheduled_messages=true&stream_max_age=3', $logger);
    try {
        $transport->setup();

        // An application's own delayed message that does not fit is refused, before anything is published.
        $tooLong = '';
        try {
            $transport->send(new Envelope(new ExampleMessage('in 6 s'), [new DelayStamp(6000)]));
        } catch (TransportException $refused) {
            $tooLong = $refused->getMessage();
        }
        assertExpected('the refusal of a delay of 6 s on a stream that keeps its messages 3 s', true, str_contains($tooLong, 'its delay of 6000 ms does not fit stream_max_age (3 s)'));
        assertExpected('messages in the stream after the refused send', 0, storedMessages($stream));

        // The longest delay that fits: stream_max_age less a second.
        $sentAt = microtime(true);
        $transport->send(new Envelope(new ExampleMessage('in 2 s'), [new DelayStamp(2000)]));
        $arrived = $receive($transport, 1, $sentAt, 8.0);
        assertExpected('the message sent with a delay of 2 s', ['in 2 s'], array_map(static fn (array $message): string => $message['text'], $arrived));
        assertSecondsBetween('the message sent with a delay of 2 s', $arrived[0]['after'], 1.95, 5.0);

        // Symfony's retry copy of 10 s, under Symfony's own Worker: cut to 2 s, with one warning.
        $transport->send(new Envelope(new ExampleMessage('fails once')));
        $run = runWorker(
            $transport,
            new MultiplierRetryStrategy(1, 10000, 1, 0, 0.0),
            static function (ExampleMessage $message, WorkerRun $run): void {
                if (count($run->received) === 1) {
                    throw new RuntimeException('the payment provider did not answer');
                }
            },
            static fn (WorkerRun $run): bool => $run->handled !== [],
            seconds: 15.0,
        );
        assertExpected('the retry count of each run', [0, 1], $run->retryCounts());
        assertSecondsBetween('the retry, a copy of 10 s cut to 2 s', $run->gaps()[0], 1.95, 5.0);
        assertExpected('copies in the failure transport', 0, $run->failureCopies());
        $warnings = warningsLogged($logger);
        assertExpected(
            'the warning that the retry waits 2000 ms instead of 10000 ms',
            1,
            count(array_filter($warnings, static fn (string $line): bool => str_contains($line, "Symfony's retry asked for a delay of 10000 ms") && str_contains($line, 'The retry waits 2000 ms instead'))),
        );

        printf(
            "OK delayed-messages: on a stream with stream_max_age 3 s, the send of a message with a delay of 6 s was refused and stored nothing, one with 2 s arrived %.2f s later, and Symfony's retry copy of 10 s waited %.2f s, cut to stream_max_age less a second. The refusal and the warning:\n    %s\n",
            $arrived[0]['after'],
            $run->gaps()[0],
            $tooLong,
        );
        foreach ($warnings as $line) {
            echo '    ', $line, "\n";
        }
    } finally {
        $transport->close();
        deleteExampleStream($stream);
    }

    exit(0);
}

// A server without message schedules: setup() refuses the option, before it creates anything.
$refusal = '';
$scheduling = $transportOn($stream, 'scheduled_messages=true');
try {
    $scheduling->setup();
} catch (RuntimeException $refused) {
    $refusal = $refused->getMessage();
}
$streamExists = withJetStream($stream, static function (JetStreamContext $jetStream) use ($stream): bool {
    try {
        $jetStream->getStream($stream)->await();

        return true;
    } catch (Throwable) {
        return false;
    }
});
if ($streamExists) {
    deleteExampleStream($stream);
}
if (!str_contains($refusal, "The 'scheduled_messages' option requires NATS Server >= 2.12") || $streamExists) {
    throw new RuntimeException(sprintf('expected setup() to refuse scheduled_messages on NATS %s and to create no stream; it said "%s", and the stream %s', $version, $refusal, $streamExists ? 'exists' : 'does not exist'));
}

// A stream set up without the option, as another transport of the application may have left it: the send of a
// delayed message is refused, and nothing is stored that the server would never deliver.
$plain = $transportOn($stream, '');
try {
    $plain->setup();

    $sendRefusal = '';
    try {
        $scheduling->send(new Envelope(new ExampleMessage('in a moment'), [new DelayStamp(1500)]));
    } catch (TransportException $refused) {
        $sendRefusal = $refused->getMessage();
    }
    $storedAfterTheDelayedSend = storedMessages($stream);

    $sentAt = microtime(true);
    $scheduling->send(new Envelope(new ExampleMessage('now')));
    $arrived = $receive($plain, 1, $sentAt, 5.0);

    if (!str_contains($sendRefusal, 'The delayed message was not sent') || $storedAfterTheDelayedSend !== 0 || count($arrived) !== 1 || $arrived[0]['text'] !== 'now') {
        throw new RuntimeException(sprintf('expected the delayed send to be refused and to store nothing, and the send without a delay to arrive; it said "%s", %d stored, arrived: %s', $sendRefusal, $storedAfterTheDelayedSend, json_encode($arrived)));
    }

    printf(
        "OK delayed-messages: on NATS %s, which has no message schedules, setup() refused scheduled_messages and created no stream, the send of a delayed message was refused and stored nothing, and a message without a delay arrived %.2f s later. The refusal:\n    %s\n",
        $version,
        $arrived[0]['after'],
        $sendRefusal,
    );
} finally {
    $scheduling->close();
    $plain->close();
    deleteExampleStream($stream);
}
