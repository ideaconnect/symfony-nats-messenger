<?php

/**
 * Inbox prefix - a user who may subscribe only under its own inbox prefix, with inbox_prefix.
 *
 * The client subscribes to a request inbox, where the replies of setup(), the acknowledgement of a send and the message
 * count arrive, and to an inbox per pull, where the pulled messages arrive. By default both are under _INBOX, so a
 * user needs the grant "_INBOX.>", which also lets it subscribe to the replies of every other client of the account
 * that keeps that prefix. inbox_prefix puts both under a prefix of the user's own (#195): the request inbox
 * <prefix>.<id>.* and, from client 2.39.1, the pull inbox <prefix>.JS.FETCH.<id>, so "<prefix>.>" is the one grant
 * needed.
 *
 * The admin user sets the stream and the consumer up and sends a message. The user own_inbox of tests/nats/nats.conf,
 * who may subscribe only under "own_inbox.>", counts the message, receives and acknowledges it and counts again with
 * inbox_prefix: own_inbox. Without the option the same user's send fails naming the grant "_INBOX.>", and so does
 * setup(), under "Failed to setup NATS stream ...", a pull fails on _INBOX.JS.FETCH.<id>, with Symfony's
 * TransportException over the client's exception (#249), and the count reads 0, as it does on any error.
 *
 * Mirrors the README section "A User Limited to Its Own Inbox Prefix". Needs the test server (composer nats:start),
 * which knows the user own_inbox. Run:
 * php examples/inbox-prefix.php
 */

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use IDCT\NATS\Exception\ConnectionException;
use IDCT\NatsMessenger\NatsTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

const INBOX_PREFIX_SERVER_PORT = 4222;

if (getenv('NATS_DSN') !== false && getenv('NATS_DSN') !== '') {
    echo "SKIP inbox-prefix: the user own_inbox exists only on the test server nats_test, and NATS_DSN points the examples at another server\n";
    exit(0);
}
requireLoginServer('inbox-prefix', INBOX_PREFIX_SERVER_PORT);

$stream = exampleStream('inbox_prefix');
$query = 'consumer=worker&max_batch_timeout=1';
$userDsn = sprintf('nats-jetstream://own_inbox:own_inbox@127.0.0.1:%d/%s/%s.messages?%s&auto_setup=false', INBOX_PREFIX_SERVER_PORT, $stream, $stream, $query);
$admin = new NatsTransport(exampleDsn($stream, $query), [], new PhpSerializer());
$withPrefix = new NatsTransport($userDsn, ['inbox_prefix' => 'own_inbox'], new PhpSerializer());
$withoutPrefix = new NatsTransport($userDsn, [], new PhpSerializer());

/**
 * The exception $call throws, which must be the client's ConnectionException with $expected in its message.
 */
function failureOf(string $what, \Closure $call, string $expected): string
{
    try {
        $call();
    } catch (ConnectionException $failure) {
        if (!str_contains($failure->getMessage(), $expected)) {
            throw new RuntimeException(sprintf('%s failed without naming %s: %s', $what, $expected, $failure->getMessage()));
        }

        return $failure->getMessage();
    }

    throw new RuntimeException(sprintf('expected %s of the user own_inbox without inbox_prefix to fail', $what));
}

try {
    $admin->setup();
    $admin->send(new Envelope(new ExampleMessage('waiting')));

    $before = $withPrefix->getMessageCount();
    $received = [];
    while (($envelopes = iterator_to_array($withPrefix->get(), false)) !== []) {
        foreach ($envelopes as $envelope) {
            $message = $envelope->getMessage();
            assert($message instanceof ExampleMessage);
            $received[] = $message->text;
            $withPrefix->ack($envelope);
        }
    }
    $after = $withPrefix->getMessageCount();
    if ($before !== 1 || $received !== ['waiting'] || $after !== 0) {
        throw new RuntimeException(sprintf(
            'with inbox_prefix: expected the count 1, the waiting message and the count 0, got %d, [%s] and %d',
            $before,
            implode(', ', $received),
            $after,
        ));
    }

    $send = failureOf('send()', static fn () => $withoutPrefix->send(new Envelope(new ExampleMessage('refused'))), 'the reply-inbox wildcard "_INBOX.>"');
    $setupFailure = null;
    try {
        $withoutPrefix->setup();
    } catch (RuntimeException $failure) {
        $setupFailure = $failure;
    }
    $cause = $setupFailure?->getPrevious();
    if (
        $setupFailure === null
        || $setupFailure instanceof ConnectionException
        || !$cause instanceof ConnectionException
        || $setupFailure->getMessage() !== sprintf("Failed to setup NATS stream '%s': %s", $stream, $cause->getMessage())
        || !str_contains($cause->getMessage(), 'the reply-inbox wildcard "_INBOX.>"')
    ) {
        throw new RuntimeException('expected setup() to fail with the setup\'s RuntimeException over the client\'s, got ' . ($setupFailure === null ? 'none' : $setupFailure::class . ': ' . $setupFailure->getMessage()));
    }
    $pullFailure = null;
    try {
        iterator_to_array($withoutPrefix->get(), false);
    } catch (TransportException $failure) {
        $pullFailure = $failure;
    }
    $cause = $pullFailure?->getPrevious();
    if (
        $pullFailure === null
        || !$cause instanceof ConnectionException
        || $pullFailure->getMessage() !== $cause->getMessage()
        || !str_contains($cause->getMessage(), 'its reply-inbox subscription "_INBOX.JS.FETCH.')
    ) {
        throw new RuntimeException('expected get() to fail with a TransportException over the client\'s ConnectionException, got ' . ($pullFailure === null ? 'none' : $pullFailure::class . ': ' . $pullFailure->getMessage()));
    }
    $count = $withoutPrefix->getMessageCount();
    if ($count !== 0) {
        throw new RuntimeException(sprintf('without inbox_prefix: expected the count to read 0, got %d', $count));
    }

    printf(
        "OK inbox-prefix: with inbox_prefix own_inbox the user counted 1, received and acknowledged the message and counted 0; without it the send failed with \"%s\", setup() with that message after \"Failed to setup NATS stream '...': \", the pull with \"%s\", and the count read 0\n",
        $send,
        $pullFailure->getMessage(),
    );
} finally {
    $withoutPrefix->close();
    $withPrefix->close();
    $admin->close();
    deleteExampleStream($stream);
}
