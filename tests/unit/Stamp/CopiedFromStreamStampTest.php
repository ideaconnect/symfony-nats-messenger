<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit\Stamp;

use IDCT\NatsMessenger\Serializer\IgbinarySerializer;
use IDCT\NatsMessenger\Stamp\CopiedFromStreamStamp;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

final class CopiedFromStreamStampTest extends TestCase
{
    public function testKeepsTheStreamAndTheSequence(): void
    {
        $stamp = new CopiedFromStreamStamp('failed-stream', 7);

        self::assertSame('failed-stream', $stamp->stream);
        self::assertSame(7, $stamp->sequence);
    }

    /**
     * It travels with the message: the serializers keep it, unlike a non-sendable stamp, so the copy a skip or a
     * redispatch publishes carries it to its next send (#230).
     */
    #[RequiresPhpExtension('igbinary')]
    public function testTheSerializersKeepIt(): void
    {
        self::assertNotInstanceOf(NonSendableStampInterface::class, new CopiedFromStreamStamp('failed-stream', 7));

        foreach ([new IgbinarySerializer(), new PhpSerializer()] as $serializer) {
            $decoded = $serializer->decode($serializer->encode(new Envelope(new \stdClass(), [new CopiedFromStreamStamp('failed-stream', 7)])));

            self::assertEquals(new CopiedFromStreamStamp('failed-stream', 7), $decoded->last(CopiedFromStreamStamp::class), $serializer::class);
        }
    }

    /**
     * Symfony Messenger 8.2's redispatch keeps it: prepareForRedispatch() drops the non-sendable stamps only.
     */
    #[RequiresMethod(FailedMessageRepository::class, 'prepareForRedispatch')]
    public function testARedispatchKeepsIt(): void
    {
        $prepared = FailedMessageRepository::prepareForRedispatch(new Envelope(new \stdClass(), [new CopiedFromStreamStamp('failed-stream', 7)]));

        self::assertEquals(new CopiedFromStreamStamp('failed-stream', 7), $prepared->last(CopiedFromStreamStamp::class));
    }
}
