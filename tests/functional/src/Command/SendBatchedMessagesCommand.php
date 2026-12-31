<?php

namespace App\Command;

use App\Async\BatchedMessage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'app:send-batched-messages',
    description: 'Send the given number of messages to the batch handler',
)]
class SendBatchedMessagesCommand extends Command
{
    public function __construct(private MessageBusInterface $messageBus)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('count', InputArgument::REQUIRED, 'How many messages to send');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $count = (int) $input->getArgument('count');

        for ($messageId = 1; $messageId <= $count; $messageId++) {
            $this->messageBus->dispatch(new BatchedMessage(messageId: $messageId));
        }

        $io->success("Sent {$count} messages to the batch handler.");

        return Command::SUCCESS;
    }
}
