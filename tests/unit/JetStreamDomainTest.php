<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit;

use IDCT\NATS\Connection\NatsOptions;
use IDCT\NATS\Core\NatsClient;
use IDCT\NATS\JetStream\JetStreamContext;
use IDCT\NatsMessenger\NatsTransport;
use IDCT\NatsMessenger\Tests\Support\ClientInjectedNatsTransport;
use IDCT\NatsMessenger\Tests\Support\SubscriptionLimitNatsServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

/**
 * A transport whose JetStream API requests go under a JetStream domain (jetstream_domain) or an API prefix
 * (jetstream_api_prefix), with the real client over a scripted server (`tests/Support/SubscriptionLimitNatsServer.php`)
 * that answers the JetStream API under one prefix only, as a hub answers a leaf node without JetStream of its own under
 * `$JS.<domain>.API.` (#173).
 *
 * The context a real connect made is read from the transport, and the server records the subject of every request, so a
 * transport that made its context without the options, or with them mixed up, fails here as it fails on a leaf node.
 */
final class JetStreamDomainTest extends TestCase
{
    private const DSN = 'nats://localhost:4222/orders/orders.created';

    /** Seconds. No test waits this out, as the server answers every request and pull. */
    private const BUDGET = 5;

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function domainsAndPrefixes(): iterable
    {
        yield 'a domain from the options' => [self::DSN, ['jetstream_domain' => 'hub'], '$JS.hub.API.'];
        yield 'a domain from the DSN query' => [self::DSN . '?jetstream_domain=hub', [], '$JS.hub.API.'];
        yield 'an API prefix from the options' => [self::DSN, ['jetstream_api_prefix' => 'JS.from-a.API'], 'JS.from-a.API.'];
        yield 'an API prefix from the DSN query' => [self::DSN . '?jetstream_api_prefix=JS.from-a.API', [], 'JS.from-a.API.'];
        yield 'neither' => [self::DSN, [], '$JS.API.'];
    }

    /**
     * The context the transport's connect makes has the API prefix of the domain, the prefix itself with the trailing dot
     * the client adds, or `$JS.API.` without either. A send makes the connection; its publish keeps its own subject.
     *
     * @param array<string, string> $options
     */
    #[DataProvider('domainsAndPrefixes')]
    public function testTheContextOfARealConnectHasTheApiPrefixOfTheDomainOrThePrefix(string $dsn, array $options, string $expected): void
    {
        $server = new SubscriptionLimitNatsServer('orders', 'orders.created', 'worker');
        $transport = self::transportOver($server, $dsn, $options);

        try {
            $transport->send(new Envelope(self::message('m-1')));
            $context = (new \ReflectionProperty(NatsTransport::class, 'jetStream'))->getValue($transport);
        } finally {
            $transport->close();
        }

        self::assertInstanceOf(JetStreamContext::class, $context);
        self::assertSame($expected, $context->apiPrefix());
        self::assertSame(['PING', 'SUB _INBOX', 'PUBLISH orders.created'], $server->received());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function domainOrPrefix(): iterable
    {
        yield 'the domain' => [['jetstream_domain' => 'hub'], '$JS.hub.API.'];
        yield 'the API prefix' => [['jetstream_api_prefix' => 'JS.from-a.API'], 'JS.from-a.API.'];
    }

    /**
     * A server that answers the JetStream API under one prefix only. setup() creates the stream and the consumer there, a
     * send stores a message, get() pulls it there and acknowledges it on its own ack subject, and the message count asks
     * for the consumer there. No request goes to `$JS.API.`, where a leaf node has no responder.
     *
     * @param array<string, string> $options
     */
    #[DataProvider('domainOrPrefix')]
    public function testSetupGetAndTheMessageCountSendTheirRequestsUnderTheDomainOrThePrefix(array $options, string $prefix): void
    {
        $server = new SubscriptionLimitNatsServer('orders', 'orders.created', 'worker', $prefix);
        $server->answersSetup = true;
        $server->consumerInfoReply = '{"stream_name":"orders","name":"worker","num_pending":4,"num_ack_pending":1}';
        $transport = self::transportOver($server, self::DSN, $options);

        try {
            $transport->setup();
            $transport->send(new Envelope(self::message('m-1')));
            $envelopes = iterator_to_array($transport->get(), false);
            foreach ($envelopes as $envelope) {
                $transport->ack($envelope);
            }
            $count = $transport->getMessageCount();
        } finally {
            $transport->close();
        }

        self::assertCount(1, $envelopes);
        $message = $envelopes[0]->getMessage();
        self::assertInstanceOf(\stdClass::class, $message);
        self::assertSame('m-1', $message->id);
        self::assertCount(1, $server->acks());
        self::assertSame(5, $count);
        self::assertSame(
            [
                'PING',
                'SUB _INBOX',
                'PUBLISH ' . $prefix . 'STREAM.CREATE.orders',
                // setup() reads the consumer that exists before it creates or updates it (#145).
                'PUBLISH ' . $prefix . 'CONSUMER.INFO.orders.worker',
                'PUBLISH ' . $prefix . 'CONSUMER.CREATE.orders.worker',
                'PUBLISH orders.created',
                'SUB _INBOX.JS.FETCH',
                'PULL _INBOX.JS.FETCH',
                'UNSUB 2',
                'ACK +ACK',
                'PUBLISH ' . $prefix . 'CONSUMER.INFO.orders.worker',
            ],
            $server->received(),
        );
        self::assertSame([], array_filter($server->received(), static fn (string $entry): bool => str_contains($entry, '$JS.API.')));
    }

    /**
     * @param array<string, string> $options
     */
    private static function transportOver(SubscriptionLimitNatsServer $server, string $dsn, array $options): ClientInjectedNatsTransport
    {
        $client = new NatsClient(new NatsOptions(
            reconnectEnabled: false,
            connectTimeoutMs: self::BUDGET * 1000,
            requestTimeoutMs: self::BUDGET * 1000,
        ), $server);
        $transport = new ClientInjectedNatsTransport($dsn, [
            'consumer' => 'worker',
            'max_batch_timeout' => self::BUDGET,
            'ping_after_idle' => 30,
            'connection_timeout' => self::BUDGET,
        ] + $options, new PhpSerializer());
        $transport->setClient($client);

        return $transport;
    }

    private static function message(string $id): \stdClass
    {
        $message = new \stdClass();
        $message->id = $id;

        return $message;
    }
}
