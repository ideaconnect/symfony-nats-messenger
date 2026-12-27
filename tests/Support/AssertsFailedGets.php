<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Support;

use Symfony\Component\Messenger\Exception\TransportException;

/**
 * What get() throws for a failure of its provisioning or its pull: Symfony's TransportException, as ReceiverInterface
 * declares it (#249).
 */
trait AssertsFailedGets
{
    /**
     * That $failure is that TransportException over $cause: $cause as its previous exception, with its message, and
     * without its code, which stays on $cause.
     */
    private static function assertGetFailedOver(\Throwable $cause, \Throwable $failure): void
    {
        self::assertSame(TransportException::class, $failure::class);
        self::assertSame($cause, $failure->getPrevious());
        self::assertSame($cause->getMessage(), $failure->getMessage());
        self::assertSame(0, $failure->getCode());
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
}
