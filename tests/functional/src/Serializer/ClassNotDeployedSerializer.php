<?php

namespace App\Serializer;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Symfony's PhpSerializer, as a worker of a release without the message's class sees it (#232): while the process has
 * the environment variable {@see ENV} set, decode() throws the MessageDecodingFailedException a class it cannot load
 * makes, without reading the payload. A process without the variable is one with the class deployed and decodes the
 * message. encode() is always PhpSerializer's, so the payload is a plain Messenger envelope.
 */
final class ClassNotDeployedSerializer implements SerializerInterface
{
    public const ENV = 'NATS_TEST_CLASS_NOT_DEPLOYED';

    private PhpSerializer $serializer;

    public function __construct()
    {
        $this->serializer = new PhpSerializer();
    }

    public function encode(Envelope $envelope): array
    {
        return $this->serializer->encode($envelope);
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        if (getenv(self::ENV) !== false) {
            throw new MessageDecodingFailedException(sprintf('The message class is not deployed on this worker (%s is set).', self::ENV));
        }

        return $this->serializer->decode($encodedEnvelope);
    }
}
