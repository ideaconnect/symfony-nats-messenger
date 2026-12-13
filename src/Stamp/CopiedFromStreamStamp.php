<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Stamp;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Names the stream message an envelope was read from by {@see \IDCT\NatsMessenger\NatsTransport::all()} or
 * {@see \IDCT\NatsMessenger\NatsTransport::find()}: the stream and the sequence. The transport adds it only to an
 * envelope that carries a {@see DeduplicationIdStamp} and to a decoding failure, whatever that carries, since the
 * deduplication id of the message it failed to decode may be inside its encoded payload (#232). It appends the last one
 * to the Nats-Msg-Id of every copy sent of that envelope, as `:copy-of:<stream>:<sequence>` (#230).
 *
 * Symfony sends such a copy and then deletes the message it was read from: the skip of `messenger:failed:retry` sends
 * it back to the failure transport, and a redispatch (`messenger:failed:retry --redispatch`,
 * FailedMessageRepository::redispatch() from Symfony Messenger 8.2) to the message's own transport. Without this part
 * the copy had the Nats-Msg-Id of a message the stream had stored within its duplicate window, the failure copy or the
 * first send, so JetStream acknowledged it as a duplicate and stored nothing, and the delete lost the message.
 *
 * It is sendable, unlike {@see ListedFromStreamStamp}: a redispatch keeps it (Symfony's
 * FailedMessageRepository::prepareForRedispatch() drops non-sendable stamps), and so do the retries and the failure
 * copy of a redispatched message that fails again, whose ids then differ from those of the first round. The same
 * stored message read and copied twice gives the same id, so JetStream drops the second copy as before.
 */
final class CopiedFromStreamStamp implements StampInterface
{
    /**
     * @param string $stream   The stream the message was read from
     * @param int    $sequence The message's sequence in that stream
     */
    public function __construct(
        public readonly string $stream,
        public readonly int $sequence,
    ) {
    }
}
