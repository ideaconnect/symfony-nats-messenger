<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit\Serializer;

use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * A message published on "orders.created", for the README example below.
 */
final class OrderCreated
{
}

/**
 * A message published on "orders.cancelled", for the README example below.
 */
final class OrderCancelled
{
}

/**
 * Mirrors the exact custom serializer example from README.md's "Creating Custom Serializers" section: a
 * serializer that names the message type from the subject a message arrived on (`extra.subject`) when there is no
 * `type` header already, and leaves a message that already has one unchanged - a retry or a failure-transport
 * copy, which Symfony Messenger encodes itself, with `type` and the stamps that count retries in their headers.
 * This class must compile and work correctly. The shape of extra itself is held by the transport's tests
 * (SubjectRoutingTest, ListableReceiverTest), not by this file.
 */
final class SubjectTypeSerializer implements SerializerInterface
{
    private const TYPES = ['orders.created' => OrderCreated::class, 'orders.cancelled' => OrderCancelled::class];

    public function __construct(private SerializerInterface $inner)
    {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        if (!isset($encodedEnvelope['headers']['type'])) {
            $type = self::TYPES[$encodedEnvelope['extra']['subject'] ?? ''] ?? null;
            if ($type === null) {
                throw new MessageDecodingFailedException('No type header, and no message class for the subject.');
            }
            $encodedEnvelope['headers']['type'] = $type;
        }

        return $this->inner->decode($encodedEnvelope);
    }

    public function encode(Envelope $envelope): array
    {
        return $this->inner->encode($envelope);
    }
}

/**
 * A serializer double that records every array decode() is given, so a test can assert what the README example
 * passes to the serializer it wraps, without requiring symfony/serializer in require-dev.
 */
final class RecordingInnerSerializer implements SerializerInterface
{
    /** @var list<array<string, mixed>> */
    public array $decoded = [];

    public function decode(array $encodedEnvelope): Envelope
    {
        $this->decoded[] = $encodedEnvelope;

        return new Envelope(new \stdClass());
    }

    public function encode(Envelope $envelope): array
    {
        return ['body' => 'encoded'];
    }
}

final class SubjectTypeSerializerTest extends TestCase
{
    public function testDecodeAddsTheTypeHeaderFromTheSubjectWhenThereIsNone(): void
    {
        $inner = new RecordingInnerSerializer();
        $serializer = new SubjectTypeSerializer($inner);

        $serializer->decode(['body' => '{"id":1}', 'headers' => [], 'extra' => ['subject' => 'orders.created']]);

        self::assertSame(
            [['body' => '{"id":1}', 'headers' => ['type' => OrderCreated::class], 'extra' => ['subject' => 'orders.created']]],
            $inner->decoded,
        );
    }

    public function testDecodeLeavesAMessageWithATypeHeaderUnchanged(): void
    {
        $inner = new RecordingInnerSerializer();
        $serializer = new SubjectTypeSerializer($inner);

        // A retry or a failure-transport copy is Symfony-encoded, with `type` already set: the subject map is not
        // consulted, and the message decodes as Symfony's own serializer would decode it.
        $serializer->decode(['body' => '{"id":2}', 'headers' => ['type' => OrderCancelled::class], 'extra' => ['subject' => 'orders.created']]);

        self::assertSame(
            [['body' => '{"id":2}', 'headers' => ['type' => OrderCancelled::class], 'extra' => ['subject' => 'orders.created']]],
            $inner->decoded,
        );
    }

    public function testDecodeWithoutExtraIsADecodingFailure(): void
    {
        $inner = new RecordingInnerSerializer();
        $serializer = new SubjectTypeSerializer($inner);

        try {
            $serializer->decode(['body' => '{"id":1}', 'headers' => []]);
            self::fail('decode() should have thrown MessageDecodingFailedException');
        } catch (MessageDecodingFailedException) {
        }

        self::assertSame([], $inner->decoded);
    }

    public function testDecodeOfASubjectOutsideTheMapIsADecodingFailure(): void
    {
        $inner = new RecordingInnerSerializer();
        $serializer = new SubjectTypeSerializer($inner);

        try {
            $serializer->decode(['body' => '{"id":1}', 'headers' => [], 'extra' => ['subject' => 'orders.other']]);
            self::fail('decode() should have thrown MessageDecodingFailedException');
        } catch (MessageDecodingFailedException) {
        }

        self::assertSame([], $inner->decoded);
    }

    #[RequiresMethod(MessageDecodingFailedException::class, 'wrap')]
    public function testAFailureStoredByPhpSerializerKeepsTheSubjectTheMessageArrivedOn(): void
    {
        $inner = new RecordingInnerSerializer();
        $serializer = new SubjectTypeSerializer($inner);
        $failureTransportSerializer = new PhpSerializer();

        $stored = $failureTransportSerializer->encode(MessageDecodingFailedException::wrap(
            ['body' => '{"id":2}', 'headers' => [], 'extra' => ['subject' => 'orders.cancelled']],
            'No type header, and no message class for the subject.',
        ));
        // The failure transport gives decode() the subject its own copy is stored under.
        $failure = $failureTransportSerializer->decode($stored + ['extra' => ['subject' => 'failed']])->getMessage();
        self::assertInstanceOf(MessageDecodingFailedException::class, $failure);

        // A retry hands the failure's envelope to the serializer of the transport the message arrived on.
        $serializer->decode($failure->encodedEnvelope);

        self::assertSame(
            [['body' => '{"id":2}', 'headers' => ['type' => OrderCancelled::class], 'extra' => ['subject' => 'orders.cancelled']]],
            $inner->decoded,
        );
    }
}
