<?php

/**
 * Empty message bodies - a serializer may encode a message to an empty body. Protobuf does so for a message whose
 * fields all have their default value: the class then travels in a header, and there is nothing left to write. The
 * serializer here does the same with PHP alone. Up to 5.18.2 the transport TERMed every message with an empty body
 * without giving it to decode(), so a worker dropped it, and all() did not list it (#245).
 *
 * 1. Three messages on a work-queue stream, two of them with an empty body: all() lists three, get() receives three,
 *    each is acknowledged, and the stream is left empty.
 * 2. The one empty body that is no message of the application: the marker a NATS 2.11 or later server stores when
 *    the max age of a stream with `subject_delete_marker_ttl` removes the last message of a subject (ADR-43), an empty
 *    body with a `Nats-Marker-Reason` header. The transport does not list it, and get() TERMs it without decoding it.
 *    An older server stores none, so this part is left out there.
 *
 * Mirrors the README "Creating Custom Serializers" paragraph "What decode() receives". Needs the test server
 * (composer nats:start). Run: php examples/empty-body.php
 */

declare(strict_types=1);

require __DIR__ . '/_retry_via.php';

use IDCT\NATS\Core\NatsHeaders;
use IDCT\NATS\JetStream\JetStreamContext;
use IDCT\NatsMessenger\NatsTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/** A message whose only field has a default value. */
final class ShardAssigned
{
    public function __construct(public readonly int $shard = 0)
    {
    }
}

/**
 * Encodes a ShardAssigned as Protobuf would: the class in a header, and a field that has its default value left out,
 * so that shard 0 is an empty body.
 */
final class DefaultOmittingSerializer implements SerializerInterface
{
    public function encode(Envelope $envelope): array
    {
        $message = $envelope->getMessage();
        assert($message instanceof ShardAssigned);

        return [
            'body' => $message->shard === 0 ? '' : (string) $message->shard,
            'headers' => ['type' => ShardAssigned::class],
        ];
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $headers = $encodedEnvelope['headers'] ?? null;
        $body = $encodedEnvelope['body'] ?? null;
        if (!is_array($headers) || ($headers['type'] ?? null) !== ShardAssigned::class || !is_string($body)) {
            throw new MessageDecodingFailedException('Not a ShardAssigned message.');
        }

        return new Envelope(new ShardAssigned((int) $body));
    }
}

/**
 * @param iterable<Envelope> $envelopes
 *
 * @return list<int> the shard of each, -1 for one that is no ShardAssigned
 */
$shardsOf = static function (iterable $envelopes): array {
    $shards = [];
    foreach ($envelopes as $envelope) {
        $message = $envelope->getMessage();
        $shards[] = $message instanceof ShardAssigned ? $message->shard : -1;
    }

    return $shards;
};

$transportOn = static fn (string $stream, string $query): NatsTransport => new NatsTransport(exampleDsn($stream, $query), ['max_batch_timeout' => 0.2], new DefaultOmittingSerializer());

// 1. Empty bodies that are messages.
$stream = exampleStream('empty_body');
$transport = $transportOn($stream, 'stream_retention=workqueue');
try {
    $transport->setup();
    foreach ([0, 1, 0] as $shard) {
        $transport->send(new Envelope(new ShardAssigned($shard)));
    }
    assertExpected('messages waiting', 3, $transport->getMessageCount());
    assertExpected('the shards all() lists', [0, 1, 0], $shardsOf($transport->all()));

    $received = [];
    $deadline = deadlineIn(10.0);
    while (count($received) < 3 && microtime(true) < $deadline) {
        foreach ($transport->get() as $envelope) {
            $received = [...$received, ...$shardsOf([$envelope])];
            $transport->ack($envelope);
        }
    }
    assertExpected('the shards received', [0, 1, 0], $received);
    // The ACK is a write that waits for no reply.
    waitUntil('the acknowledged messages to leave the work-queue stream', 10, static fn (): bool => storedMessages($stream) === 0);
} finally {
    $transport->close();
    deleteExampleStream($stream);
}

$version = serverVersion();
if (version_compare($version, '2.11', '<')) {
    printf("OK empty-body: on NATS %s, three messages, two of them with an empty body, were listed by all(), received and acknowledged\n", $version);
    exit(0);
}

// 2. An empty body that is a marker. The transport has no option for subject_delete_marker_ttl: the stream is created
// with it first, and setup() keeps it.
$stream = exampleStream('empty_body_marker');
withJetStream($stream, static function (JetStreamContext $jetStream) use ($stream): void {
    $jetStream->createStream($stream, [$stream . '.messages'], ['max_age' => 1_000_000_000, 'subject_delete_marker_ttl' => 60_000_000_000])->await();
});
$transport = $transportOn($stream, 'stream_max_age=1');
try {
    $transport->setup();
    $transport->send(new Envelope(new ShardAssigned(1)));

    // The max age removes the message, and the server stores the marker in its place, as sequence 2.
    waitUntil('the server to store a marker', 10, static fn (): bool => withJetStream($stream, static function (JetStreamContext $jetStream) use ($stream): bool {
        $state = $jetStream->getStream($stream)->await()->raw['state'] ?? [];

        return is_array($state) && ($state['last_seq'] ?? null) === 2;
    }));
    $marker = withJetStream($stream, static fn (JetStreamContext $jetStream) => $jetStream->getStreamMessage($stream, 2)->await());
    assertExpected(
        "the marker's body and reason",
        ['', 'MaxAge'],
        [$marker->payload, NatsHeaders::get(NatsHeaders::fromWireBlock($marker->rawHeaders), 'Nats-Marker-Reason')],
    );
    assertExpected('messages waiting, the marker', 1, $transport->getMessageCount());

    assertExpected('what all() lists', [], $shardsOf($transport->all()));
    assertExpected('what get() gives', [], $shardsOf($transport->get()));
    // The TERM is a write that waits for no reply.
    waitUntil('nothing to be left waiting', 10, static fn (): bool => $transport->getMessageCount() === 0);
} finally {
    $transport->close();
    deleteExampleStream($stream);
}

printf("OK empty-body: on NATS %s, three messages, two of them with an empty body, were listed by all(), received and acknowledged; the marker the server stored for an expired message was not listed, and get() TERMed it without decoding it\n", $version);
