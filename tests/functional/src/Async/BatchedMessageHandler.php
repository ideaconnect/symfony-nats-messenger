<?php

namespace App\Async;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;
use Symfony\Component\Messenger\Handler\BatchHandlerTrait;

/**
 * Collects messages into batches of 100 and writes the ids of each batch it processes as one line to
 * var/test_files/batches.txt, so that a scenario sees every time a message reached it, and in which batch.
 */
#[AsMessageHandler]
class BatchedMessageHandler implements BatchHandlerInterface
{
    use BatchHandlerTrait;

    private string $testFilesDir;

    public function __construct()
    {
        $this->testFilesDir = __DIR__ . '/../../var/test_files';

        if (!is_dir($this->testFilesDir)) {
            mkdir($this->testFilesDir, 0755, true);
        }
    }

    public function __invoke(BatchedMessage $message, ?Acknowledger $ack = null): mixed
    {
        return $this->handle($message, $ack);
    }

    private function process(array $jobs): void
    {
        $ids = array_map(static fn (array $job): int => $job[0]->messageId, $jobs);
        file_put_contents($this->testFilesDir . '/batches.txt', implode(' ', $ids) . "\n", FILE_APPEND);

        foreach ($jobs as [, $ack]) {
            $ack->ack();
        }
    }

    private function getBatchSize(): int
    {
        return 100;
    }
}
