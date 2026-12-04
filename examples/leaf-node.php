<?php

/**
 * A transport on a leaf node - the JetStream of the hub, through a leaf node without JetStream of its own.
 *
 * The hub runs JetStream under the domain "hub" (tests/nats/nats-hub.conf), and the leaf node connected to it has no
 * JetStream (tests/nats/nats-leaf.conf). A JetStream API request on the leaf node gets no responder under $JS.API., so a
 * transport there without jetstream_domain cannot set up. With jetstream_domain: hub its requests go to $JS.hub.API.,
 * which the leaf node forwards to the hub: setup(), sending, the message count, receiving and acknowledging all work,
 * and the stream lives on the hub.
 *
 * Mirrors the README "JetStream Domains and Leaf Nodes" section.
 * Needs the hub and the leaf node test servers (composer nats:start). Run: php examples/leaf-node.php
 */

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use IDCT\NATS\Connection\NatsOptions;
use IDCT\NATS\Core\NatsClient;
use IDCT\NatsMessenger\NatsTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

const LEAF_NODE_PORT = 4231;
const HUB_PORT = 4232;

requireLoginServer('leaf-node', LEAF_NODE_PORT);
requireLoginServer('leaf-node', HUB_PORT);

/** A client on one of the two servers, connected. */
function leafNodeExampleClient(int $port): NatsClient
{
    $client = new NatsClient(new NatsOptions(servers: [sprintf('nats://127.0.0.1:%d', $port)], connectTimeoutMs: 5000));
    $client->connect()->await();

    return $client;
}

// The leaf node listens before its link to the hub is up: wait until a client on it reaches the hub's JetStream.
waitUntil('the leaf node to reach the JetStream of the hub', 30, static function (): bool {
    $client = leafNodeExampleClient(LEAF_NODE_PORT);
    try {
        return answersJetStream($client->jetStream(domain: 'hub'));
    } finally {
        $client->disconnect()->await();
    }
});

$stream = exampleStream('leaf_node');

// Without the option the transport asks the leaf node's own JetStream API, which nothing answers.
$withoutTheDomain = new NatsTransport(loginDsn(LEAF_NODE_PORT, $stream), [], new PhpSerializer());
try {
    $withoutTheDomain->setup();
    throw new RuntimeException('setup() on the leaf node without jetstream_domain worked');
} catch (\RuntimeException $refused) {
    $expected = sprintf('No JetStream responder for subject $JS.API.STREAM.INFO.%s', $stream);
    if (!str_contains($refused->getMessage(), $expected)) {
        throw $refused;
    }
} finally {
    $withoutTheDomain->close();
}

$transport = new NatsTransport(loginDsn(LEAF_NODE_PORT, $stream), ['jetstream_domain' => 'hub'], new PhpSerializer());
try {
    $transport->setup();
    $transport->send(new Envelope(new ExampleMessage('one')));
    $transport->send(new Envelope(new ExampleMessage('two')));
    $waiting = $transport->getMessageCount();

    $received = [];
    while (count($received) < 2) {
        $envelopes = iterator_to_array($transport->get(), false);
        if ($envelopes === []) {
            throw new RuntimeException(sprintf('get() came back empty after %d of 2 messages', count($received)));
        }
        foreach ($envelopes as $envelope) {
            $message = $envelope->getMessage();
            $received[] = $message instanceof ExampleMessage ? $message->text : get_debug_type($message);
            $transport->ack($envelope);
        }
    }
    // Nothing waits for a plain ACK, so the hub can still count a message for a moment after ack() returned. A lost
    // ACK keeps it counted for good.
    waitUntil('the hub to count both messages as acknowledged', 10, static fn (): bool => $transport->getMessageCount() === 0);
    $left = $transport->getMessageCount();

    // The stream is the hub's: a client on the hub itself sees it, with no domain at all.
    $hub = leafNodeExampleClient(HUB_PORT);
    try {
        $onTheHub = $hub->jetStream()->getStream($stream)->await()->raw['state']['messages'] ?? null;
    } finally {
        $hub->disconnect()->await();
    }

    if ($waiting !== 2 || $received !== ['one', 'two'] || $left !== 0 || $onTheHub !== 2) {
        throw new RuntimeException(sprintf(
            'expected 2 waiting, one and two received, 0 left and 2 stored on the hub; got %d, %s, %d and %s',
            $waiting,
            implode(' and ', $received),
            $left,
            var_export($onTheHub, true),
        ));
    }
} finally {
    $transport->close();

    $hub = leafNodeExampleClient(HUB_PORT);
    try {
        $hub->jetStream()->deleteStream($stream)->await();
    } catch (\Throwable) {
        // The stream was never created.
    } finally {
        $hub->disconnect()->await();
    }
}

echo "OK leaf-node: without jetstream_domain setup() met no JetStream responder; with jetstream_domain: hub the transport on the leaf node set up a stream on the hub, sent, counted, received and acknowledged 2 messages\n";
