<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Stamp;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * Marks an envelope that {@see \IDCT\NatsMessenger\NatsTransport::all()} or {@see \IDCT\NatsMessenger\NatsTransport::find()}
 * read from the stream, with its stream sequence. Such an envelope is no delivery: the consumer did not hand it out, and
 * it has no delivery token to ACK, NAK or TERM.
 *
 * The transport reads it next to the envelope's last TransportMessageIdStamp, which holds the same sequence as a decimal
 * string, the id Symfony's commands show. With both, ack() and reject() delete the message from the stream by its
 * sequence, which is how `messenger:failed:retry`, `messenger:failed:remove` and a redispatch remove it, keepalive()
 * sends nothing, and send() publishes the retry Symfony sends of it, as no NAK can carry that retry.
 *
 * It is not sendable: it describes one read of the stream, and the serializers strip it, so the copy of a listed
 * message that send() publishes does not carry it, and neither does a redispatch
 * (Symfony's FailedMessageRepository::prepareForRedispatch() drops non-sendable stamps).
 */
final class ListedFromStreamStamp implements NonSendableStampInterface
{
    /**
     * @param int $sequence The message's stream sequence, which the envelope's TransportMessageIdStamp holds as a string
     */
    public function __construct(public readonly int $sequence)
    {
    }
}
