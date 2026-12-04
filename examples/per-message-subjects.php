<?php

/**
 * Per-message subjects - the topic in the DSN is where a message goes by default, a `NatsSubjectStamp` publishes
 * one message to a subject of its own, and `additional_subjects` lists the patterns those subjects fall under. The
 * stream stores them, and the transport's one durable consumer reads them next to the topic.
 *
 * 1. A transport with `additional_subjects` set to `<stream>.orders.updated.>`: `setup()` adds the pattern to the
 *    stream's subjects and gives the consumer `filter_subjects` with the topic and the pattern. A message sent to
 *    the topic and one stamped for `<stream>.orders.updated.42` are both received through that one consumer, in
 *    the order they were sent, each with the subject it arrived on in its `NatsReceivedSubjectStamp`.
 * 2. Symfony's Worker with its retry listener (`retry_via: copy`, the default), over a stamped message whose handler
 *    fails once. The stamp is not sent with the message, and the retry copy Symfony sends goes back to the subject
 *    the message arrived on, not to the topic: the stream holds the message and its copy on the stamped subject, and
 *    the second run, at retry count 1, handles it. With `deduplicate: true` the copy's `Nats-Msg-Id` names that
 *    subject too: `<id>:<subject>:1`, after the original's `<id>:<subject>:0`.
 *
 * `filter_subjects` needs NATS 2.10 or later. On an older server `setup()` creates the stream and refuses
 * `additional_subjects` before it touches the consumer, and that refusal is what this example shows there.
 *
 * Mirrors the README section "Per-Message Subjects". Needs the test server (composer nats:start).
 * Run: php examples/per-message-subjects.php
 */

declare(strict_types=1);

require __DIR__ . '/_retry_via.php';

use IDCT\NATS\Core\NatsHeaders;
use IDCT\NATS\Exception\JetStreamException;
use IDCT\NATS\JetStream\JetStreamContext;
use IDCT\NatsMessenger\Options\NatsTransportConfigurationBuilder;
use IDCT\NatsMessenger\Stamp\NatsReceivedSubjectStamp;
use IDCT\NatsMessenger\Stamp\NatsSubjectStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;

/**
 * How many messages the stream stores on each subject.
 *
 * @return array<string, int>
 */
function messagesBySubject(string $stream): array
{
    $client = (new NatsTransportConfigurationBuilder())->build(exampleDsn($stream))->client;
    $client->connect()->await();

    try {
        $reply = $client->request('$JS.API.STREAM.INFO.' . $stream, json_encode(['subjects_filter' => '>'], JSON_THROW_ON_ERROR))->await();
    } finally {
        $client->disconnect()->await();
    }

    $info = json_decode($reply->payload, true, 512, JSON_THROW_ON_ERROR);
    $subjects = is_array($info) && is_array($info['state'] ?? null) ? ($info['state']['subjects'] ?? []) : [];
    $counts = [];
    foreach (is_array($subjects) ? $subjects : [] as $subject => $count) {
        $counts[(string) $subject] = (int) $count;
    }
    ksort($counts);

    return $counts;
}

/**
 * The subject and the Nats-Msg-Id of the message the stream stores at $sequence.
 *
 * @return array{subject: string, id: ?string}
 */
function storedSubjectAndId(string $stream, int $sequence): array
{
    return withJetStream($stream, static function (JetStreamContext $jetStream) use ($stream, $sequence): array {
        $message = $jetStream->getStreamMessage($stream, $sequence)->await();

        return [
            'subject' => $message->subject,
            'id' => NatsHeaders::get(NatsHeaders::fromWireBlock($message->rawHeaders), 'Nats-Msg-Id'),
        ];
    });
}

$version = serverVersion();

if (version_compare($version, '2.10', '<')) {
    // The stream the JetStream returns decides: a 2.9 stream has no `compression` in its config. setup() creates the
    // stream, with the pattern, and refuses before the consumer, which such a server would leave without a filter.
    $stream = exampleStream('subjects');
    $pattern = $stream . '.orders.updated.>';
    $transport = retryTransport($stream, 'additional_subjects=' . $pattern);
    $refusal = '';
    try {
        $transport->setup();
    } catch (RuntimeException $refused) {
        $refusal = $refused->getMessage();
    } finally {
        $transport->close();
    }
    $streamSubjects = null;
    $consumerExists = null;
    try {
        [$streamSubjects, $consumerExists] = withJetStream($stream, static function (JetStreamContext $jetStream) use ($stream): array {
            $config = $jetStream->getStream($stream)->await()->raw['config'] ?? [];
            try {
                $jetStream->getConsumer($stream, 'client')->await();
                $consumer = true;
            } catch (JetStreamException $missing) {
                if ($missing->getCode() !== 404) {
                    throw $missing;
                }
                $consumer = false;
            }

            return [is_array($config) ? ($config['subjects'] ?? null) : null, $consumer];
        });
        deleteExampleStream($stream);
    } catch (JetStreamException) {
        // No stream: $streamSubjects stays null, and the check below says so.
    }
    if (!str_contains($refusal, "The 'additional_subjects' option requires NATS Server >= 2.10") || $streamSubjects !== [$stream . '.messages', $pattern] || $consumerExists !== false) {
        throw new RuntimeException(sprintf(
            'expected setup() to create the stream with the pattern and to refuse additional_subjects before the consumer on NATS %s; it said "%s", the stream\'s subjects are %s, and the consumer %s',
            $version,
            $refusal,
            json_encode($streamSubjects),
            $consumerExists === null ? 'was not read' : ($consumerExists ? 'exists' : 'does not exist'),
        ));
    }

    printf("OK per-message-subjects: on NATS %s, which has no filter_subjects, setup() created the stream with the pattern and refused additional_subjects before the consumer, creating none. The refusal:\n    %s\n", $version, $refusal);
    exit(0);
}

$lines = [];

// 1. A message to the topic and a stamped one, through the one consumer.
$stream = exampleStream('subjects');
$topic = $stream . '.messages';
$pattern = $stream . '.orders.updated.>';
$stamped = $stream . '.orders.updated.42';
$transport = retryTransport($stream, 'additional_subjects=' . $pattern);
try {
    $transport->setup();
    [$streamSubjects, $filters] = withJetStream($stream, static function (JetStreamContext $jetStream) use ($stream): array {
        $streamConfig = $jetStream->getStream($stream)->await()->raw['config'] ?? [];
        $consumerConfig = $jetStream->getConsumer($stream, 'client')->await()->raw['config'] ?? [];

        return [
            is_array($streamConfig) ? ($streamConfig['subjects'] ?? null) : null,
            is_array($consumerConfig) ? ($consumerConfig['filter_subjects'] ?? null) : null,
        ];
    });
    assertExpected("the stream's subjects", [$topic, $pattern], $streamSubjects);
    assertExpected("the consumer's filter_subjects", [$topic, $pattern], $filters);

    $transport->send(new Envelope(new ExampleMessage('order 41 placed')));
    $transport->send(new Envelope(new ExampleMessage('order 42 updated'), [new NatsSubjectStamp($stamped)]));

    $received = receiveFor($transport, 1.0);
    assertExpected(
        'the messages received, in order',
        ['order 41 placed', 'order 42 updated'],
        array_map(static fn (array $one): string => $one['envelope']->getMessage() instanceof ExampleMessage ? $one['envelope']->getMessage()->text : '?', $received),
    );
    assertExpected(
        'the subject each arrived on (NatsReceivedSubjectStamp)',
        [$topic, $stamped],
        array_map(static fn (array $one): ?string => $one['envelope']->last(NatsReceivedSubjectStamp::class)?->subject, $received),
    );
    assertExpected('the messages the stream stores on each subject', [$topic => 1, $stamped => 1], messagesBySubject($stream));
    assertExpected('deliveries that wait for an acknowledgement', 0, consumerCounts($stream)['ackPending']);

    $lines[] = 'setup() put the pattern orders.updated.> on the stream and, with the topic, on the consumer\'s filter_subjects; a message sent to the topic and one stamped for orders.updated.42 were received through that one consumer in the order sent, each with the subject it arrived on';
} finally {
    $transport->close();
    deleteExampleStream($stream);
}

// 2. Symfony's retry of a stamped message goes back to its subject.
$stream = exampleStream('subjects');
$topic = $stream . '.messages';
$stamped = $stream . '.orders.updated.7';
$transport = retryTransport($stream, 'additional_subjects=' . $stream . '.orders.updated.>&deduplicate=true');
try {
    $transport->setup();
    $transport->send(new Envelope(new ExampleMessage('order 7 updated'), [new NatsSubjectStamp($stamped)]));

    $run = runWorker(
        $transport,
        new MultiplierRetryStrategy(2, 100, 1, 0, 0.0),
        static function (ExampleMessage $message, WorkerRun $run): void {
            if (count($run->received) === 1) {
                throw new RuntimeException('the stock service did not answer');
            }
        },
        static fn (WorkerRun $run): bool => $run->handled !== [] || in_array(false, $run->willRetry, true),
        quiet: 0.5,
    );

    assertExpected('the retry count of each run', [0, 1], $run->retryCounts());
    assertExpected('willRetry() of the failure', [true], $run->willRetry);
    assertExpected('messages handled', ['order 7 updated'], array_map(static fn (array $handled): string => $handled['text'], $run->handled));
    assertExpected('copies in the failure transport', 0, $run->failureCopies());
    assertExpected('the messages the stream stores on each subject: the message and its retry copy, on the stamped subject', [$stamped => 2], messagesBySubject($stream));
    assertExpected('deliveries that wait for an acknowledgement', 0, consumerCounts($stream)['ackPending']);

    $original = storedSubjectAndId($stream, 1);
    $copy = storedSubjectAndId($stream, 2);
    assertExpected('the subject of the retry copy', $stamped, $copy['subject']);
    $id = explode(':', (string) $original['id'])[0];
    assertExpected("the original's Nats-Msg-Id", $id . ':' . $stamped . ':0', $original['id']);
    assertExpected("the retry copy's Nats-Msg-Id", $id . ':' . $stamped . ':1', $copy['id']);

    $lines[] = "a stamped message whose handler failed once was retried by Symfony through a copy on the subject it arrived on, not on the topic: the stream holds both on orders.updated.7, the copy's Nats-Msg-Id names that subject (<id>:<stream>.orders.updated.7:1), and the second run, at retry count 1, handled it";
} finally {
    $transport->close();
    deleteExampleStream($stream);
}

printf("OK per-message-subjects: on NATS %s, the topic and the stamped subjects went through one consumer, and a retry kept its subject:\n", $version);
foreach ($lines as $line) {
    echo '    ', $line, "\n";
}
