<?php

/**
 * Failed messages on a NATS failure transport - the transport lists its messages and reads one by its id, the stream
 * sequence (Symfony Messenger's ListableReceiverInterface), so Symfony's `messenger:failed:show`,
 * `messenger:failed:retry` and `messenger:failed:remove` work on it, and `messenger:show` (Symfony Messenger 8.2) on any
 * NATS transport. A message read so is no delivery: Symfony settles it by deleting it from the stream.
 *
 * Runs Symfony's own commands, as the console runs them, over a failure transport on a stream with limits retention,
 * as in the README's example, with Symfony's default retry strategy. Unlike the README's failure transport, this one
 * retries with `retry_via: nak` (the README gives it to `async` only), to show that the retry of a listed message is
 * published as a copy all the same:
 *
 * 1. Three messages failed on another transport, each with its error. The listing shows them as 1, 2 and 3, with
 *    their errors, and changes nothing about the consumer: all three still pending, none delivered. `find()` reads
 *    one by its id, and gives null for an id that is no stream sequence.
 * 2. `messenger:failed:show` lists the three, and `messenger:failed:show 2` shows the error's class and message.
 * 3. `messenger:failed:retry 1 --force` with a handler that is fixed now: the handler runs, and message 1 is gone.
 * 4. `messenger:failed:retry 2 --force` with a handler that fails again: the failure transport retries it, and its
 *    retry is published as a copy, stored as 4, before the original is deleted. A message read by its id was not
 *    delivered, so no NAK can carry its retry, whatever `retry_via` says: left out, the delete lost the message.
 * 5. `messenger:failed:remove 3 --force` removes message 3.
 * 6. `messenger:failed:retry --force` without ids lists one message, handles it and lists again until nothing is left:
 *    it handles the copy and ends, with the stream empty.
 * 7. From Symfony Messenger 8.2, `messenger:show` lists the pending messages of a queue the same way.
 *
 * Mirrors the README "Inspecting, Retrying and Removing Messages" section. Needs the test server
 * (composer nats:start).
 * Run: php examples/failed-messages.php
 */

declare(strict_types=1);

require __DIR__ . '/_retry_via.php';

use IDCT\NatsMessenger\NatsTransport;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Command\FailedMessagesRemoveCommand;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Symfony\Component\Messenger\Command\FailedMessagesShowCommand;
use Symfony\Component\Messenger\Command\ShowMessagesCommand;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\AddErrorDetailsStampListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

/**
 * Runs one of Symfony's commands over the failure transport, as `bin/console` runs it, and gives its output.
 *
 * @param array<string, mixed> $input
 */
function runCommand(Command $command, array $input, bool $interactive = false): string
{
    $tester = new CommandTester($command);
    $tester->execute($input, ['interactive' => $interactive]);
    if ($tester->getStatusCode() !== 0) {
        throw new RuntimeException(sprintf('%s ended with %d: %s', $command->getName(), $tester->getStatusCode(), $tester->getDisplay()));
    }

    return $tester->getDisplay();
}

/**
 * `messenger:failed:retry` over the failure transport, with a bus whose handler is $handler, and the retry listener
 * the failure transport's own retry strategy goes through, as FrameworkBundle wires it.
 */
function retryCommand(NatsTransport $failed, \Closure $handler): FailedMessagesRetryCommand
{
    $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([ExampleMessage::class => [$handler]]))]);
    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new AddErrorDetailsStampListener());
    $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(locatorOf($failed), locatorOf(new MultiplierRetryStrategy(3, 1000, 2))));

    return new FailedMessagesRetryCommand('failed', new ServiceLocator(['failed' => static fn (): NatsTransport => $failed]), $bus, $dispatcher);
}

/** @return list<string> the ids of the listed envelopes */
function idsOf(iterable $envelopes): array
{
    $ids = [];
    foreach ($envelopes as $envelope) {
        $ids[] = (string) $envelope->last(TransportMessageIdStamp::class)?->getId();
    }

    return $ids;
}

$lines = [];
$stream = exampleStream('failed_messages');
$failed = retryTransport($stream, 'retry_via=nak');
$failures = new ServiceLocator(['failed' => static fn (): NatsTransport => $failed]);
try {
    $failed->setup();

    // 1. Three messages failed on another transport, as Symfony's failure listener sends them here.
    foreach (['order 1', 'order 2', 'order 3'] as $text) {
        $failed->send(new Envelope(new ExampleMessage($text), [
            new SentToFailureTransportStamp('async'),
            new RedeliveryStamp(0),
            ErrorDetailsStamp::create(new RuntimeException('the payment provider did not answer for ' . $text)),
        ]));
    }

    $listed = iterator_to_array($failed->all(), false);
    assertExpected('the ids listed', ['1', '2', '3'], idsOf($listed));
    assertExpected('the error of message 2', 'the payment provider did not answer for order 2', $listed[1]->last(ErrorDetailsStamp::class)?->getExceptionMessage());
    assertExpected('the consumer after the listing', ['ackPending' => 0, 'pending' => 3], consumerCounts($stream));
    $two = $failed->find('2');
    assertExpected('the message find(\'2\') reads', 'order 2', $two?->getMessage() instanceof ExampleMessage ? $two->getMessage()->text : null);
    assertExpected('find() of ids that are no stream sequence', [null, null, null], [$failed->find('abc'), $failed->find('007'), $failed->find('99')]);
    $lines[] = 'three failed messages are listed as 1, 2 and 3 with their errors, the consumer still has all three pending and none delivered, find(\'2\') reads order 2, and find() of "abc", "007" and 99 gives null';

    // 2. messenger:failed:show, all of them and one.
    $show = runCommand(new FailedMessagesShowCommand('failed', $failures), []);
    assertExpected('messenger:failed:show lists the three', 3, preg_match_all('/^\s*[123]\s+ExampleMessage\s.*the payment provider did not answer for order [123]\s*$/m', $show));
    $one = runCommand(new FailedMessagesShowCommand('failed', $failures), ['id' => '2']);
    assertExpected('messenger:failed:show 2 shows its error', true, str_contains($one, 'the payment provider did not answer for order 2') && str_contains($one, 'RuntimeException'));
    $lines[] = 'messenger:failed:show lists the three with their errors, and messenger:failed:show 2 shows its error\'s class and message';

    // 3. A retry by id that the handler, fixed now, handles.
    $handled = [];
    runCommand(retryCommand($failed, static function (ExampleMessage $message) use (&$handled): void {
        $handled[] = $message->text;
    }), ['id' => ['1'], '--force' => true]);
    assertExpected('the messages handled by messenger:failed:retry 1', ['order 1'], $handled);
    assertExpected('the ids left after it', ['2', '3'], idsOf($failed->all()));
    $lines[] = 'messenger:failed:retry 1 --force handles order 1 and deletes it: 2 and 3 are left';

    // 4. A retry by id whose handler fails again: the failure transport retries it as a copy.
    runCommand(retryCommand($failed, static function (): void {
        throw new RuntimeException('the payment provider is still down');
    }), ['id' => ['2'], '--force' => true]);
    $left = iterator_to_array($failed->all(), false);
    assertExpected('the ids left after a retry that failed again', ['3', '4'], idsOf($left));
    assertExpected('the retry count of the copy', 1, RedeliveryStamp::getRetryCountFromEnvelope($left[1]));
    assertExpected('the error of the copy', 'the payment provider is still down', $left[1]->last(ErrorDetailsStamp::class)?->getExceptionMessage());
    $lines[] = 'messenger:failed:retry 2 --force with a handler that fails again publishes the retry of order 2 as a copy, stored as 4 with retry count 1 and the new error, and deletes 2: with retry_via: nak no NAK can carry the retry of a message read by its id';

    // 5. A removal by id.
    runCommand(new FailedMessagesRemoveCommand('failed', $failures), ['id' => ['3'], '--force' => true]);
    assertExpected('the ids left after messenger:failed:remove 3', ['4'], idsOf($failed->all()));
    $lines[] = 'messenger:failed:remove 3 --force removes order 3';

    // 6. A retry of every failed message, which lists one, handles it and lists again until nothing is left.
    $handled = [];
    runCommand(retryCommand($failed, static function (ExampleMessage $message) use (&$handled): void {
        $handled[] = $message->text;
    }), ['--force' => true], interactive: true);
    assertExpected('the messages handled by messenger:failed:retry --force', ['order 2'], $handled);
    assertExpected('the messages the stream stores at the end', 0, storedMessages($stream));
    $lines[] = 'messenger:failed:retry --force without ids handles the copy of order 2 once and ends, with the stream empty';
} finally {
    $failed->close();
    deleteExampleStream($stream);
}

// 7. messenger:show, from Symfony Messenger 8.2 on, over a queue whose messages wait for a worker.
if (class_exists(ShowMessagesCommand::class)) {
    $stream = exampleStream('failed_messages');
    $queue = retryTransport($stream, '');
    try {
        $queue->setup();
        foreach (['invoice 1', 'invoice 2'] as $text) {
            $queue->send(new Envelope(new ExampleMessage($text)));
        }

        $pending = runCommand(new ShowMessagesCommand(new ServiceLocator(['async' => static fn (): NatsTransport => $queue]), ['async']), ['transport' => 'async']);
        assertExpected('messenger:show lists the two', 2, preg_match_all('/^\s*[12]\s+ExampleMessage\s*$/m', $pending));
        assertExpected('the consumer after messenger:show', ['ackPending' => 0, 'pending' => 2], consumerCounts($stream));
        $lines[] = 'messenger:show lists the two messages a queue holds, which both stay pending';
    } finally {
        $queue->close();
        deleteExampleStream($stream);
    }
} else {
    $lines[] = 'messenger:show comes with Symfony Messenger 8.2, not installed here';
}

echo "OK failed messages:\n";
foreach ($lines as $line) {
    echo "  - {$line}\n";
}
