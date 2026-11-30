<?php

namespace App\Command;

use App\Async\FailingMessage;
use IDCT\NatsMessenger\Stamp\NatsSubjectStamp;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'app:send-failing-messages',
    description: 'Send failing test messages to the messenger transport',
)]
class SendFailingMessagesCommand extends Command
{
    public function __construct(private MessageBusInterface $messageBus)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('count', InputArgument::REQUIRED, 'Number of messages to send')
            ->addOption('retryable', null, InputOption::VALUE_NONE, 'Messages should eventually succeed on retry')
            ->addOption('subject', null, InputOption::VALUE_REQUIRED, 'Publish to this subject instead of the topic (NatsSubjectStamp)')
            ->addOption('unrecoverable', null, InputOption::VALUE_NONE, 'Messages fail with an exception Symfony never retries')
            ->addOption('recoverable-failures', null, InputOption::VALUE_REQUIRED, 'Messages fail with a RecoverableMessageHandlingException on this many runs, then succeed', '0')
            ->addOption('crash-on-first-run', null, InputOption::VALUE_NONE, 'The handler ends the worker on the first run of each message, without settling it')
            ->addOption('hold-first-run', null, InputOption::VALUE_NONE, 'The handler holds the first run of each message until the test releases it, then fails it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $count = (int) $input->getArgument('count');
        $retryable = $input->getOption('retryable');
        $subject = $input->getOption('subject');
        $stamps = is_string($subject) && $subject !== '' ? [new NatsSubjectStamp($subject)] : [];

        $io->title('Sending Failing Messages');
        $io->info(sprintf('Sending %d %s failing messages...', $count, $retryable ? 'retryable' : 'always-failing'));

        for ($i = 1; $i <= $count; $i++) {
            $message = new FailingMessage(
                content: "Failing message {$i} of {$count}",
                messageId: $i,
                shouldEventuallySucceed: $retryable,
                unrecoverable: (bool) $input->getOption('unrecoverable'),
                recoverableFailures: (int) $input->getOption('recoverable-failures'),
                crashesTheWorkerOnItsFirstRun: (bool) $input->getOption('crash-on-first-run'),
                heldOnItsFirstRun: (bool) $input->getOption('hold-first-run'),
            );

            $this->messageBus->dispatch($message, $stamps);
            $io->text("Sent failing message {$i}/{$count}");
        }

        $io->success("Sent {$count} failing messages.");

        return Command::SUCCESS;
    }
}
