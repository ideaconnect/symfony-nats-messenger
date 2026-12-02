<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit;

use IDCT\NATS\Core\NatsClient;
use IDCT\NatsMessenger\NatsTransport;
use IDCT\NatsMessenger\Options\NatsTransportConfigurationBuilder;
use IDCT\NatsMessenger\Tests\Support\ClientInjectedNatsTransport;
use IDCT\NatsMessenger\Tests\Support\SubscriptionLimitNatsServer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

/**
 * The inbox_prefix option (#195): the prefix of every inbox the transport's client subscribes to, so that a NATS user
 * whose subscribe grant is its own prefix (`<prefix>.>`) can use the transport instead of needing `_INBOX.>`.
 *
 * The builder hands the option to the client's `NatsOptions::inboxPrefix`, from the options or the DSN query, trimmed,
 * and leaves the client's own `_INBOX` without it. It refuses a value that is not a subject of non-empty tokens when
 * the transport is built, as the client would refuse it only at the first request of each connection. Over a scripted
 * server (`tests/Support/SubscriptionLimitNatsServer.php`), the real client the transport built subscribes its request
 * inbox and, from client 2.39.1, its pull inbox under the prefix, and nothing under `_INBOX`.
 */
final class InboxPrefixTest extends TestCase
{
    private const DSN = 'nats://localhost:4222/orders/orders.created';

    /** Seconds. No test waits this out, as the server answers every request and pull. */
    private const BUDGET = 5;

    private const NOT_A_STRING = 'The inbox_prefix option must be a non-empty string.';

    private const INVALID = 'Invalid inbox_prefix option%s. An inbox prefix is a subject of non-empty tokens, without whitespace, control characters, "*" or ">".';

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function prefixesAndTheClientsPrefix(): iterable
    {
        yield 'from the options' => [self::DSN, ['inbox_prefix' => 'acc'], 'acc'];
        yield 'from the DSN query' => [self::DSN . '?inbox_prefix=acc.worker', [], 'acc.worker'];
        yield 'from both: the options win' => [self::DSN . '?inbox_prefix=acc.worker', ['inbox_prefix' => 'acc'], 'acc'];
        yield 'from neither: the client\'s own' => [self::DSN, [], '_INBOX'];
    }

    /**
     * The value reaches the client's options as it was given, and without it the client keeps its own default.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('prefixesAndTheClientsPrefix')]
    public function testTheBuilderHandsThePrefixToTheClient(string $dsn, array $options, string $expected): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build($dsn, $options);

        self::assertSame($expected, $configuration->client->options()->inboxPrefix);
    }

    public function testTheBuilderTrimsThePrefix(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::DSN, ['inbox_prefix' => ' acc ']);

        self::assertSame('acc', $configuration->client->options()->inboxPrefix);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function prefixesTheBuilderRefuses(): iterable
    {
        yield 'empty' => [self::DSN, ['inbox_prefix' => ''], self::NOT_A_STRING];
        yield 'empty in the DSN query' => [self::DSN . '?inbox_prefix=', [], self::NOT_A_STRING];
        yield 'blank' => [self::DSN, ['inbox_prefix' => '  '], self::NOT_A_STRING];
        yield 'not a string' => [self::DSN, ['inbox_prefix' => true], self::NOT_A_STRING];
        yield 'a space inside' => [self::DSN, ['inbox_prefix' => 'a b'], sprintf(self::INVALID, " 'a b'")];
        // A tab is not a plain character, so the message leaves the value out.
        yield 'a tab inside' => [self::DSN, ['inbox_prefix' => "a\tb"], sprintf(self::INVALID, '')];
        yield 'a * token' => [self::DSN, ['inbox_prefix' => 'a.*'], sprintf(self::INVALID, " 'a.*'")];
        yield 'a > token' => [self::DSN, ['inbox_prefix' => 'a.>'], sprintf(self::INVALID, " 'a.>'")];
        yield 'an empty token' => [self::DSN, ['inbox_prefix' => 'a..b'], sprintf(self::INVALID, " 'a..b'")];
        yield 'a leading dot' => [self::DSN, ['inbox_prefix' => '.a'], sprintf(self::INVALID, " '.a'")];
        yield 'a trailing dot' => [self::DSN, ['inbox_prefix' => 'a.'], sprintf(self::INVALID, " 'a.'")];
        yield 'a trailing dot in the DSN query' => [self::DSN . '?inbox_prefix=a.', [], sprintf(self::INVALID, " 'a.'")];
    }

    /**
     * A value the client would refuse at its first request is refused when the transport is built, in the builder's own
     * words, with no other exception chained.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('prefixesTheBuilderRefuses')]
    public function testTheBuilderRefusesAPrefixThatIsNotASubjectOfNonEmptyTokens(string $dsn, array $options, string $message): void
    {
        try {
            (new NatsTransportConfigurationBuilder())->build($dsn, $options);
            self::fail('The builder accepted it.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame($message, $refused->getMessage());
            self::assertNull($refused->getPrevious());
        }
    }

    /**
     * setup(), send(), get() with its ack() and the message count, with the client the transport built from its own
     * options, over a server that answers the JetStream API. Every inbox the client subscribes to is under the prefix:
     * the request inbox (`acc.<id>.*`) and the pull's (`acc.JS.FETCH.<id>`), the latter from client 2.39.1 on.
     */
    public function testEveryInboxOfTheTransportIsUnderThePrefix(): void
    {
        $server = new SubscriptionLimitNatsServer('orders', 'orders.created', 'worker');
        $server->answersSetup = true;
        $server->consumerInfoReply = '{"stream_name":"orders","name":"worker","num_pending":0,"num_ack_pending":0}';
        $transport = new ClientInjectedNatsTransport(self::DSN, [
            'consumer' => 'worker',
            'max_batch_timeout' => self::BUDGET,
            'ping_after_idle' => 30,
            'connection_timeout' => self::BUDGET,
            'request_timeout' => self::BUDGET,
            'inbox_prefix' => 'acc',
        ], new PhpSerializer());
        $built = (new \ReflectionProperty(NatsTransport::class, 'client'))->getValue($transport);
        self::assertInstanceOf(NatsClient::class, $built);
        $transport->setClient(new NatsClient($built->options(), $server));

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
        self::assertSame(0, $count);
        self::assertSame(
            [
                'PING',
                'SUB acc.<id>.*',
                'PUBLISH $JS.API.STREAM.CREATE.orders',
                'PUBLISH $JS.API.CONSUMER.INFO.orders.worker',
                'PUBLISH $JS.API.CONSUMER.CREATE.orders.worker',
                'PUBLISH orders.created',
                'SUB acc.JS.FETCH.<id>',
                'PULL acc.JS.FETCH.<id>',
                'UNSUB 2',
                'ACK +ACK',
                'PUBLISH $JS.API.CONSUMER.INFO.orders.worker',
            ],
            array_map(self::withoutIds(...), $server->received()),
        );
    }

    /**
     * The server's record with the random part of each inbox replaced: the double shortens only `_INBOX` subjects and
     * prints any other prefix in full.
     */
    private static function withoutIds(string $entry): string
    {
        return (string) preg_replace(
            ['/ acc\.JS\.FETCH\.[^.\s]+$/D', '/ acc\.(?!JS\.)[^.\s]+\.\*$/D'],
            [' acc.JS.FETCH.<id>', ' acc.<id>.*'],
            $entry,
        );
    }

    private static function message(string $id): \stdClass
    {
        $message = new \stdClass();
        $message->id = $id;

        return $message;
    }
}
