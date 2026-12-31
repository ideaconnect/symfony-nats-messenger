<?php

namespace App\Tests\Behat;

use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\TableNode;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessFailedException;
use IDCT\NATS\Auth\NkeySeedSigner;
use IDCT\NATS\Connection\NatsOptions;
use IDCT\NATS\Core\NatsClient;
use IDCT\NATS\Core\SubscriptionQueue;
use IDCT\NATS\JetStream\Configuration\ConsumerConfiguration;
use IDCT\NATS\JetStream\Configuration\StreamConfiguration;
use IDCT\NATS\JetStream\Enum\AckPolicy;
use IDCT\NATS\JetStream\Enum\DeliverPolicy;
use IDCT\NATS\JetStream\Enum\RetentionPolicy;
use IDCT\NatsMessenger\NatsTransport;
use IDCT\NatsMessenger\Serializer\IgbinarySerializer;

/**
 * Behat step definitions for NATS Messenger functional/integration tests.
 *
 * Architecture:
 * - Uses Symfony Process to execute CLI commands (`messenger:setup-transports`,
 *   `messenger:consume`, `messenger:stats`, custom `app:send-*` commands)
 *   against a test Symfony application located in tests/functional/.
 * - Each scenario writes a temporary YAML config (`config/packages/test_messenger.yaml`)
 *   with the desired DSN and transport settings, then clears the Symfony cache.
 *
 * Verification strategies:
 * - **Console output parsing**: regex matching on consumer output for `[OK] Consumed`
 *   patterns and `messenger:stats` numeric parsing.
 * - **File-based markers**: message handlers write `var/test_files/message_*.txt` files;
 *   counting these proves messages were actually processed end-to-end.
 * - **JetStream API queries**: stream and consumer metadata are fetched directly via
 *   the NATS client to verify configuration (max_age, storage, subjects, etc.).
 *
 * Infrastructure:
 * - Docker Compose manages the NATS containers: plain (4222), TLS (4223), mTLS (4224), a server that drops
 *   idle clients (4225), one in operator mode (4229), one with a token (4230), and a leaf node without JetStream
 *   (4231) with its hub, whose JetStream runs under the domain "hub" (4232), a second leaf node of that hub on a
 *   release older than message schedules (4233), and one with two accounts, the second of which imports the first
 *   one's JetStream API without the pull subject (4234).
 * - Connection helpers (`createNatsClient`, `createNatsTlsClient`, `createNatsMtlsClient`, and so on)
 *   route to the correct server based on the `$useTls`/`$useMtls`/... flags.
 *
 * Cleanup (#[AfterScenario]):
 * - Stops consumer processes, deletes NATS streams, clears marker and retry-state files,
 *   removes the temporary config, and resets the Symfony cache. Exceptions during cleanup
 *   are intentionally swallowed to prevent cascade failures across independent scenarios.
 */
class NatsSetupContext implements Context
{
    /** The metadata entries NATS wrote itself when a scenario created the stream out-of-band. @var array<string, string> */
    private array $serversOwnMetadata = [];

    /** The serializer service the igbinary steps give a transport's `serializer:` key: the README's value. */
    private const IGBINARY_SERIALIZER = IgbinarySerializer::class;

    /** The token of the server in tests/nats/nats-token.conf, for the tests only. */
    private const TEST_TOKEN = 'test-only-token';

    /** The users of the two accounts of tests/nats/nats-import.conf, for the tests only (#216). */
    private const IMPORT_ORIGIN_USER = 'origin';
    private const IMPORT_ORIGIN_PASSWORD = 'origin-test-only';
    private const IMPORT_TARGET_USER = 'target';
    private const IMPORT_TARGET_PASSWORD = 'target-test-only';

    /** The functional app's signer that asks the scenario's signing service, by the id nonce_signer names it with. */
    private const SIGNING_SERVICE_SIGNER = 'App\Auth\SigningServiceNonceSigner';

    private ?Process $natsProcess = null;
    private ?Process $setupProcess = null;
    private ?Process $consumerProcess = null;
    /** The console command a step of the listing scenarios ran last (#217), with its output. */
    private ?Process $listingCommand = null;
    /** @var Process[] */
    private array $consumerProcesses = [];
    /** @var list<array{'exit code': int|null, 'error output': string}> How each consumer the last When step ran ended. */
    private array $consumerRuns = [];
    private string $testStreamName = 'stream';
    private string $testSubject = 'test.messages';
    private ?string $secondaryTestSubject = null;
    private ?string $secondStreamName = null;
    private string $failedStreamName = 'failed_stream';
    private string $failedSubject = 'fail.messages';
    private bool $shouldNatsBeRunning = false;
    private bool $useTls = false;
    private bool $useMtls = false;
    private bool $useStaleServer = false;
    private bool $useJwtServer = false;
    private bool $useTokenServer = false;
    /** Whether the scenario's transport is on the leaf node, whose streams live on the hub, where the checks look. */
    private bool $useLeafNode = false;
    /** Whether the scenario runs on the server with two accounts (4234), whose streams live in ORIGIN, where the checks look. */
    private bool $useImportServer = false;
    private ?Process $idleSendProcess = null;
    /** @var list<string> The variables of the commands' environment this scenario set. */
    private array $commandEnvironment = [];
    private ?string $seedFile = null;
    /** The .creds file the scenario's transport reads (creds_file): a copy of one generate.sh wrote, which the scenario replaces. */
    private ?string $credsFile = null;
    /** The process that holds a seed and signs nonces for SigningServiceNonceSigner, while a scenario runs one. */
    private ?Process $signingService = null;
    /** The connection that listens for the MSG_TERMINATED advisories of the transport's consumer, while it does. */
    private ?NatsClient $advisoryClient = null;
    private ?SubscriptionQueue $terminations = null;
    /** Every advisory of the transport's consumer, on $advisoryClient, while a scenario listens for them. */
    private ?SubscriptionQueue $consumerAdvisories = null;
    private int $messagesSent = 0;
    private int $messagesConsumed = 0;
    private string $testFilesDir;
    private string $retryStateDir;

    public function __construct()
    {
        $this->testFilesDir = __DIR__ . '/../../var/test_files';
        $this->retryStateDir = __DIR__ . '/../../var/retry_state';
    }

    #[Given('NATS server is running')]
    public function natsServerIsRunning(): void
    {
        $this->shouldNatsBeRunning = true;

        // Start NATS server (or verify it's already running in CI)
        $this->startNatsServer();

        // Give it a moment to fully initialize
        sleep(2);

        // Wait for NATS to be ready with improved error handling
        $this->waitForNatsToBeReady();
    }

    #[Given('NATS server is not running')]
    public function natsServerIsNotRunning(): void
    {
        $this->shouldNatsBeRunning = false;
        $this->stopNatsServer();
    }

    #[Given('I have a messenger transport configured with max age of :maxAge minutes')]
    #[Given('I have a messenger transport configured with max age of :maxAge minutes using :serializer')]
    public function iHaveAMessengerTransportConfiguredWithMaxAgeOfMinutes(int $maxAge, string $serializer = self::IGBINARY_SERIALIZER): void
    {
        // Create a temporary messenger configuration for testing
        $maxAgeSeconds = $maxAge * 60;

        // Create a test-specific configuration
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=%d'\n                serializer: '%s'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $maxAgeSeconds,
            $serializer
        );

        // Write temporary config file for the test environment
        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    /**
     * Creates a NATS stream via the JetStream API with minimal configuration.
     *
     * Note: this creates a "bare" stream with only name + subject - no retention
     * policy, storage type, or replication settings. This is intentional: it simulates
     * a pre-existing stream that the transport's setup() must gracefully handle
     * and update with its own configuration.
     */
    #[Given('the NATS stream already exists')]
    public function theNatsStreamAlreadyExists(): void
    {
        if (!$this->shouldNatsBeRunning) {
            throw new \RuntimeException('NATS must be running to create a stream');
        }

        // Create the stream manually using NATS client
        $client = $this->createNatsClient();
        $client->jetStream()->createStream($this->testStreamName, [$this->testSubject])->await();
    }

    /**
     * Creates the stream out-of-band with an operator-chosen subject list, such as a wildcard that already
     * covers the transport's own topic (#241): setup() must not send the topic again, which JetStream would
     * refuse as an overlap.
     */
    #[Given('the NATS stream already exists with subjects :subjects')]
    public function theNatsStreamAlreadyExistsWithSubjects(string $subjects): void
    {
        if (!$this->shouldNatsBeRunning) {
            throw new \RuntimeException('NATS must be running to create a stream');
        }

        $client = $this->createNatsClient();
        $client->jetStream()->createStream($this->testStreamName, array_map('trim', explode(',', $subjects)))->await();
    }

    /**
     * Creates the stream out-of-band with a placement, the way an operator pins a stream to tagged
     * servers via the nats CLI or Terraform.
     *
     * A STREAM.UPDATE payload that omits `placement` clears it on the server, so this is the fixture
     * that proves the transport echoes an existing placement back when the option is unset.
     */
    #[Given('the NATS stream already exists with placement tags :tags')]
    public function theNatsStreamAlreadyExistsWithPlacementTags(string $tags): void
    {
        if (!$this->shouldNatsBeRunning) {
            throw new \RuntimeException('NATS must be running to create a stream');
        }

        $client = $this->createNatsClient();
        $client->jetStream()->createStream(
            $this->testStreamName,
            [$this->testSubject],
            ['placement' => ['tags' => explode(',', $tags)]],
        )->await();
    }

    /**
     * Creates the stream out-of-band with both halves of a placement, the fixture for the merge on the
     * update path: setup() with one option set must keep the other half. A standalone server stores a
     * cluster name the way it stores tags, without acting on it.
     */
    #[Given('the NATS stream already exists with placement cluster :cluster and tags :tags')]
    public function theNatsStreamAlreadyExistsWithPlacementClusterAndTags(string $cluster, string $tags): void
    {
        if (!$this->shouldNatsBeRunning) {
            throw new \RuntimeException('NATS must be running to create a stream');
        }

        $client = $this->createNatsClient();
        $client->jetStream()->createStream(
            $this->testStreamName,
            [$this->testSubject],
            ['placement' => ['cluster' => $cluster, 'tags' => explode(',', $tags)]],
        )->await();
    }

    /**
     * Creates the stream out-of-band with metadata, the way an operator's tooling labels a stream
     * (`nats stream add --metadata`), and notes the entries NATS added itself (`_nats.ver` and others, from
     * 2.11 on), for {@see theMetadataNatsWritesItselfShouldBeAsItWas()}.
     *
     * A STREAM.UPDATE payload that omits `metadata` clears it on the server, so this is the fixture that proves
     * the transport sends the live map back, with the option set and unset.
     */
    #[Given('the NATS stream already exists with metadata :entries')]
    public function theNatsStreamAlreadyExistsWithMetadata(string $entries): void
    {
        if (!$this->shouldNatsBeRunning) {
            throw new \RuntimeException('NATS must be running to create a stream');
        }

        $client = $this->createNatsClient();
        $client->jetStream()->createStream(
            $this->testStreamName,
            [$this->testSubject],
            ['metadata' => self::metadataEntries($entries)],
        )->await();

        $this->serversOwnMetadata = $this->streamMetadata(true);
    }

    /**
     * Configures a transport whose stream metadata arrives through the DSN query string, as
     * stream_metadata[name]=value for each entry of "name=value,name=value".
     */
    #[Given('I have a messenger transport configured with stream metadata :entries')]
    public function iHaveAMessengerTransportConfiguredWithStreamMetadata(string $entries): void
    {
        $query = '';
        foreach (self::metadataEntries($entries) as $name => $value) {
            $query .= sprintf('&stream_metadata[%s]=%s', $name, $value);
        }

        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900%s'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $query
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * Configures a transport whose stream metadata is in its options, where an entry can have the null value that
     * removes it from the stream: a DSN has no null, `stream_metadata[name]=` being the empty string.
     */
    #[Given('I have a messenger transport configured to set the stream metadata :entries and to remove :names')]
    public function iHaveAMessengerTransportConfiguredToSetTheStreamMetadataAndToRemove(string $entries, string $names): void
    {
        $metadata = '';
        foreach (self::metadataEntries($entries) as $name => $value) {
            $metadata .= sprintf("                        %s: '%s'\n", $name, $value);
        }
        foreach (explode(',', $names) as $name) {
            $metadata .= sprintf("                        %s: ~\n", $name);
        }

        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                options:\n                    stream_metadata:\n%s                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $metadata
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * The stream's metadata without the entries NATS writes itself must be exactly these.
     */
    #[Then('the stream should have the metadata :entries')]
    public function theStreamShouldHaveTheMetadata(string $entries): void
    {
        $expected = self::metadataEntries($entries);
        ksort($expected);
        $actual = $this->streamMetadata(false);

        if ($actual !== $expected) {
            throw new \RuntimeException(sprintf('Expected the stream metadata %s, but got %s', json_encode($expected), json_encode($actual)));
        }
    }

    #[Then('the metadata NATS writes itself should be as it was')]
    public function theMetadataNatsWritesItselfShouldBeAsItWas(): void
    {
        $actual = $this->streamMetadata(true);

        if ($actual !== $this->serversOwnMetadata) {
            throw new \RuntimeException(sprintf("Expected NATS's own metadata %s, but got %s", json_encode($this->serversOwnMetadata), json_encode($actual)));
        }
    }

    /**
     * "name=value,name=value" as a map.
     *
     * @return array<string, string>
     */
    private static function metadataEntries(string $entries): array
    {
        $metadata = [];
        foreach (explode(',', $entries) as $entry) {
            [$name, $value] = explode('=', $entry, 2);
            $metadata[$name] = $value;
        }

        return $metadata;
    }

    /**
     * The stored stream metadata, sorted by name: the entries NATS writes itself (names starting with
     * `_nats.`), or all the others.
     *
     * @return array<string, string>
     */
    private function streamMetadata(bool $serversOwn): array
    {
        $streamInfo = $this->createNatsClient()->jetStream()->getStream($this->testStreamName)->await();
        $streamConfig = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];

        $metadata = [];
        foreach (is_array($streamConfig['metadata'] ?? null) ? $streamConfig['metadata'] : [] as $name => $value) {
            if (str_starts_with((string) $name, '_nats.') === $serversOwn) {
                $metadata[(string) $name] = (string) $value;
            }
        }
        ksort($metadata);

        return $metadata;
    }

    /**
     * Creates the stream out-of-band with a consumer limit, the way an operator would via the nats CLI
     * or Terraform.
     *
     * NATS up to 2.11 refuses to change max_consumers on an existing stream, so a transport that writes
     * that field unconditionally breaks setup() for such a stream. The bare stream created by the step
     * above cannot show this, because it leaves max_consumers at the server default.
     */
    #[Given('the NATS stream already exists with a consumer limit of :limit')]
    public function theNatsStreamAlreadyExistsWithAConsumerLimitOf(int $limit): void
    {
        if (!$this->shouldNatsBeRunning) {
            throw new \RuntimeException('NATS must be running to create a stream');
        }

        $client = $this->createNatsClient();
        $client->jetStream()->createStream(
            $this->testStreamName,
            [$this->testSubject],
            ['max_consumers' => $limit],
        )->await();
    }

    #[Then('the stream should have max consumers of :maxConsumers')]
    public function theStreamShouldHaveMaxConsumersOf(int $maxConsumers): void
    {
        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $config = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];
        $actual = $config['max_consumers'] ?? null;

        if ($actual !== $maxConsumers) {
            throw new \RuntimeException(
                sprintf('Expected max consumers of %d, but got %s', $maxConsumers, var_export($actual, true))
            );
        }
    }

    #[When('I run the messenger setup command')]
    public function iRunTheMessengerSetupCommand(): void
    {
        $command = [
            'php',
            'bin/console',
            'messenger:setup-transports',
            'test_transport',
            '--no-interaction',
            '--env=test'
        ];

        $this->setupProcess = new Process($command, __DIR__ . '/../..');
        $this->setupProcess->run();
    }

    /**
     * The setup command with -v: Symfony's default logger writes only errors to stderr at the normal verbosity, so a
     * warning of setup() shows only from -v on, as the consumer steps run with -vv.
     */
    #[When('I run the messenger setup command with its warnings shown')]
    public function iRunTheMessengerSetupCommandWithItsWarningsShown(): void
    {
        $this->setupProcess = new Process(
            ['php', 'bin/console', 'messenger:setup-transports', 'test_transport', '--no-interaction', '--env=test', '-v'],
            __DIR__ . '/../..'
        );
        $this->setupProcess->run();
    }

    #[When('I run the messenger setup command for both shared transports')]
    #[When('I run the messenger setup command for both transports')]
    public function iRunTheMessengerSetupCommandForBothSharedTransports(): void
    {
        $command = [
            'php',
            'bin/console',
            'messenger:setup-transports',
            '--no-interaction',
            '--env=test'
        ];

        $this->setupProcess = new Process($command, __DIR__ . '/../..');
        $this->setupProcess->run();
    }

    #[Then('the NATS stream should be created successfully')]
    public function theNatsStreamShouldBeCreatedSuccessfully(): void
    {
        if ($this->setupProcess->getExitCode() !== 0) {
            throw new \RuntimeException(
                sprintf(
                    'Setup command failed with exit code %d. Output: %s. Error: %s',
                    $this->setupProcess->getExitCode(),
                    $this->setupProcess->getOutput(),
                    $this->setupProcess->getErrorOutput()
                )
            );
        }

        // Verify the stream exists in NATS
        $this->verifyStreamExists();
    }

    #[Then('the stream should have a max age of :maxAge minutes')]
    public function theStreamShouldHaveAMaxAgeOfMinutes(int $maxAge): void
    {
        $expectedMaxAgeNanoseconds = $maxAge * 60 * 1_000_000_000; // Convert minutes to nanoseconds

        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $streamConfig = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];
        $actualMaxAge = (int) ($streamConfig['max_age'] ?? 0);

        if ($actualMaxAge !== $expectedMaxAgeNanoseconds) {
            throw new \RuntimeException(
                sprintf(
                    'Expected stream max age to be %d nanoseconds (%d minutes), but got %d nanoseconds',
                    $expectedMaxAgeNanoseconds,
                    $maxAge,
                    $actualMaxAge
                )
            );
        }
    }

    #[Then('the stream should be configured with the correct subject')]
    public function theStreamShouldBeConfiguredWithTheCorrectSubject(): void
    {
        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $streamConfig = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];
        $subjects = is_array($streamConfig['subjects'] ?? null) ? $streamConfig['subjects'] : [];

        if (!in_array($this->testSubject, $subjects)) {
            throw new \RuntimeException(
                sprintf(
                    'Expected stream to have subject "%s", but found subjects: %s',
                    $this->testSubject,
                    implode(', ', $subjects)
                )
            );
        }
    }

    #[Then('the setup should complete successfully')]
    public function theSetupShouldCompleteSuccessfully(): void
    {
        if ($this->setupProcess->getExitCode() !== 0) {
            throw new \RuntimeException(
                sprintf(
                    'Setup command failed with exit code %d. Output: %s. Error: %s',
                    $this->setupProcess->getExitCode(),
                    $this->setupProcess->getOutput(),
                    $this->setupProcess->getErrorOutput()
                )
            );
        }
    }

    #[Then('the existing stream configuration should be preserved')]
    public function theExistingStreamConfigurationShouldBePreserved(): void
    {
        // This step assumes the stream was created in a previous step
        // and verifies it still exists with correct configuration
        $this->verifyStreamExists();
        $this->theStreamShouldBeConfiguredWithTheCorrectSubject();
    }

    #[Then('the setup should fail with a connection error')]
    public function theSetupShouldFailWithAConnectionError(): void
    {
        if ($this->setupProcess->getExitCode() === 0) {
            throw new \RuntimeException('Expected setup command to fail, but it succeeded');
        }

        $output = $this->setupProcess->getOutput() . $this->setupProcess->getErrorOutput();

        if (!str_contains($output, 'Connection refused') && !str_contains($output, 'connection') && !str_contains($output, 'Connection')) {
            throw new \RuntimeException(
                sprintf(
                    'Expected connection error message, but got: %s',
                    $output
                )
            );
        }
    }

    /**
     * Verifies that the setup process produced a descriptive error message containing
     * at least one diagnostic keyword. This prevents false positives from trivially
     * short or generic output.
     */
    #[Then('the error message should be descriptive')]
    public function theErrorMessageShouldBeDescriptive(): void
    {
        $output = $this->setupProcess->getOutput() . $this->setupProcess->getErrorOutput();
        $trimmed = trim($output);

        if (strlen($trimmed) < 20) {
            throw new \RuntimeException(
                sprintf('Error message is too short to be descriptive (%d chars): %s', strlen($trimmed), $trimmed)
            );
        }

        $diagnosticKeywords = ['connection', 'refused', 'timeout', 'failed', 'error', 'nats', 'stream', 'exception', 'unable', 'could not'];
        $lowerOutput = strtolower($trimmed);
        foreach ($diagnosticKeywords as $keyword) {
            if (str_contains($lowerOutput, $keyword)) {
                return;
            }
        }

        throw new \RuntimeException(
            sprintf('Error message does not contain any diagnostic keywords (%s): %s', implode(', ', $diagnosticKeywords), $trimmed)
        );
    }

    #[Given('the NATS stream is set up')]
    public function theNatsStreamIsSetUp(): void
    {
        // Use the messenger setup command to create both stream and consumer via the transport's setup() method
        $this->iRunTheMessengerSetupCommand();
        $this->theNatsStreamShouldBeCreatedSuccessfully();

        // Purge any existing messages from the stream for clean test state
        try {
            $client = $this->createAppropriateNatsClient();
            $client->jetStream()->purgeStream($this->testStreamName)->await();
        } catch (\Exception $e) {
            // If we can't purge, only fail if it's not a "stream not found" error
            if (strpos($e->getMessage(), 'stream not found') === false) {
                throw new \RuntimeException("Failed to purge stream for clean test state: " . $e->getMessage());
            }
        }
    }

    #[When('I send :count messages to the transport')]
    public function iSendMessagesToTheTransport(int $count): void
    {
        $this->messagesSent += $count;

        // Use a simple command to send messages
        $command = [
            'php',
            'bin/console',
            'app:send-test-messages',
            (string) $count,
            '--env=test'
        ];

        $sendProcess = new Process($command, __DIR__ . '/../..');
        // Set timeout based on message count - allow 1 second per 100 messages minimum 60s
        $timeout = max(60, $count / 100);
        $sendProcess->setTimeout($timeout);
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to send messages. Exit code: %d. Output: %s. Error: %s',
                    $sendProcess->getExitCode(),
                    $sendProcess->getOutput(),
                    $sendProcess->getErrorOutput()
                )
            );
        }
    }

    #[Then('the messenger stats should show :count messages waiting')]
    public function theMessengerStatsShouldShowMessagesWaiting(int $count): void
    {
        $command = [
            'php',
            'bin/console',
            'messenger:stats',
            '--env=test'
        ];

        $statsProcess = new Process($command, __DIR__ . '/../..');
        $statsProcess->run();

        if (!$statsProcess->isSuccessful()) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to get messenger stats. Exit code: %d. Output: %s. Error: %s',
                    $statsProcess->getExitCode(),
                    $statsProcess->getOutput(),
                    $statsProcess->getErrorOutput()
                )
            );
        }

        // Symfony may render the table to either stderr or stdout depending on console version.
        $output = $statsProcess->getErrorOutput();
        if ($output === '') {
            $output = $statsProcess->getOutput();
        }

        // Parse the output to find the test_transport line and extract the message count
        $lines = explode("\n", $output);
        $messageCount = null;

        foreach ($lines as $line) {
            if (strpos($line, 'test_transport') !== false) {
                // Extract number from lines like "  test_transport   20  "
                if (preg_match('/test_transport\s+(\d+)/', $line, $matches)) {
                    $messageCount = (int) $matches[1];
                    break;
                }
            }
        }

        if ($messageCount === null) {
            throw new \RuntimeException(
                sprintf(
                    'Could not find test_transport in messenger:stats output: %s',
                    $output
                )
            );
        }

        if ($messageCount !== $count) {
            throw new \RuntimeException(
                sprintf(
                    'Expected %d messages waiting in messenger stats, but found %d. Full output: %s',
                    $count,
                    $messageCount,
                    $output
                )
            );
        }
    }

    #[When('I start a messenger consumer')]
    public function iStartAMessengerConsumer(): void
    {
        $command = [
            'php',
            'bin/console',
            'messenger:consume',
            'test_transport',
            '--limit=' . $this->messagesSent,
            '--time-limit=600', // Give more time
            '--sleep=0.1', // Reduce sleep between messages
            '--env=test',
            '-vv' // Verbose output to see what's happening
        ];

        $this->consumerProcess = new Process($command, __DIR__ . '/../..');
        $this->consumerProcess->setTimeout(600); // 10 minutes timeout
        $this->consumerProcess->start();
    }

    #[When('I wait for messages to be consumed')]
    public function iWaitForMessagesToBeConsumed(): void
    {
        if (!$this->consumerProcess) {
            throw new \RuntimeException('Consumer process not started');
        }

        // Wait for the consumer process to finish or timeout
        $this->consumerProcess->wait();

        // For debugging, let's see what the consumer output was
        $output = $this->consumerProcess->getOutput();
        $errorOutput = $this->consumerProcess->getErrorOutput();

        if (!$this->consumerProcess->isSuccessful()) {
            throw new \RuntimeException(
                sprintf(
                    'Consumer process failed. Exit code: %d. Output: %s. Error: %s',
                    $this->consumerProcess->getExitCode(),
                    $output,
                    $errorOutput
                )
            );
        }
    }

    /**
     * Verifies that all sent messages were consumed by the consumer process.
     *
     * The authoritative signal is the set of marker files written by the test message handler:
     * it creates exactly one unique `message_<id>.txt` per successfully-processed message and
     * refuses to overwrite, so the file count is an exact, order- and output-format-independent
     * measure of consumption. (Scenarios reset this directory via the "test files directory is
     * clean" step beforehand.) Console-output parsing is logged for diagnostics only and never
     * used to pass the assertion, because console formatting varies across Symfony console
     * versions.
     */
    #[Then('all :count messages should be consumed')]
    public function allMessagesShouldBeConsumed(int $count): void
    {
        if (!$this->consumerProcess) {
            throw new \RuntimeException('Consumer process not started');
        }

        $output = $this->consumerProcess->getOutput();
        $errorOutput = $this->consumerProcess->getErrorOutput();

        // Debug: show the consumer output to aid diagnosis on failure.
        echo "Consumer output:\n" . $output . "\n";
        if (!empty($errorOutput)) {
            echo "Consumer error output:\n" . $errorOutput . "\n";
        }

        $markerCount = $this->countConsumedMarkerFiles();
        $consoleCount = $this->countConsumedFromOutput($output);
        echo sprintf(
            "Consumption check: %d marker files, ~%d console confirmations (expected %d).\n",
            $markerCount,
            $consoleCount,
            $count
        );

        if ($markerCount < $count) {
            throw new \RuntimeException(
                sprintf(
                    'Expected %d messages to be consumed, but only %d marker file(s) were created. Consumer output: %s',
                    $count,
                    $markerCount,
                    $output
                )
            );
        }

        $this->messagesConsumed = $count;
    }

    /**
     * Counts the unique per-message marker files written by the test message handler.
     */
    private function countConsumedMarkerFiles(): int
    {
        if (!is_dir($this->testFilesDir)) {
            return 0;
        }

        $files = glob($this->testFilesDir . '/message_*.txt');

        return $files !== false ? count($files) : 0;
    }

    /**
     * Best-effort count of consumption confirmations in consumer stdout, aggregated across all
     * known output formats (not broken on the first matching pattern). Advisory/diagnostic only -
     * never used to pass the assertion.
     */
    private function countConsumedFromOutput(string $output): int
    {
        $total = 0;
        foreach (['/\[OK\].*consumed/i', '/Received message.*from transport/i', '/Processing message/i'] as $pattern) {
            $matches = preg_match_all($pattern, $output);
            if ($matches !== false) {
                $total += $matches;
            }
        }

        return $total;
    }

    /**
     * Starts multiple consumer processes in parallel, each with its own message limit.
     *
     * Each consumer runs `messenger:consume test_transport --limit=N` as a background
     * process. A 50ms delay is introduced between starts to reduce startup race conditions.
     * Timeout scales with message count to accommodate slow serializers (e.g., JSON).
     */
    #[When('I start :consumerCount consumers that each process :messagesPerConsumer messages')]
    public function iStartConsumersThatEachProcessMessages(int $consumerCount, int $messagesPerConsumer): void
    {
        $this->consumerProcesses = [];

        for ($i = 1; $i <= $consumerCount; $i++) {
            $command = [
                'php',
                'bin/console',
                'messenger:consume',
                'test_transport',
                '--limit=' . $messagesPerConsumer,
                '--time-limit=600', // 10 minutes for high volume processing (for json especially)
                '--env=test',
                '-v'
            ];

            $process = new Process($command, __DIR__ . '/../..');
            // Set timeout based on message count - allow time for processing
            $timeout = max(600, ($messagesPerConsumer / 10)); // 10 messages per second estimate
            $process->setTimeout($timeout + 60); // Add buffer
            $process->start();

            $this->consumerProcesses[] = $process;

            // Small delay between starting consumers
            usleep(50000); // 50ms
        }
    }

    #[When('I wait for the consumers to finish')]
    public function iWaitForTheConsumersToFinish(): void
    {
        if (empty($this->consumerProcesses)) {
            throw new \RuntimeException('No consumer processes started');
        }

        // Wait for all consumer processes to finish
        foreach ($this->consumerProcesses as $index => $process) {
            $process->wait();

            if (!$process->isSuccessful()) {
                $output = $process->getOutput();
                $errorOutput = $process->getErrorOutput();

                throw new \RuntimeException(
                    sprintf(
                        'Consumer process %d failed. Exit code: %d. Output: %s. Error: %s',
                        $index + 1,
                        $process->getExitCode(),
                        $output,
                        $errorOutput
                    )
                );
            }
        }

        // Give a bit more time for final acknowledgments to be processed
        sleep(1);
    }

    #[Then(':count messages should have been processed by the consumers')]
    public function messagesShouldHaveBeenProcessedByTheConsumers(int $count): void
    {
        $totalProcessed = 0;

        foreach ($this->consumerProcesses as $index => $process) {
            $output = $process->getOutput();

            // Count "Consumed message" lines in output
            $consumedLines = substr_count($output, '[OK] Consumed message');
            $totalProcessed += $consumedLines;
        }

        if ($totalProcessed !== $count) {
            throw new \RuntimeException(
                sprintf(
                    'Expected %d total messages to be processed by consumers, but found %d processed',
                    $count,
                    $totalProcessed
                )
            );
        }
    }

    #[When('I start :consumerCount consumer that processes :messageCount messages')]
    public function iStartConsumerThatProcessesMessages(int $consumerCount, int $messageCount): void
    {
        $this->startConsumersThatProcessMessages('test_transport', $consumerCount, $messageCount);
    }

    #[When('I start a consumer of the second transport that processes :messageCount messages')]
    public function iStartAConsumerOfTheSecondTransportThatProcessesMessages(int $messageCount): void
    {
        $this->startConsumersThatProcessMessages('test_transport_two', 1, $messageCount);
    }

    private function startConsumersThatProcessMessages(string $transport, int $consumerCount, int $messageCount): void
    {
        $this->consumerProcesses = [];

        for ($i = 1; $i <= $consumerCount; $i++) {
            $command = [
                'php',
                'bin/console',
                'messenger:consume',
                $transport,
                '--limit=' . $messageCount,
                '--time-limit=1800', // 30 minutes for extreme volume processing
                '--env=test',
                '-v'
            ];

            $process = new Process($command, __DIR__ . '/../..');
            // Set timeout based on message count - allow time for processing
            $timeout = max(300, ($messageCount / 10)); // 10 messages per second estimate with buffer
            $process->setTimeout($timeout + 300); // Add 5-minute buffer
            $process->start();

            $this->consumerProcesses[] = $process;

            // Small delay between starting consumers
            usleep(100000); // 100ms
        }

        echo "Started $consumerCount consumer(s) to process $messageCount messages each\n";
    }

    #[Given('NATS TLS server is running')]
    public function natsTlsServerIsRunning(): void
    {
        $this->shouldNatsBeRunning = true;
        $this->useTls = true;

        $this->startNatsServer();
        sleep(2);
        $this->waitForNatsTlsToBeReady();
    }

    #[Given('I have a TLS messenger transport configured using :serializer')]
    public function iHaveATlsMessengerTransportConfiguredUsing(string $serializer): void
    {
        $caFile = realpath(__DIR__ . '/../../../nats/certs/ca.pem');

        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream+tls://admin:password@localhost:4223/%s/%s?stream_max_age=900&tls_handshake_first=true&tls_ca_file=%s&tls_verify_peer=true&tls_peer_name=localhost'\n                serializer: '%s'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $caFile,
            $serializer
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    #[Given('NATS mTLS server is running')]
    public function natsMtlsServerIsRunning(): void
    {
        $this->shouldNatsBeRunning = true;
        $this->useTls = true;
        $this->useMtls = true;

        $this->startNatsServer();
        sleep(2);
        $this->waitForNatsMtlsToBeReady();
    }

    #[Given('I have an mTLS messenger transport configured')]
    public function iHaveAnMtlsMessengerTransportConfigured(): void
    {
        $caFile = realpath(__DIR__ . '/../../../nats/certs/ca.pem');
        $certFile = realpath(__DIR__ . '/../../../nats/certs/client-cert.pem');
        $keyFile = realpath(__DIR__ . '/../../../nats/certs/client-key.pem');

        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream+tls://admin:password@localhost:4224/%s/%s?stream_max_age=900&tls_handshake_first=true&tls_ca_file=%s&tls_cert_file=%s&tls_key_file=%s&tls_verify_peer=true&tls_peer_name=localhost'\n                serializer: '%s'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $caFile,
            $certFile,
            $keyFile,
            self::IGBINARY_SERIALIZER
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    #[Given('I have a messenger transport configured with NATS retry handler')]
    public function iHaveAMessengerTransportConfiguredWithNatsRetryHandler(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&retry_handler=nats'\n                serializer: '%s'\n                retry_strategy:\n                    max_retries: 0\n        routing:\n            'App\\Async\\FailingMessage': test_transport\n            'App\\Async\\WarningOnWakeupMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            self::IGBINARY_SERIALIZER
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    /**
     * The NATS retry handler with a max_deliver cap, and Symfony's retry strategy left at its framework
     * default (3 retries) instead of max_retries: 0. Uses the native PHP serializer, so a retry Symfony sends
     * is published normally unless the transport leaves it out.
     */
    #[Given('I have a messenger transport configured with NATS retry handler, max deliver of :maxDeliver and Symfony\'s default retry strategy')]
    public function iHaveAMessengerTransportConfiguredWithNatsRetryHandlerMaxDeliverAndSymfonysDefaultRetryStrategy(int $maxDeliver): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&retry_handler=nats&max_deliver=%d'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\FailingMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $maxDeliver
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    /**
     * Configures the NATS retry handler with a max_deliver cap, so NATS stops redelivering a
     * permanently-failing message after the given number of attempts instead of looping forever.
     */
    #[Given('I have a messenger transport configured with NATS retry handler and max deliver of :maxDeliver')]
    public function iHaveAMessengerTransportConfiguredWithNatsRetryHandlerAndMaxDeliver(int $maxDeliver): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&retry_handler=nats&max_deliver=%d'\n                serializer: '%s'\n                retry_strategy:\n                    max_retries: 0\n        routing:\n            'App\\Async\\FailingMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $maxDeliver,
            self::IGBINARY_SERIALIZER
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    /**
     * Configures the transport with synchronous (double) acknowledgement enabled.
     */
    #[Given('I have a messenger transport configured with synchronous acknowledgement')]
    public function iHaveAMessengerTransportConfiguredWithSynchronousAcknowledgement(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&ack_sync=true'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    /**
     * Publishes to the transport's subject a payload no serializer of this transport decodes, as a producer with
     * another serializer, or a corrupted message, leaves it.
     */
    #[Given('a message the transport cannot decode is published to its subject')]
    public function aMessageTheTransportCannotDecodeIsPublishedToItsSubject(): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            // igbinary, but no envelope: what another application's publisher could put on the subject.
            $client->jetStream()->publish($this->testSubject, (string) igbinary_serialize('not an envelope'))->await();
        } finally {
            $client->disconnect()->await();
        }
    }

    /**
     * Two workers, one after the other, each for 3 s, as a supervisor starts a new one after an exit. How each one
     * ended is kept for {@see onlyAConsumerBeforeSymfonyMessenger81ShouldHaveStoppedOnTheDecodeError()}.
     */
    #[When('two messenger consumers run one after the other for :seconds seconds each')]
    public function twoMessengerConsumersRunOneAfterTheOtherForSecondsEach(int $seconds): void
    {
        $this->consumerRuns = [];
        foreach ([1, 2] as $worker) {
            $process = new Process(
                ['php', 'bin/console', 'messenger:consume', 'test_transport', '--time-limit=' . $seconds, '--sleep=0.1', '--env=test'],
                __DIR__ . '/../..'
            );
            $process->setTimeout($seconds + 30);
            $process->run();
            $this->consumerRuns[] = ['exit code' => $process->getExitCode(), 'error output' => $process->getErrorOutput()];
        }
    }

    /**
     * How a message that cannot be decoded ends the workers, as with Symfony's own transports: from Symfony Messenger
     * 8.1 on it goes to the worker as the decoding failure, and both run to their time limit; before 8.1 the first
     * worker stops on the decode error, after the transport TERMed the message, and the second, which does not get
     * it, runs to its time limit. In nats mode up to 5.9.0 every worker stopped, as NATS brought the NAKed message back.
     */
    #[Then('only a consumer before Symfony Messenger 8.1 should have stopped, on the decode error')]
    public function onlyAConsumerBeforeSymfonyMessenger81ShouldHaveStoppedOnTheDecodeError(): void
    {
        if (count($this->consumerRuns) !== 2) {
            throw new \RuntimeException(sprintf('Expected two consumer runs, got %d', count($this->consumerRuns)));
        }

        $passesOn = (new \ReflectionClass(\Symfony\Component\Messenger\Exception\MessageDecodingFailedException::class))->hasMethod('wrap');
        [$first, $second] = $this->consumerRuns;
        $firstStopped = $first['exit code'] !== 0 && str_contains($first['error output'], 'not a valid Symfony Messenger Envelope');
        if ($passesOn ? $first['exit code'] !== 0 : !$firstStopped) {
            throw new \RuntimeException(sprintf(
                'Expected the first consumer to %s; it exited with %s: %s',
                $passesOn ? 'run to its time limit (Symfony Messenger 8.1 or later)' : 'stop on the decode error (Symfony Messenger before 8.1)',
                var_export($first['exit code'], true),
                trim($first['error output']),
            ));
        }
        if ($second['exit code'] !== 0) {
            throw new \RuntimeException(sprintf('Expected the second consumer to run to its time limit; it exited with %s: %s', var_export($second['exit code'], true), trim($second['error output'])));
        }
    }

    /**
     * The transport's consumer delivered the message once, redelivered nothing, and has nothing left to deliver or to
     * wait for: it was TERMed. A NAK brought it back at once.
     */
    #[Then('the message that could not be decoded should have been delivered once and settled')]
    public function theMessageThatCouldNotBeDecodedShouldHaveBeenDeliveredOnceAndSettled(): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            $info = $client->jetStream()->getConsumer($this->testStreamName, 'client')->await()->raw;
        } finally {
            $client->disconnect()->await();
        }

        $delivered = is_array($info['delivered'] ?? null) ? ($info['delivered']['consumer_seq'] ?? null) : null;
        $state = [
            'deliveries' => $delivered,
            'redelivered' => $info['num_redelivered'] ?? null,
            'ack pending' => $info['num_ack_pending'] ?? null,
            'pending' => $info['num_pending'] ?? null,
        ];
        if ($state !== ['deliveries' => 1, 'redelivered' => 0, 'ack pending' => 0, 'pending' => 0]) {
            throw new \RuntimeException('Expected one delivery and nothing left, got ' . json_encode($state));
        }
    }

    /**
     * The transport's consumer has nothing left to deliver or to wait for, however many times Symfony retried the
     * message: its deliveries were settled.
     */
    #[Then('the message that could not be decoded should have been settled')]
    public function theMessageThatCouldNotBeDecodedShouldHaveBeenSettled(): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            $info = $client->jetStream()->getConsumer($this->testStreamName, 'client')->await()->raw;
        } finally {
            $client->disconnect()->await();
        }

        $state = ['ack pending' => $info['num_ack_pending'] ?? null, 'pending' => $info['num_pending'] ?? null];
        if ($state !== ['ack pending' => 0, 'pending' => 0]) {
            throw new \RuntimeException('Expected nothing left, got ' . json_encode($state));
        }
    }

    /**
     * A serializer whose decode() throws a plain \RuntimeException instead of a MessageDecodingFailedException
     * (#126): App\Serializer\ErrorSerializer, which encodes through Symfony's PhpSerializer and always throws
     * from decode(). Routes App\Async\TestMessage so "I send :count messages to the transport" can send through it.
     */
    #[Given('I have a messenger transport configured with retry handler :handler, an ack wait of 1 second and a serializer whose decode always fails')]
    public function iHaveAMessengerTransportConfiguredWithRetryHandlerAnAckWaitOfOneSecondAndASerializerWhoseDecodeAlwaysFails(string $handler): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&retry_handler=%s&ack_wait=1'\n                serializer: 'App\\Serializer\\ErrorSerializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $handler
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    /**
     * As {@see iHaveAMessengerTransportConfiguredWithRetryHandlerAnAckWaitOfOneSecondAndASerializerWhoseDecodeAlwaysFails()},
     * with max_deliver added, so NATS stops redelivering the message the serializer cannot decode (#126).
     */
    #[Given('I have a messenger transport configured with retry handler :handler, an ack wait of 1 second, max deliver of :maxDeliver and a serializer whose decode always fails')]
    public function iHaveAMessengerTransportConfiguredWithRetryHandlerAnAckWaitOfOneSecondMaxDeliverAndASerializerWhoseDecodeAlwaysFails(string $handler, int $maxDeliver): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&retry_handler=%s&ack_wait=1&max_deliver=%d'\n                serializer: 'App\\Serializer\\ErrorSerializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $handler,
            $maxDeliver
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    /**
     * Whether a custom serializer's decode() exception becomes a MessageDecodingFailedException before the
     * transport sees it: the same discriminator
     * {@see onlyAConsumerBeforeSymfonyMessenger81ShouldHaveStoppedOnTheDecodeError()} uses, since
     * MessageDecodingFailedException::wrap() was added in Symfony Messenger 8.1.0, the release boundary of
     * FrameworkBundle's SigningSerializer wrapper too: it puts that serializer around every transport serializer
     * whenever a message type requires a signature, which turns any exception of decode() into a
     * MessageDecodingFailedException before the transport sees it (#126).
     */
    private function messengerWrapsTheSerializersExceptionAsADecodingFailure(): bool
    {
        return (new \ReflectionClass(\Symfony\Component\Messenger\Exception\MessageDecodingFailedException::class))->hasMethod('wrap');
    }

    /**
     * Both consumers {@see twoMessengerConsumersRunOneAfterTheOtherForSecondsEach()} met the serializer's exception
     * as this Symfony Messenger release does (#126): from 8.1 on, through FrameworkBundle's SigningSerializer
     * wrapper {@see messengerWrapsTheSerializersExceptionAsADecodingFailure()}, the first consumer settles it as a
     * decoding failure and runs to its time limit, and the second, which never meets it (the message is already
     * settled), does too. Before 8.1, nothing settles it, and both consumers stop on it.
     */
    #[Then('both consumers\' exit codes should match what this Symfony Messenger release does with the serializer\'s exception')]
    public function bothConsumersExitCodesShouldMatchWhatThisSymfonyMessengerReleaseDoesWithTheSerializersException(): void
    {
        if (count($this->consumerRuns) !== 2) {
            throw new \RuntimeException(sprintf('Expected two consumer runs, got %d', count($this->consumerRuns)));
        }

        if ($this->messengerWrapsTheSerializersExceptionAsADecodingFailure()) {
            foreach ($this->consumerRuns as $i => $run) {
                if ($run['exit code'] !== 0) {
                    throw new \RuntimeException(sprintf(
                        'Expected consumer %d to run to its time limit (Symfony Messenger 8.1 or later); it exited with %s: %s',
                        $i + 1,
                        var_export($run['exit code'], true),
                        trim($run['error output']),
                    ));
                }
            }
            if (!str_contains($this->consumerRuns[0]['error output'], 'schema registry: connection refused')) {
                throw new \RuntimeException('Expected the first consumer\'s error output to name the serializer\'s exception, got ' . trim($this->consumerRuns[0]['error output']));
            }

            return;
        }

        foreach ($this->consumerRuns as $i => $run) {
            if ($run['exit code'] === 0 || !str_contains($run['error output'], 'schema registry: connection refused')) {
                throw new \RuntimeException(sprintf(
                    'Expected consumer %d to stop on the serializer\'s exception; it exited with %s: %s',
                    $i + 1,
                    var_export($run['exit code'], true),
                    trim($run['error output']),
                ));
            }
        }
    }

    /**
     * The two consumers {@see twoMessengerConsumersRunOneAfterTheOtherForSecondsEach()} met the serializer's
     * exception as this Symfony Messenger release does, with max_deliver: 1 (#126): from 8.1 on, through
     * FrameworkBundle's SigningSerializer wrapper
     * {@see messengerWrapsTheSerializersExceptionAsADecodingFailure()}, the first consumer settles it as a decoding
     * failure with one delivery, and the second, which never meets it, runs to its time limit too. Before 8.1, the
     * first stops on the exception and the second, finding nothing left to deliver once NATS stopped redelivering
     * at max_deliver, runs to its time limit.
     */
    #[Then('the two consumers\' exit codes should match what this Symfony Messenger release does with the serializer\'s exception at max_deliver')]
    public function theTwoConsumersExitCodesShouldMatchWhatThisSymfonyMessengerReleaseDoesWithTheSerializersExceptionAtMaxDeliver(): void
    {
        if (count($this->consumerRuns) !== 2) {
            throw new \RuntimeException(sprintf('Expected two consumer runs, got %d', count($this->consumerRuns)));
        }

        [$first, $second] = $this->consumerRuns;

        if ($this->messengerWrapsTheSerializersExceptionAsADecodingFailure()) {
            foreach ([$first, $second] as $i => $run) {
                if ($run['exit code'] !== 0) {
                    throw new \RuntimeException(sprintf(
                        'Expected consumer %d to run to its time limit (Symfony Messenger 8.1 or later); it exited with %s: %s',
                        $i + 1,
                        var_export($run['exit code'], true),
                        trim($run['error output']),
                    ));
                }
            }
            if (!str_contains($first['error output'], 'schema registry: connection refused')) {
                throw new \RuntimeException('Expected the first consumer\'s error output to name the serializer\'s exception, got ' . trim($first['error output']));
            }

            return;
        }

        if ($first['exit code'] === 0 || !str_contains($first['error output'], 'schema registry: connection refused')) {
            throw new \RuntimeException(sprintf(
                'Expected the first consumer to stop on the serializer\'s exception; it exited with %s: %s',
                var_export($first['exit code'], true),
                trim($first['error output']),
            ));
        }
        if ($second['exit code'] !== 0) {
            throw new \RuntimeException(sprintf('Expected the second consumer to run to its time limit; it exited with %s: %s', var_export($second['exit code'], true), trim($second['error output'])));
        }
    }

    /**
     * The transport's consumer settled the serializer's exception as this Symfony Messenger release settles it
     * (#126): from 8.1 on, through FrameworkBundle's SigningSerializer wrapper
     * {@see messengerWrapsTheSerializersExceptionAsADecodingFailure()}, it is a decoding failure, settled with one
     * delivery, as {@see theMessageThatCouldNotBeDecodedShouldHaveBeenDeliveredOnceAndSettled()} asserts. Before
     * 8.1, nothing settles it: the message is delivered twice, an ack_wait apart, with one redelivery and one
     * pending acknowledgement.
     */
    #[Then('the message the serializer could not decode should have been delivered as this Symfony Messenger release delivers it')]
    public function theMessageTheSerializerCouldNotDecodeShouldHaveBeenDeliveredAsThisSymfonyMessengerReleaseDeliversIt(): void
    {
        if ($this->messengerWrapsTheSerializersExceptionAsADecodingFailure()) {
            $this->theMessageThatCouldNotBeDecodedShouldHaveBeenDeliveredOnceAndSettled();

            return;
        }

        $client = $this->createAppropriateNatsClient();
        try {
            $info = $client->jetStream()->getConsumer($this->testStreamName, 'client')->await()->raw;
        } finally {
            $client->disconnect()->await();
        }

        $delivered = is_array($info['delivered'] ?? null) ? ($info['delivered']['consumer_seq'] ?? null) : null;
        $state = [
            'deliveries' => $delivered,
            'redelivered' => $info['num_redelivered'] ?? null,
            'ack pending' => $info['num_ack_pending'] ?? null,
        ];
        if ($state !== ['deliveries' => 2, 'redelivered' => 1, 'ack pending' => 1]) {
            throw new \RuntimeException('Expected 2 deliveries, 1 redelivered and 1 pending acknowledgement, got ' . json_encode($state));
        }
    }

    /**
     * The transport's consumer published the advisories this Symfony Messenger release publishes for the
     * serializer's exception (#126): from 8.1 on, through FrameworkBundle's SigningSerializer wrapper
     * {@see messengerWrapsTheSerializersExceptionAsADecodingFailure()}, it is settled with one delivery, so the
     * server published one MSG_TERMINATED and no MAX_DELIVERIES, whether max_deliver is set or not. Before 8.1,
     * nothing settles it: without max_deliver the server published no advisory; with max_deliver it published one
     * MAX_DELIVERIES once the delivery's ack_wait expired.
     */
    #[Then('the transport\'s consumer should have published the advisories this Symfony Messenger release publishes for the serializer\'s exception :withMaxDeliver max_deliver')]
    public function theTransportsConsumerShouldHavePublishedTheAdvisoriesThisSymfonyMessengerReleasePublishesForTheSerializersException(string $withMaxDeliver): void
    {
        if ($this->messengerWrapsTheSerializersExceptionAsADecodingFailure()) {
            $this->theTransportsConsumerShouldHavePublishedForStreamSequence('MSG_TERMINATED', 1);

            return;
        }

        if ($withMaxDeliver === 'with') {
            $this->theTransportsConsumerShouldHavePublishedForStreamSequence('MAX_DELIVERIES', 1);

            return;
        }

        $this->theTransportsConsumerShouldHavePublishedNoAdvisory();
    }

    /**
     * No NAK, TERM or MAX_DELIVERIES advisory of the transport's consumer, for
     * {@see theTransportsConsumerShouldHavePublishedTheAdvisoriesThisSymfonyMessengerReleasePublishesForTheSerializersException()}:
     * before Symfony Messenger 8.1, nothing settles the serializer's exception, so the server published none
     * (#126).
     */
    private function theTransportsConsumerShouldHavePublishedNoAdvisory(): void
    {
        if ($this->advisoryClient === null || $this->consumerAdvisories === null) {
            throw new \RuntimeException('Nothing listened for the advisories of the consumer');
        }

        $published = [];
        try {
            $this->consumerAdvisories->setTimeout(0.5);
            while (($advisory = $this->consumerAdvisories->next()) !== null) {
                $kind = explode('.', $advisory->subject)[4] ?? '';
                if (in_array($kind, ['MSG_NAKED', 'MSG_TERMINATED', 'MAX_DELIVERIES'], true)) {
                    $published[] = $kind;
                }
            }
        } finally {
            $this->advisoryClient->disconnect()->await();
            $this->advisoryClient = null;
            $this->consumerAdvisories = null;
        }

        if ($published !== []) {
            throw new \RuntimeException('Expected no NAK, TERM or MAX_DELIVERIES advisory, got ' . json_encode($published));
        }
    }

    /**
     * Starts listening for the advisory NATS publishes for each TERM of the transport's consumer, MSG_TERMINATED, which
     * {@see itsOneDeliveryShouldHaveBeenAcknowledgedNotTermed()} counts. An ACK publishes none.
     */
    #[Given('I listen for the TERMs of the transport\'s consumer')]
    public function iListenForTheTermsOfTheTransportsConsumer(): void
    {
        $this->advisoryClient = $this->createAppropriateNatsClient();
        $this->terminations = $this->advisoryClient
            ->subscribeQueue('$JS.EVENT.ADVISORY.CONSUMER.MSG_TERMINATED.' . $this->testStreamName . '.client')
            ->await();
        $this->advisoryClient->flush()->await();
    }

    #[When('I send :count message whose __wakeup raises a suppressed warning')]
    #[When('I send :count messages whose __wakeup raises a suppressed warning')]
    public function iSendMessagesWhoseWakeupRaisesASuppressedWarning(int $count): void
    {
        $this->messagesSent = $count;

        $sendProcess = new Process(
            ['php', 'bin/console', 'app:send-warning-on-wakeup-messages', (string) $count, '--env=test'],
            __DIR__ . '/../..'
        );
        $sendProcess->setTimeout(60);
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(sprintf(
                'Failed to send the messages. Exit code: %d. Output: %s. Error: %s',
                $sendProcess->getExitCode(),
                $sendProcess->getOutput(),
                $sendProcess->getErrorOutput()
            ));
        }
    }

    /**
     * The handler of the message ran, once: on 5.10.0 the warning its __wakeup() raises made it a message that cannot
     * be decoded, and the handler never ran (#122).
     */
    #[Then('the message whose __wakeup raised a warning should have been handled once')]
    public function theMessageWhoseWakeupRaisedAWarningShouldHaveBeenHandledOnce(): void
    {
        $file = $this->testFilesDir . '/warning_on_wakeup_1.txt';
        $runs = file_exists($file) ? (int) file_get_contents($file) : 0;
        if ($runs !== 1) {
            throw new \RuntimeException(sprintf(
                "Expected the handler to run once, it ran %d times.\nConsumer output: %s\nConsumer error: %s",
                $runs,
                $this->consumerProcess?->getOutput() ?? 'N/A',
                $this->consumerProcess?->getErrorOutput() ?? 'N/A'
            ));
        }
    }

    /**
     * The transport's consumer delivered the message once, redelivered nothing, has nothing left to deliver or to wait
     * for, and its acknowledgement floor is that delivery; NATS published no MSG_TERMINATED for it, which a TERM would
     * have, so the delivery was acknowledged.
     */
    #[Then('its one delivery should have been acknowledged, not TERMed')]
    public function itsOneDeliveryShouldHaveBeenAcknowledgedNotTermed(): void
    {
        if ($this->advisoryClient === null || $this->terminations === null) {
            throw new \RuntimeException('Nothing listened for the TERMs of the consumer');
        }

        $client = $this->createAppropriateNatsClient();
        try {
            $info = $client->jetStream()->getConsumer($this->testStreamName, 'client')->await()->raw;
        } finally {
            $client->disconnect()->await();
        }

        $terms = 0;
        try {
            $this->terminations->setTimeout(0.5);
            while ($this->terminations->next() !== null) {
                $terms++;
            }
        } finally {
            $this->advisoryClient->disconnect()->await();
            $this->advisoryClient = null;
            $this->terminations = null;
        }

        $delivered = is_array($info['delivered'] ?? null) ? ($info['delivered']['consumer_seq'] ?? null) : null;
        $ackFloor = is_array($info['ack_floor'] ?? null) ? ($info['ack_floor']['consumer_seq'] ?? null) : null;
        $state = [
            'deliveries' => $delivered,
            'acknowledged up to' => $ackFloor,
            'redelivered' => $info['num_redelivered'] ?? null,
            'ack pending' => $info['num_ack_pending'] ?? null,
            'pending' => $info['num_pending'] ?? null,
            'TERMs' => $terms,
        ];
        $expected = ['deliveries' => 1, 'acknowledged up to' => 1, 'redelivered' => 0, 'ack pending' => 0, 'pending' => 0, 'TERMs' => 0];
        if ($state !== $expected) {
            throw new \RuntimeException('Expected one delivery, acknowledged, and nothing left, got ' . json_encode($state));
        }
    }

    #[Given('I have a messenger transport with failure transport configured')]
    public function iHaveAMessengerTransportWithFailureTransportConfigured(): void
    {
        $this->iHaveAMessengerTransportWithFailureTransportConfiguredUsingTheSerializer('messenger.transport.native_php_serializer');
    }

    /**
     * Both transports use the given serializer service, so a message the retry or the failure transport
     * re-sends goes through it too.
     */
    #[Given('I have a messenger transport with failure transport configured using the :serializer serializer')]
    public function iHaveAMessengerTransportWithFailureTransportConfiguredUsingTheSerializer(string $serializer): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        failure_transport: failed_transport\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: '%s'\n                retry_strategy:\n                    max_retries: 1\n                    delay: 100\n                    multiplier: 1\n            failed_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: '%s'\n        routing:\n            'App\\Async\\FailingMessage': test_transport\n            'App\\Async\\WarningOnWakeupMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $serializer,
            $this->failedStreamName,
            $this->failedSubject,
            $serializer
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    #[Given('the failure stream is set up')]
    public function theFailureStreamIsSetUp(): void
    {
        $command = [
            'php',
            'bin/console',
            'messenger:setup-transports',
            'failed_transport',
            '--no-interaction',
            '--env=test'
        ];

        $process = new Process($command, __DIR__ . '/../..');
        $process->run();

        if ($process->getExitCode() !== 0) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to set up failure transport. Exit code: %d. Output: %s. Error: %s',
                    $process->getExitCode(),
                    $process->getOutput(),
                    $process->getErrorOutput()
                )
            );
        }
    }

    #[Given('the retry state directory is clean')]
    public function theRetryStateDirectoryIsClean(): void
    {
        if (is_dir($this->retryStateDir)) {
            $files = glob($this->retryStateDir . '/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        } else {
            mkdir($this->retryStateDir, 0755, true);
        }
    }

    #[When('I send :count retryable failing message')]
    #[When('I send :count retryable failing messages')]
    public function iSendRetryableFailingMessages(int $count): void
    {
        $this->messagesSent += $count;

        $command = [
            'php',
            'bin/console',
            'app:send-failing-messages',
            (string) $count,
            '--retryable',
            '--env=test'
        ];

        $sendProcess = new Process($command, __DIR__ . '/../..');
        $sendProcess->setTimeout(60);
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to send failing messages. Exit code: %d. Output: %s. Error: %s',
                    $sendProcess->getExitCode(),
                    $sendProcess->getOutput(),
                    $sendProcess->getErrorOutput()
                )
            );
        }
    }

    #[When('I send :count always-failing message')]
    #[When('I send :count always-failing messages')]
    public function iSendAlwaysFailingMessages(int $count): void
    {
        $this->messagesSent += $count;

        $command = [
            'php',
            'bin/console',
            'app:send-failing-messages',
            (string) $count,
            '--env=test'
        ];

        $sendProcess = new Process($command, __DIR__ . '/../..');
        $sendProcess->setTimeout(60);
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to send failing messages. Exit code: %d. Output: %s. Error: %s',
                    $sendProcess->getExitCode(),
                    $sendProcess->getOutput(),
                    $sendProcess->getErrorOutput()
                )
            );
        }
    }

    #[When('I start a messenger consumer with high limit')]
    public function iStartAMessengerConsumerWithHighLimit(): void
    {
        $command = [
            'php',
            'bin/console',
            'messenger:consume',
            'test_transport',
            '--limit=10',
            '--time-limit=30',
            '--sleep=0.1',
            '--env=test',
            '-vv'
        ];

        $this->consumerProcess = new Process($command, __DIR__ . '/../..');
        $this->consumerProcess->setTimeout(60);
        $this->consumerProcess->start();
    }

    #[When('I wait for the consumer to finish or timeout')]
    public function iWaitForTheConsumerToFinishOrTimeout(): void
    {
        if (!$this->consumerProcess) {
            throw new \RuntimeException('Consumer process not started');
        }

        $this->consumerProcess->wait();

        // Consumer may exit with non-zero when all messages fail,
        // which is expected in failure scenarios.
        $output = $this->consumerProcess->getOutput();
        $errorOutput = $this->consumerProcess->getErrorOutput();

        echo "Consumer output:\n" . $output . "\n";
        if (!empty($errorOutput)) {
            echo "Consumer error output:\n" . $errorOutput . "\n";
        }
    }

    /**
     * Verifies a retryable message was successfully processed on its second attempt.
     *
     * The test message handler writes a marker file `failing_message_1.txt` containing
     * the attempt number when it finally succeeds. This step asserts that:
     * 1. The marker file exists (message was eventually handled)
     * 2. The file content contains "Attempt: 2" (it failed once and succeeded on retry)
     *
     * This indirectly validates the NAK retry mechanism: the first attempt fails,
     * NATS redelivers via NAK, and the second attempt succeeds.
     */
    #[Then('the retryable message should have been processed successfully')]
    public function theRetryableMessageShouldHaveBeenProcessedSuccessfully(): void
    {
        $successFile = $this->testFilesDir . '/failing_message_1.txt';

        if (!file_exists($successFile)) {
            $consumerOutput = $this->consumerProcess ? $this->consumerProcess->getOutput() : 'N/A';
            $consumerError = $this->consumerProcess ? $this->consumerProcess->getErrorOutput() : 'N/A';
            throw new \RuntimeException(
                sprintf(
                    "Expected retryable message to be processed successfully (marker file '%s' not found).\nConsumer output: %s\nConsumer error: %s",
                    $successFile,
                    $consumerOutput,
                    $consumerError
                )
            );
        }

        $content = file_get_contents($successFile);
        if (!str_contains($content, 'Attempt: 2')) {
            throw new \RuntimeException(
                sprintf('Expected message to succeed on attempt 2, but file content was: %s', $content)
            );
        }
    }

    /**
     * Verifies that an always-failing message was delivered exactly the expected number of times.
     *
     * The failing handler records every delivery attempt in `retry_state/message_<id>.attempt`. For a
     * permanently-failing message under `retry_handler: nats` with `max_deliver=N`, NATS must redeliver
     * it exactly N times and then stop (rather than redelivering forever). The handler must also never
     * have produced a success marker for it.
     */
    #[Then('the always-failing message should have been attempted :times time')]
    #[Then('the always-failing message should have been attempted :times times')]
    public function theAlwaysFailingMessageShouldHaveBeenAttemptedTimes(int $times): void
    {
        $attemptFile = $this->retryStateDir . '/message_1.attempt';

        if (!file_exists($attemptFile)) {
            $consumerOutput = $this->consumerProcess ? $this->consumerProcess->getOutput() : 'N/A';
            throw new \RuntimeException(
                sprintf("Expected the always-failing message to be delivered, but no attempt marker was recorded.\nConsumer output: %s", $consumerOutput)
            );
        }

        $attempts = (int) file_get_contents($attemptFile);
        if ($attempts !== $times) {
            $consumerOutput = $this->consumerProcess ? $this->consumerProcess->getOutput() : 'N/A';
            throw new \RuntimeException(
                sprintf("Expected the always-failing message to be delivered exactly %d time(s), but it was delivered %d time(s).\nConsumer output: %s", $times, $attempts, $consumerOutput)
            );
        }

        if (file_exists($this->testFilesDir . '/failing_message_1.txt')) {
            throw new \RuntimeException('An always-failing message must never produce a success marker.');
        }
    }

    /**
     * Checks how often the consumer warned, in nats mode, that Symfony's retry strategy is on (#94). The functional
     * app has no Monolog: FrameworkBundle's default logger writes warnings to the consumer's stderr, which the
     * transport gets through the bundle. The transport warns once per transport object, so once per consumer process
     * however many retry copies it leaves out, and not at all with max_retries: 0.
     */
    #[Then('the consumer should have warned once that Symfony\'s retry strategy is on')]
    public function theConsumerShouldHaveWarnedOnceThatSymfonysRetryStrategyIsOn(): void
    {
        $this->assertSymfonysRetryStrategyWarnings(1);
    }

    #[Then('the consumer should not have warned that Symfony\'s retry strategy is on')]
    public function theConsumerShouldNotHaveWarnedThatSymfonysRetryStrategyIsOn(): void
    {
        $this->assertSymfonysRetryStrategyWarnings(0);
    }

    /**
     * The same, for a Scenario Outline whose rows expect different counts: 0 where Symfony retries nothing, 1 where it
     * retried a message and the transport left the copy out (#125).
     */
    #[Then('the consumer should have warned :count time that Symfony\'s retry strategy is on')]
    #[Then('the consumer should have warned :count times that Symfony\'s retry strategy is on')]
    public function theConsumerShouldHaveWarnedTimesThatSymfonysRetryStrategyIsOn(int $count): void
    {
        $this->assertSymfonysRetryStrategyWarnings($count);
    }

    private function assertSymfonysRetryStrategyWarnings(int $expected): void
    {
        if (!$this->consumerProcess) {
            throw new \RuntimeException('Consumer process not started');
        }

        $output = $this->consumerProcess->getOutput() . $this->consumerProcess->getErrorOutput();
        $warning = sprintf(
            'retry_handler=nats on stream "%s", subject "%s": Symfony\'s retry strategy retried a message that NATS redelivers itself. Set max_retries: 0 on this transport',
            $this->testStreamName,
            $this->testSubject
        );
        $warnings = substr_count($output, $warning);

        if ($warnings !== $expected) {
            throw new \RuntimeException(
                sprintf("Expected the warning that Symfony's retry strategy is on %d time(s), but found it %d time(s).\nConsumer output: %s", $expected, $warnings, $output)
            );
        }
    }

    /**
     * Verifies that the failure transport received the expected number of permanently
     * failed messages by parsing `messenger:stats` output for the `failed_transport` queue.
     *
     * A 2-second sleep precedes the stats check to allow NATS → failure transport routing
     * to complete. This validates the TERM retry handler path: after max retries are
     * exhausted, the message is forwarded to Symfony's configured failure transport.
     */
    #[Then('the failure transport should contain :count message')]
    #[Then('the failure transport should contain :count messages')]
    public function theFailureTransportShouldContainMessages(int $count): void
    {
        // Give a moment for the failure transport to receive the message
        sleep(2);

        $command = [
            'php',
            'bin/console',
            'messenger:stats',
            '--env=test'
        ];

        $statsProcess = new Process($command, __DIR__ . '/../..');
        $statsProcess->run();

        // The table is on stdout (Symfony Messenger 7.4 and later; 6.4 wrote it to stderr), and stderr also carries
        // what the transports logged, such as the permission error of a user who may not ask for consumer info (#127).
        $output = $statsProcess->getOutput() . $statsProcess->getErrorOutput();

        if (!preg_match('/failed_transport\s+(\d+)/', $output, $matches)) {
            throw new \RuntimeException(
                sprintf('Could not find failed_transport in messenger:stats output: %s', $output)
            );
        }

        $actualCount = (int) $matches[1];

        if ($actualCount !== $count) {
            throw new \RuntimeException(
                sprintf(
                    'Expected %d message(s) in failure transport, but found %d. Full output: %s',
                    $count,
                    $actualCount,
                    $output
                )
            );
        }
    }

    /**
     * The transports of "I have a messenger transport with failure transport configured", with the failure transport
     * logging in as the user "failure" of tests/nats/nats.conf and auto setup disabled: the admin set its stream up, as
     * an operator does for a worker in production. That user may only publish to the failure transport's topic and
     * subscribe to the reply inboxes, "_INBOX.>", where JetStream's acknowledgement of each publish arrives: the grants
     * the README lists for a failure transport's own credentials (#130).
     */
    #[Given('the failure transport logs in as its own user, who may only publish to its topic and receive its replies')]
    public function theFailureTransportLogsInAsItsOwnUser(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        failure_transport: failed_transport\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: 'messenger.transport.native_php_serializer'\n                retry_strategy:\n                    max_retries: 1\n                    delay: 100\n                    multiplier: 1\n            failed_transport:\n                dsn: 'nats-jetstream://failure:failure@localhost:4222/%s/%s?stream_max_age=900&auto_setup=false'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\FailingMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $this->failedStreamName,
            $this->failedSubject,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * The messages the failure stream holds, read as the admin: `messenger:stats` would ask with the failure
     * transport's own credentials, which a restricted user may not use for that.
     */
    #[Then('the failure stream should hold :count message')]
    #[Then('the failure stream should hold :count messages')]
    public function theFailureStreamShouldHoldMessages(int $count): void
    {
        $client = $this->createNatsClient();
        try {
            $streamInfo = $client->jetStream()->getStream($this->failedStreamName)->await();
        } finally {
            $client->disconnect()->await();
        }

        $state = is_array($streamInfo->raw['state'] ?? null) ? $streamInfo->raw['state'] : [];
        $actualCount = (int) ($state['messages'] ?? 0);
        if ($actualCount !== $count) {
            throw new \RuntimeException(sprintf('Expected the failure stream to hold %d message(s), but it holds %d', $count, $actualCount));
        }
    }

    /**
     * Nothing left to deliver or settle on the transport's consumer, read as the admin: every delivery was
     * acknowledged or TERMed. A worker that stopped before it settled a delivery leaves it pending, and the next worker
     * receives it again once ack_wait has passed.
     */
    #[Then('the transport\'s consumer should have no delivery pending')]
    public function theTransportsConsumerShouldHaveNoDeliveryPending(): void
    {
        $client = $this->createNatsClient();
        try {
            $info = $client->jetStream()->getConsumer($this->testStreamName, 'client')->await()->raw;
        } finally {
            $client->disconnect()->await();
        }

        $state = [
            'ack pending' => $info['num_ack_pending'] ?? null,
            'pending' => $info['num_pending'] ?? null,
        ];
        if ($state !== ['ack pending' => 0, 'pending' => 0]) {
            $output = $this->consumerProcess !== null ? $this->consumerProcess->getOutput() . $this->consumerProcess->getErrorOutput() : '';
            throw new \RuntimeException(sprintf("Expected nothing pending on the transport's consumer, got %s.\nConsumer output: %s", json_encode($state), $output));
        }
    }

    #[Given('I have a messenger transport configured with stream max bytes of :maxBytes')]
    public function iHaveAMessengerTransportConfiguredWithStreamMaxBytes(int $maxBytes): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&stream_max_bytes=%d'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $maxBytes
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    #[Given('I have a messenger transport configured with stream max messages of :maxMessages')]
    public function iHaveAMessengerTransportConfiguredWithStreamMaxMessages(int $maxMessages): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&stream_max_messages=%d'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $maxMessages
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * Configures a transport whose stream placement tags arrive through the DSN query string, in the
     * comma-separated form an operator would use there.
     */
    #[Given('I have a messenger transport configured with stream placement tags :tags')]
    public function iHaveAMessengerTransportConfiguredWithStreamPlacementTags(string $tags): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&stream_placement_tags=%s'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $tags
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * Configures a transport whose stream placement cluster arrives through the DSN query string.
     */
    #[Given('I have a messenger transport configured with stream placement cluster :cluster')]
    public function iHaveAMessengerTransportConfiguredWithStreamPlacementCluster(string $cluster): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&stream_placement_cluster=%s'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $cluster
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * Configures a transport whose numeric stream limits are all supplied via the DSN query string.
     *
     * Query-string values arrive as PHP strings (`parse_str()`), so this exercises
     * {@see \IDCT\NatsMessenger\TypeCoercion}'s string→int coercion end-to-end: the values must be
     * coerced and applied to the real JetStream stream. The fixed values match the reused assertions
     * (`stream_max_age=900` is 15 minutes, `stream_max_bytes=1048576`, `stream_max_messages=100`).
     */
    #[Given('I have a messenger transport configured with numeric stream limits supplied via the DSN query string')]
    public function iHaveAMessengerTransportConfiguredWithNumericLimitsViaDsnQueryString(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&stream_max_bytes=1048576&stream_max_messages=100'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    #[Given('I have a messenger transport configured with memory stream storage')]
    public function iHaveAMessengerTransportConfiguredWithMemoryStreamStorage(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_storage=memory'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    #[Given('I have a messenger transport configured with auto setup enabled')]
    public function iHaveAMessengerTransportConfiguredWithAutoSetupEnabled(): void
    {
        $this->writeAutoSetupTransportConfiguration(true);
    }

    #[Given('I have a messenger transport configured with auto setup disabled')]
    public function iHaveAMessengerTransportConfiguredWithAutoSetupDisabled(): void
    {
        $this->writeAutoSetupTransportConfiguration(false);
    }

    /**
     * Deletes the durable consumer behind the transport's back.
     *
     * Stands in for what NATS does on its own once a consumer has been idle for inactive_threshold.
     */
    #[When('the durable consumer :consumerName is deleted from JetStream')]
    public function theDurableConsumerIsDeletedFromJetStream(string $consumerName): void
    {
        $client = $this->createNatsClient();
        $client->jetStream()->deleteConsumer($this->testStreamName, $consumerName)->await();
    }

    /**
     * Asserts the stream exists without going through the setup command.
     */
    #[Then('the NATS stream should exist')]
    public function theNatsStreamShouldExist(): void
    {
        $this->verifyStreamExists();
    }

    #[Then('the NATS stream should not exist')]
    public function theNatsStreamShouldNotExist(): void
    {
        $client = $this->createNatsClient();

        try {
            $client->jetStream()->getStream($this->testStreamName)->await();
        } catch (\Exception) {
            return;
        }

        throw new \RuntimeException(
            sprintf('Stream "%s" exists, but no provisioning should have happened.', $this->testStreamName)
        );
    }

    /**
     * The send of one message fails with NATS's refusal of the transport's consumer on a work-queue stream (err_code
     * 10100, #237), and the error names the consumer that reads the subjects and auto_setup, the option to turn off.
     */
    #[Then('sending a message should fail naming the consumer :consumerName that reads the work-queue stream')]
    public function sendingAMessageShouldFailNamingTheConsumerThatReadsTheWorkQueueStream(string $consumerName): void
    {
        $process = new Process(['php', 'bin/console', 'app:send-test-messages', '1', '--env=test'], __DIR__ . '/../..');
        $process->setTimeout(60);
        $process->run();

        $this->assertCommandFailedSaying($process, 'filtered consumer not unique on workqueue stream. A stream with work-queue retention lets only one consumer read a subject');
        $this->assertCommandFailedSaying($process, sprintf('the consumer "%s" already reads the subjects of this transport\'s consumer "client"', $consumerName));
        $this->assertCommandFailedSaying($process, 'turn auto_setup off for it');
    }

    /**
     * The stream's consumers, read as the admin, are exactly the one named: a transport that only sends created none.
     */
    #[Then('the NATS stream should have only the consumer :consumerName')]
    public function theNatsStreamShouldHaveOnlyTheConsumerOfTheWorkQueueScenarios(string $consumerName): void
    {
        $client = $this->createNatsClient();
        try {
            $names = array_map(static fn (\IDCT\NATS\JetStream\Models\ConsumerInfo $consumer): string => $consumer->name, $client->jetStream()->listConsumers($this->testStreamName)->await());
        } finally {
            $client->disconnect()->await();
        }

        if ($names !== [$consumerName]) {
            throw new \RuntimeException(sprintf('Expected only the consumer "%s" on stream "%s", got %s', $consumerName, $this->testStreamName, json_encode($names)));
        }
    }

    #[Given('I have a messenger transport configured with max messages per subject of :maxMessages')]
    public function iHaveAMessengerTransportConfiguredWithMaxMessagesPerSubject(int $maxMessages): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_messages_per_subject=%d'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $maxMessages,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    #[Given('I have two messenger transports sharing the same stream with subjects :firstSubject and :secondSubject')]
    public function iHaveTwoMessengerTransportsSharingTheSameStreamWithSubjects(string $firstSubject, string $secondSubject): void
    {
        $this->testSubject = $firstSubject;
        $this->secondaryTestSubject = $secondSubject;

        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: 'messenger.transport.native_php_serializer'\n            test_transport_two:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $this->testStreamName,
            $secondSubject,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * Two transports sharing one stream, both with deduplication, and the test message routed to both: Symfony
     * hands the second transport the envelope the first returned, deduplication id included.
     */
    #[Given('I have two deduplicating messenger transports sharing the same stream with subjects :firstSubject and :secondSubject, the test message routed to both')]
    public function iHaveTwoDeduplicatingMessengerTransportsSharingTheSameStreamWithTheTestMessageRoutedToBoth(string $firstSubject, string $secondSubject): void
    {
        $this->testSubject = $firstSubject;
        $this->secondaryTestSubject = $secondSubject;

        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&deduplicate=true'\n                serializer: 'messenger.transport.native_php_serializer'\n            test_transport_two:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&deduplicate=true'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': [test_transport, test_transport_two]\n",
            $this->testStreamName,
            $this->testSubject,
            $this->testStreamName,
            $secondSubject,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    #[Then('the NATS stream should hold exactly :count messages')]
    #[Then('the NATS stream should hold :count message')]
    #[Then('the NATS stream should hold :count messages')]
    public function theNatsStreamShouldHoldExactlyMessages(int $count): void
    {
        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $state = is_array($streamInfo->raw['state'] ?? null) ? $streamInfo->raw['state'] : [];
        $actualCount = (int) ($state['messages'] ?? 0);

        if ($actualCount !== $count) {
            throw new \RuntimeException(sprintf('Expected the stream to hold exactly %d messages, but it holds %d', $count, $actualCount));
        }
    }

    #[Then('the stream should have max bytes of :maxBytes')]
    public function theStreamShouldHaveMaxBytesOf(int $maxBytes): void
    {
        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $streamConfig = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];
        $actualMaxBytes = (int) ($streamConfig['max_bytes'] ?? 0);

        if ($actualMaxBytes !== $maxBytes) {
            throw new \RuntimeException(
                sprintf(
                    'Expected stream max bytes to be %d, but got %d',
                    $maxBytes,
                    $actualMaxBytes
                )
            );
        }
    }

    #[Then('the stream should have max messages of :maxMessages')]
    public function theStreamShouldHaveMaxMessagesOf(int $maxMessages): void
    {
        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $streamConfig = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];
        $actualMaxMessages = (int) ($streamConfig['max_msgs'] ?? 0);

        if ($actualMaxMessages !== $maxMessages) {
            throw new \RuntimeException(
                sprintf(
                    'Expected stream max messages to be %d, but got %d',
                    $maxMessages,
                    $actualMaxMessages
                )
            );
        }
    }

    #[Then('the stream should have placement tags :tags')]
    public function theStreamShouldHavePlacementTags(string $tags): void
    {
        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $streamConfig = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];
        $placement = is_array($streamConfig['placement'] ?? null) ? $streamConfig['placement'] : [];
        $actualTags = is_array($placement['tags'] ?? null) ? array_values($placement['tags']) : [];
        $expectedTags = explode(',', $tags);

        if ($actualTags !== $expectedTags) {
            throw new \RuntimeException(
                sprintf(
                    'Expected stream placement tags [%s], but got [%s]',
                    implode(', ', $expectedTags),
                    implode(', ', $actualTags)
                )
            );
        }
    }

    #[Then('the stream should have placement cluster :cluster')]
    public function theStreamShouldHavePlacementCluster(string $cluster): void
    {
        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $streamConfig = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];
        $placement = is_array($streamConfig['placement'] ?? null) ? $streamConfig['placement'] : [];
        $actualCluster = $placement['cluster'] ?? null;

        if ($actualCluster !== $cluster) {
            throw new \RuntimeException(sprintf(
                'Expected stream placement cluster "%s", but got %s',
                $cluster,
                is_string($actualCluster) ? sprintf('"%s"', $actualCluster) : 'none',
            ));
        }
    }

    #[Then('the stream should use memory storage')]
    public function theStreamShouldUseMemoryStorage(): void
    {
        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $streamConfig = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];
        $storage = $streamConfig['storage'] ?? null;

        if ($storage !== 'memory') {
            throw new \RuntimeException(sprintf('Expected stream storage to be memory, but got %s', var_export($storage, true)));
        }
    }

    #[Then('the stream should have max messages per subject of :maxMessages')]
    public function theStreamShouldHaveMaxMessagesPerSubjectOf(int $maxMessages): void
    {
        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $streamConfig = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];
        $actualMaxMessages = (int) ($streamConfig['max_msgs_per_subject'] ?? 0);

        if ($actualMaxMessages !== $maxMessages) {
            throw new \RuntimeException(
                sprintf(
                    'Expected stream max messages per subject to be %d, but got %d',
                    $maxMessages,
                    $actualMaxMessages
                )
            );
        }
    }

    #[Then('the stream should include the shared subjects')]
    public function theStreamShouldIncludeTheSharedSubjects(): void
    {
        if ($this->secondaryTestSubject === null) {
            throw new \RuntimeException('No secondary shared subject was configured for this scenario.');
        }

        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $streamConfig = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];
        $subjects = is_array($streamConfig['subjects'] ?? null) ? $streamConfig['subjects'] : [];

        foreach ([$this->testSubject, $this->secondaryTestSubject] as $expectedSubject) {
            if (!in_array($expectedSubject, $subjects, true)) {
                throw new \RuntimeException(
                    sprintf('Expected shared stream to contain subject "%s", but subjects were: %s', $expectedSubject, implode(', ', $subjects))
                );
            }
        }
    }

    /**
     * Pins the whole subjects list, unlike {@see theStreamShouldIncludeTheSharedSubjects()}'s contains-check: a
     * wrong shape of mergeSubjects() that adds the topic back onto a stream whose wildcard already covers it
     * (#241) would pass a contains-check but not this one.
     */
    #[Then('the stream\'s subjects should be exactly :subjects')]
    public function theStreamsSubjectsShouldBeExactly(string $subjects): void
    {
        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $streamConfig = is_array($streamInfo->raw['config'] ?? null) ? $streamInfo->raw['config'] : [];
        $actual = is_array($streamConfig['subjects'] ?? null) ? array_map('strval', $streamConfig['subjects']) : [];
        $expected = array_map('trim', explode(',', $subjects));

        if ($actual !== $expected) {
            throw new \RuntimeException(
                sprintf('Expected the stream\'s subjects to be exactly [%s], but got [%s]', implode(', ', $expected), implode(', ', $actual))
            );
        }
    }

    /**
     * Verifies that the NATS stream contains at most the expected number of messages.
     * Used to test stream eviction behavior when max_msgs limit is set.
     */
    #[Then('the NATS stream should contain at most :maxCount messages')]
    public function theNatsStreamShouldContainAtMostMessages(int $maxCount): void
    {
        $client = $this->createNatsClient();
        $streamInfo = $client->jetStream()->getStream($this->testStreamName)->await();
        $state = is_array($streamInfo->raw['state'] ?? null) ? $streamInfo->raw['state'] : [];
        $actualCount = (int) ($state['messages'] ?? 0);

        if ($actualCount > $maxCount) {
            throw new \RuntimeException(
                sprintf(
                    'Expected stream to contain at most %d messages, but found %d',
                    $maxCount,
                    $actualCount
                )
            );
        }
    }

    /**
     * Verifies that a named consumer exists on the NATS stream by querying the
     * JetStream consumer API directly.
     */
    #[Then('the NATS stream should have a consumer named :consumerName')]
    public function theNatsStreamShouldHaveAConsumerNamed(string $consumerName): void
    {
        $client = $this->createNatsClient();

        try {
            $consumerInfo = $client->jetStream()->getConsumer($this->testStreamName, $consumerName)->await();
        } catch (\Exception $e) {
            throw new \RuntimeException(
                sprintf('Consumer "%s" not found on stream "%s": %s', $consumerName, $this->testStreamName, $e->getMessage())
            );
        }

        if ($consumerInfo->name !== $consumerName) {
            throw new \RuntimeException(
                sprintf('Expected consumer name "%s", but got "%s"', $consumerName, $consumerInfo->name)
            );
        }
    }

    #[Given('I have a messenger transport configured with consumer name :consumerName')]
    public function iHaveAMessengerTransportConfiguredWithConsumerName(string $consumerName): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&consumer=%s'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $consumerName
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * The test transport on the consumer $consumerName as the user "nopull" of tests/nats/nats.conf, who may do
     * everything but pull from a consumer named "worker" (#130), with auto setup disabled: the admin set the stream and
     * the consumer up, as an operator does for a worker in production. Its pulls wait up to 60 s (max_batch_timeout),
     * beyond the 30 s the failing consumer's process may run, so a refusal reported only when the pull expires fails
     * the scenario instead of passing a second later.
     */
    #[Given('the transport\'s user may not pull from the consumer :consumerName')]
    public function theTransportsUserMayNotPullFromTheConsumer(string $consumerName): void
    {
        if ($consumerName !== 'worker') {
            throw new \RuntimeException('tests/nats/nats.conf denies the user "nopull" the pulls from a consumer named "worker", not ' . $consumerName);
        }

        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://nopull:nopull@localhost:4222/%s/%s?stream_max_age=900&consumer=%s&auto_setup=false&max_batch_timeout=60'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $consumerName
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * A worker whose pulls the server refuses stops with the error naming the stream, the consumer and the subject its
     * user needs to publish to, and a nonzero exit code (#130). It used to read each refused pull as an empty one, after
     * max_batch_timeout plus a second: with the 60 s of the transport above, client 2.30.1 keeps the process in its
     * first pull past the 30 s timeout, and so does a refusal reported only when the pull expires.
     */
    #[Then('a messenger consumer should fail naming the permission to publish to :subject')]
    public function aMessengerConsumerShouldFailNamingThePermissionToPublishTo(string $subject): void
    {
        $process = new Process(
            ['php', 'bin/console', 'messenger:consume', 'test_transport', '--limit=1', '--time-limit=10', '--sleep=0.1', '--env=test'],
            __DIR__ . '/../..'
        );
        $process->setTimeout(30);
        $process->run();

        $this->assertCommandFailedSaying($process, sprintf(
            'Cannot pull from NATS stream "%s", consumer "worker". Grant the worker permission to publish to "%s".',
            $this->testStreamName,
            $subject,
        ));
    }

    /**
     * The server with two accounts (tests/nats/nats-import.conf, port 4234, #216): ORIGIN holds the streams, and TARGET
     * imports the account info, stream info and consumer info under JS.origin.API, but not the pull subject. Waits until
     * a client in ORIGIN reaches its JetStream.
     */
    #[Given('the NATS server whose second account imports the first one\'s JetStream API without the pull subject is running')]
    public function theNatsServerWhoseSecondAccountImportsTheJetStreamApiWithoutThePullSubjectIsRunning(): void
    {
        $this->shouldNatsBeRunning = true;
        $this->useImportServer = true;

        $this->startNatsServer();
        $this->waitForTestServer('nats-import', 4234, $this->createNatsImportOriginClient(...));
    }

    /** The test transport on the consumer $consumerName in the account ORIGIN, which holds the stream and sets it up. */
    #[Given('I have a messenger transport configured with consumer name :consumerName in the account that holds the stream')]
    public function iHaveAMessengerTransportInTheAccountThatHoldsTheStream(string $consumerName): void
    {
        $this->writeTransportThatLogsInWith(4234, [
            'username' => self::IMPORT_ORIGIN_USER,
            'password' => self::IMPORT_ORIGIN_PASSWORD,
            'consumer' => $consumerName,
        ]);
    }

    /**
     * The test transport on the consumer $consumerName in the account TARGET, which reaches ORIGIN's JetStream under
     * JS.origin.API without the pull subject. auto_setup is off, as the stream and the consumer were set up in ORIGIN,
     * and request_timeout is 1 s, so that its worker stops about 3 s after its first pull.
     */
    #[Given('I have a messenger transport configured with consumer name :consumerName in the account that imports the JetStream API without the pull subject')]
    public function iHaveAMessengerTransportInTheAccountThatImportsTheJetStreamApiWithoutThePullSubject(string $consumerName): void
    {
        $this->writeTransportThatLogsInWith(4234, [
            'username' => self::IMPORT_TARGET_USER,
            'password' => self::IMPORT_TARGET_PASSWORD,
            'consumer' => $consumerName,
            'jetstream_api_prefix' => 'JS.origin.API',
            'auto_setup' => 'false',
            'request_timeout' => '1',
        ]);
    }

    /**
     * A worker whose every pull meets no responders while its question finds the consumer stops with the error naming
     * the pull subject nothing serves, and a nonzero exit code, once that has lasted three times request_timeout
     * (#216). It used to read each such pull as an empty one and poll for ever. The step waits for the worker's own
     * exit: the command has no time limit, and the process's timeout of 30 s, ten times what the worker takes, fails a
     * worker that never stops.
     */
    #[Then('a messenger consumer should fail naming the pull subject nothing serves :subject')]
    public function aMessengerConsumerShouldFailNamingThePullSubjectNothingServes(string $subject): void
    {
        $process = new Process(
            ['php', 'bin/console', 'messenger:consume', 'test_transport', '--limit=1', '--sleep=0.1', '--env=test'],
            __DIR__ . '/../..'
        );
        $process->setTimeout(30);
        $process->run();

        $this->assertCommandFailedSaying($process, sprintf('Cannot pull from NATS stream "%s", consumer "worker": for', $this->testStreamName));
        $this->assertCommandFailedSaying($process, sprintf(
            'so nothing serves "%s". Check the account\'s import or export of that subject, or a subject mapping.',
            $subject,
        ));
    }

    /**
     * The test transport as the user "own_inbox" of tests/nats/nats.conf, who may subscribe only under its own inbox
     * prefix, "own_inbox.>", and publish anywhere (#195), with inbox_prefix set to that prefix in the options: every
     * inbox of the transport's client, the request inbox and the pull's, is then under it.
     */
    #[Given('I have a messenger transport whose user may subscribe only under its own inbox prefix, with inbox_prefix set to it')]
    public function iHaveAMessengerTransportWhoseUserMaySubscribeOnlyUnderItsOwnInboxPrefixWithInboxPrefix(): void
    {
        $this->writeOwnInboxTransportConfig("                options:\n                    inbox_prefix: 'own_inbox'\n");
    }

    /**
     * The same user without inbox_prefix: the client subscribes its request inbox under its own _INBOX, which the server
     * refuses that user.
     */
    #[Given('I have a messenger transport whose user may subscribe only under its own inbox prefix, without inbox_prefix')]
    public function iHaveAMessengerTransportWhoseUserMaySubscribeOnlyUnderItsOwnInboxPrefixWithoutInboxPrefix(): void
    {
        $this->writeOwnInboxTransportConfig('');
    }

    /**
     * A send of one message fails, and the error names the reply-inbox wildcard the user would need to subscribe to: the
     * client's request inbox is refused before the send can read JetStream's acknowledgement.
     */
    #[Then('sending a message should fail naming the reply-inbox wildcard :wildcard')]
    public function sendingAMessageShouldFailNamingTheReplyInboxWildcard(string $wildcard): void
    {
        $process = new Process(['php', 'bin/console', 'app:send-test-messages', '1', '--env=test'], __DIR__ . '/../..');
        $process->setTimeout(60);
        $process->run();

        $this->assertCommandFailedSaying($process, sprintf(
            'Grant the account subscribe permission for the reply-inbox wildcard "%s"',
            $wildcard,
        ));
    }

    private function writeOwnInboxTransportConfig(string $options): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://own_inbox:own_inbox@localhost:4222/%s/%s?stream_max_age=900'\n%s                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $options,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * No user or password in the DSN: the connection authenticates only with the NKey seed, whose public key is
     * the NKey user in tests/nats/nats.conf. The seed goes in the transport's options, as the README recommends.
     */
    #[Given('I have a messenger transport configured with an NKey seed')]
    public function iHaveAMessengerTransportConfiguredWithAnNkeySeed(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://localhost:4222/%s/%s?stream_max_age=900'\n                options:\n                    nkey_seed: '%s'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $this->credentials()['nkey_user']['seed']
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * A valid seed, of a user no server lists.
     */
    #[Given('I have a messenger transport configured with an NKey seed the server does not know')]
    public function iHaveAMessengerTransportConfiguredWithAnNkeySeedTheServerDoesNotKnow(): void
    {
        $this->writeTransportThatLogsInWith(4222, ['nkey_seed' => $this->credentials()['unknown_user']['seed']]);
    }

    #[Given('I have a messenger transport configured with a JWT and no NKey seed')]
    public function iHaveAMessengerTransportConfiguredWithAJwtAndNoNkeySeed(): void
    {
        $this->writeTransportThatLogsInWith(4222, ['jwt' => $this->credentials()['jwt_user']['jwt']]);
    }

    #[Given('I have a messenger transport configured with a public NKey and no seed')]
    public function iHaveAMessengerTransportConfiguredWithAPublicNkeyAndNoSeed(): void
    {
        $this->writeTransportThatLogsInWith(4222, ['nkey' => $this->credentials()['nkey_user']['public']]);
    }

    #[Given('I have a messenger transport configured with an NKey seed next to a password')]
    public function iHaveAMessengerTransportConfiguredWithAnNkeySeedNextToAPassword(): void
    {
        $this->writeTransportThatLogsInWith(4222, ['nkey_seed' => $this->credentials()['nkey_user']['seed'], 'username' => 'admin', 'password' => 'password']);
    }

    /**
     * The README's other form. A DSN usually comes from an environment variable, so a seed in it never reaches the
     * options the bundle sees.
     */
    #[Given('I have a messenger transport with the NKey seed in the DSN query')]
    public function iHaveAMessengerTransportWithTheNkeySeedInTheDsnQuery(): void
    {
        $this->writeTransportThatLogsInWith(4222, [], '&nkey_seed=' . $this->credentials()['nkey_user']['seed']);
    }

    #[Given('I have a messenger transport configured with an NKey seed and its public key')]
    public function iHaveAMessengerTransportConfiguredWithAnNkeySeedAndItsPublicKey(): void
    {
        $user = $this->credentials()['nkey_user'];
        $this->writeTransportThatLogsInWith(4222, ['nkey_seed' => $user['seed'], 'nkey' => $user['public']]);
    }

    /**
     * Every connection after the restart has to sign the new server's nonce with the seed again.
     */
    #[Given('I have a messenger transport configured with an NKey seed and reconnect enabled')]
    public function iHaveAMessengerTransportConfiguredWithAnNkeySeedAndReconnectEnabled(): void
    {
        $this->writeTransportThatLogsInWith(
            4222,
            ['nkey_seed' => $this->credentials()['nkey_user']['seed'], 'reconnect' => 'true', 'max_reconnect_attempts' => '30']
        );
    }

    /**
     * Port 4223 is the TLS server, with the same NKey user as the plain one. The DSN has no user or password.
     */
    #[Given('I have a TLS messenger transport configured with an NKey seed')]
    public function iHaveATlsMessengerTransportConfiguredWithAnNkeySeed(): void
    {
        $this->writeTransportThatLogsInWith(
            4223,
            ['nkey_seed' => $this->credentials()['nkey_user']['seed']],
            sprintf('&tls_handshake_first=true&tls_ca_file=%s&tls_verify_peer=true&tls_peer_name=localhost', realpath(__DIR__ . '/../../../nats/certs/ca.pem')),
            'nats-jetstream+tls',
        );
    }

    /**
     * Port 4224 is the mTLS server, with the same NKey user as the plain one. The client certificate only opens the
     * connection there: the seed still logs the user in.
     */
    #[Given('I have an mTLS messenger transport configured with an NKey seed')]
    public function iHaveAnMtlsMessengerTransportConfiguredWithAnNkeySeed(): void
    {
        $certificates = __DIR__ . '/../../../nats/certs/';
        $this->writeTransportThatLogsInWith(
            4224,
            ['nkey_seed' => $this->credentials()['nkey_user']['seed']],
            sprintf(
                '&tls_handshake_first=true&tls_ca_file=%s&tls_cert_file=%s&tls_key_file=%s&tls_verify_peer=true&tls_peer_name=localhost',
                realpath($certificates . 'ca.pem'),
                realpath($certificates . 'client-cert.pem'),
                realpath($certificates . 'client-key.pem'),
            ),
            'nats-jetstream+tls',
        );
    }

    /**
     * The token server has no NKey users, so it sends no nonce to sign.
     */
    #[Given('I have a messenger transport on that server with an NKey seed')]
    public function iHaveAMessengerTransportOnThatServerWithAnNkeySeed(): void
    {
        $this->writeTransportThatLogsInWith(4230, ['nkey_seed' => $this->credentials()['nkey_user']['seed']]);
    }

    #[Given('I have a messenger transport configured with an empty NKey seed')]
    public function iHaveAMessengerTransportConfiguredWithAnEmptyNkeySeed(): void
    {
        $this->writeTransportThatLogsInWith(4222, ['nkey_seed' => '']);
    }

    #[Given('I have a messenger transport configured with a mistyped NKey seed')]
    public function iHaveAMessengerTransportConfiguredWithAMistypedNkeySeed(): void
    {
        $seed = $this->credentials()['nkey_user']['seed'];
        // Past the first 30 characters, which the check of the output looks for, and still caught by the client's checksum.
        $seed[40] = $seed[40] === 'B' ? 'C' : 'B';
        $this->writeTransportThatLogsInWith(4222, ['nkey_seed' => $seed]);
    }

    /**
     * A form the README's configuration shows: the seed read from a variable of the commands' environment, or from a file
     * that variable names, ending in a line end as a mounted secret may.
     */
    #[Given('I have a messenger transport configured with the NKey seed through :form')]
    public function iHaveAMessengerTransportConfiguredWithTheNkeySeedThrough(string $form): void
    {
        $seed = $this->credentials()['nkey_user']['seed'];
        $this->seedFile = (string) tempnam(sys_get_temp_dir(), 'nats-messenger-seed-');
        file_put_contents($this->seedFile, $seed . "\n");
        $this->setCommandEnvironment('NATS_NKEY_SEED', $seed);
        $this->setCommandEnvironment('NATS_NKEY_SEED_FILE', $this->seedFile);
        $this->writeTransportThatLogsInWith(4222, ['nkey_seed' => $form]);
    }

    /**
     * A query typed with a second ?, which leaves the seed in the value of the option before it: there, in the transport's
     * DSN, stream_max_age.
     */
    #[Given('I have a messenger transport configured with an NKey seed typed after a second question mark in the DSN')]
    public function iHaveAMessengerTransportConfiguredWithAnNkeySeedTypedAfterASecondQuestionMarkInTheDsn(): void
    {
        $this->writeTransportThatLogsInWith(4222, [], '?nkey_seed=' . $this->credentials()['nkey_user']['seed']);
    }

    #[Given('I have a messenger transport configured with the seed of an account as the NKey seed')]
    public function iHaveAMessengerTransportConfiguredWithTheSeedOfAnAccountAsTheNkeySeed(): void
    {
        $this->writeTransportThatLogsInWith(4222, ['nkey_seed' => $this->credentials()['account_key']['seed']]);
    }

    /**
     * A mix-up the two option names invite. The error must not print the value, as it would then show a seed.
     */
    #[Given('I have a messenger transport configured with a seed in the nkey option next to the NKey seed')]
    public function iHaveAMessengerTransportConfiguredWithASeedInTheNkeyOptionNextToTheNkeySeed(): void
    {
        $seed = $this->credentials()['nkey_user']['seed'];
        $this->writeTransportThatLogsInWith(4222, ['nkey_seed' => $seed, 'nkey' => $seed]);
    }

    #[Given('I have a messenger transport configured with another user\'s public key next to the NKey seed')]
    public function iHaveAMessengerTransportConfiguredWithAnotherUsersPublicKeyNextToTheNkeySeed(): void
    {
        $credentials = $this->credentials();
        $this->writeTransportThatLogsInWith(4222, ['nkey_seed' => $credentials['nkey_user']['seed'], 'nkey' => $credentials['unknown_user']['public']]);
    }

    /**
     * A second process that holds the seed of a user of the test credentials and signs the nonces it is sent
     * (examples/_signing-service.php). The commands of the scenario find it through NATS_TEST_SIGNING_SERVICE, and the
     * functional app's SigningServiceNonceSigner asks it, so that they never have the seed.
     */
    #[Given('a signing service holds the seed of :user')]
    public function aSigningServiceHoldsTheSeedOf(string $user): void
    {
        $process = new Process([PHP_BINARY, __DIR__ . '/../../../../examples/_signing-service.php']);
        $process->setInput($this->credentials()[$user]['seed']);
        $process->setTimeout(null);
        $process->start();

        $port = null;
        // The service writes "listening on <port>\n" with one output call per echo() argument, so the port can
        // arrive in a chunk of its own, or split across chunks: match the whole output gathered so far, not the
        // chunk alone, and require the line end so that a port split between two chunks is not matched short.
        $process->waitUntil(static function (string $type, string $output) use ($process, &$port): bool {
            if (preg_match('/^listening on (\d+)\n/m', $process->getOutput(), $match) === 1) {
                $port = $match[1];

                return true;
            }

            return false;
        });
        if ($port === null) {
            throw new \RuntimeException(sprintf(
                'The signing service did not start: exit code %s. Output: %s. Error: %s',
                $process->getExitCode() ?? 'null',
                $process->getOutput(),
                $process->getErrorOutput()
            ));
        }

        $this->signingService = $process;
        $this->setCommandEnvironment('NATS_TEST_SIGNING_SERVICE', 'tcp://127.0.0.1:' . $port);
    }

    /**
     * No seed anywhere in the configuration: nonce_signer names the functional app's signer, which asks the signing
     * service, and nkey names the user the server checks its signature against.
     */
    #[Given('I have a messenger transport configured with the signing service and the public key of :user')]
    public function iHaveAMessengerTransportConfiguredWithTheSigningServiceAndThePublicKeyOf(string $user): void
    {
        $this->writeTransportThatLogsInWith(4222, ['nonce_signer' => self::SIGNING_SERVICE_SIGNER, 'nkey' => $this->credentials()[$user]['public']]);
    }

    #[Given('I have a messenger transport configured with the signing service and no NKey or JWT')]
    public function iHaveAMessengerTransportConfiguredWithTheSigningServiceAndNoNkeyOrJwt(): void
    {
        $this->writeTransportThatLogsInWith(4222, ['nonce_signer' => self::SIGNING_SERVICE_SIGNER]);
    }

    #[Given('I have a messenger transport configured with the signing service next to a password')]
    public function iHaveAMessengerTransportConfiguredWithTheSigningServiceNextToAPassword(): void
    {
        $this->writeTransportThatLogsInWith(4222, [
            'nonce_signer' => self::SIGNING_SERVICE_SIGNER,
            'nkey' => $this->credentials()['nkey_user']['public'],
            'username' => 'admin',
            'password' => 'password',
        ]);
    }

    #[Given('I have a messenger transport configured with the signing service next to an NKey seed')]
    public function iHaveAMessengerTransportConfiguredWithTheSigningServiceNextToAnNkeySeed(): void
    {
        $user = $this->credentials()['nkey_user'];
        $this->writeTransportThatLogsInWith(4222, ['nonce_signer' => self::SIGNING_SERVICE_SIGNER, 'nkey' => $user['public'], 'nkey_seed' => $user['seed']]);
    }

    /**
     * Whatever the command printed, no seed of the test credentials may be in it. A mistyped seed shares its start with
     * the real one, and the console wraps a long line at any character, so this looks for that start without whitespace.
     */
    #[Then('the setup output should show no seed')]
    public function theSetupOutputShouldShowNoSeed(): void
    {
        if ($this->setupProcess === null) {
            throw new \RuntimeException('The command was not run');
        }

        $output = (string) preg_replace('/\s+/', '', $this->setupProcess->getOutput() . $this->setupProcess->getErrorOutput());
        foreach ($this->credentials() as $name => $key) {
            if (str_contains($output, substr($key['seed'], 0, 30))) {
                throw new \RuntimeException(sprintf('The output shows the seed of %s.', $name));
            }
        }
    }

    #[Then('the setup should fail saying :message')]
    public function theSetupShouldFailSaying(string $message): void
    {
        $this->assertCommandFailedSaying($this->setupProcess, $message);
    }

    #[Then('the messenger stats command should fail saying :message')]
    public function theMessengerStatsCommandShouldFailSaying(string $message): void
    {
        $process = new Process(['php', 'bin/console', 'messenger:stats', '--env=test'], __DIR__ . '/../..');
        $process->run();

        $this->assertCommandFailedSaying($process, $message);
    }

    #[Then('a messenger consumer should fail saying :message')]
    public function aMessengerConsumerShouldFailSaying(string $message): void
    {
        $process = new Process(
            ['php', 'bin/console', 'messenger:consume', 'test_transport', '--limit=1', '--time-limit=10', '--sleep=0.1', '--env=test'],
            __DIR__ . '/../..'
        );
        $process->setTimeout(30);
        $process->run();

        $this->assertCommandFailedSaying($process, $message);
    }

    #[Given('I have a messenger transport configured with batching of :batching')]
    public function iHaveAMessengerTransportConfiguredWithBatching(int $batching): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&batching=%d'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $batching
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    #[Given('I have a messenger transport configured with scheduled messages enabled')]
    public function iHaveAMessengerTransportConfiguredWithScheduledMessagesEnabled(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&scheduled_messages=true'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * scheduled_messages on a stream with interest retention. NATS stores nothing published to a subject no consumer
     * has interest in on such a stream, so the delayed messages the transport publishes to "{topic}.delayed.<uuid>"
     * were dropped at publish, though acknowledged, up to 5.9.0. setup() and a worker's first pull now refuse it, unless
     * a consumer has interest in the delayed subjects.
     */
    #[Given('I have a messenger transport configured with scheduled messages on a stream with interest retention')]
    public function iHaveAMessengerTransportConfiguredWithScheduledMessagesOnAStreamWithInterestRetention(): void
    {
        $this->writeTransportConfiguration('stream_max_age=900&scheduled_messages=true&stream_retention=interest');
    }

    /**
     * The remedy the refusal of scheduled_messages names first: the same interest stream, without scheduled_messages.
     */
    #[When('I have a messenger transport configured with a stream with interest retention and scheduled messages off')]
    public function iHaveAMessengerTransportConfiguredWithAStreamWithInterestRetentionAndScheduledMessagesOff(): void
    {
        $this->writeTransportConfiguration('stream_max_age=900&stream_retention=interest');
    }

    /**
     * Creates the interest stream as an operator would, with the transport's own consumer on the topic and nothing on
     * the delayed subjects, so that NATS stores none of the delayed messages.
     */
    #[Given('the stream already exists with interest retention and nothing on its delayed subjects')]
    public function theStreamAlreadyExistsWithInterestRetentionAndNothingOnItsDelayedSubjects(): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            $jetStream = $client->jetStream();
            $jetStream->addStream(StreamConfiguration::create($this->testStreamName)
                ->subjects($this->testSubject, $this->testSubject . '.delayed.>')
                ->retention(RetentionPolicy::Interest)
                ->set('allow_msg_schedules', true))->await();
            $jetStream->addConsumer($this->testStreamName, ConsumerConfiguration::create()
                ->durable('client')
                ->filterSubject($this->testSubject)
                ->ackPolicy(AckPolicy::Explicit))->await();
        } finally {
            $client->disconnect()->await();
        }
    }

    /**
     * Creates the interest stream as setup() would, and a durable consumer on its delayed subjects that nobody pulls
     * from, which gives them interest (NATS ADR-51 calls it a pinning consumer).
     */
    #[Given('the stream already has a consumer on the delayed subjects that nobody pulls from')]
    public function theStreamAlreadyHasAConsumerOnTheDelayedSubjectsThatNobodyPullsFrom(): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            $jetStream = $client->jetStream();
            $jetStream->addStream(StreamConfiguration::create($this->testStreamName)
                ->subjects($this->testSubject, $this->testSubject . '.delayed.>')
                ->retention(RetentionPolicy::Interest)
                ->set('allow_msg_schedules', true))->await();
            $jetStream->addConsumer($this->testStreamName, ConsumerConfiguration::create()
                ->durable('delayed_pin')
                ->filterSubject($this->testSubject . '.delayed.>')
                ->ackPolicy(AckPolicy::Explicit)
                ->deliverPolicy(DeliverPolicy::All))->await();
        } finally {
            $client->disconnect()->await();
        }
    }

    /** The test transport with the given DSN query string, on the main test server, and nothing else. */
    #[Given('I have a messenger transport configured with the DSN query :query')]
    public function iHaveAMessengerTransportConfiguredWithTheDsnQuery(string $query): void
    {
        $this->writeTransportConfiguration($query);
    }

    /**
     * The send of one message with a delay fails, and the error says $message: with scheduled_messages, a delay the
     * stream's max age would not keep the schedule for is refused before anything is published (#218).
     */
    #[Then('sending a message with a delay of :delay milliseconds should fail saying :message')]
    public function sendingAMessageWithADelayShouldFailSaying(int $delay, string $message): void
    {
        $process = new Process(['php', 'bin/console', 'app:send-test-messages', '1', '--delay=' . $delay, '--env=test'], __DIR__ . '/../..');
        $process->setTimeout(60);
        $process->run();

        $this->assertCommandFailedSaying($process, $message);
    }

    #[When('I send :count messages with :delay milliseconds delay to the transport')]
    public function iSendMessagesWithDelayToTheTransport(int $count, int $delay): void
    {
        $this->messagesSent += $count;

        $command = [
            'php',
            'bin/console',
            'app:send-test-messages',
            (string) $count,
            '--delay=' . $delay,
            '--env=test'
        ];

        $sendProcess = new Process($command, __DIR__ . '/../..');
        $sendProcess->setTimeout(60);
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to send delayed messages. Exit code: %d. Output: %s. Error: %s',
                    $sendProcess->getExitCode(),
                    $sendProcess->getOutput(),
                    $sendProcess->getErrorOutput()
                )
            );
        }
    }

    #[Given('I have a messenger transport configured with additional subjects :subjects')]
    public function iHaveAMessengerTransportConfiguredWithAdditionalSubjects(string $subjects): void
    {
        $this->writeTransportWithAdditionalSubjects($subjects, '');
    }

    #[Given('I have a messenger transport configured with scheduled messages and additional subjects :subjects')]
    public function iHaveAMessengerTransportConfiguredWithScheduledMessagesAndAdditionalSubjects(string $subjects): void
    {
        $this->writeTransportWithAdditionalSubjects($subjects, '&scheduled_messages=true');
    }

    /**
     * The failure-transport setup of {@see iHaveAMessengerTransportWithFailureTransportConfiguredUsingTheSerializer()},
     * with the subjects added to the main transport, so a retry of a stamped message can be followed.
     */
    #[Given('I have a messenger transport with failure transport configured and additional subjects :subjects')]
    public function iHaveAMessengerTransportWithFailureTransportConfiguredAndAdditionalSubjects(string $subjects): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        failure_transport: failed_transport\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&additional_subjects=%s'\n                serializer: 'messenger.transport.native_php_serializer'\n                retry_strategy:\n                    max_retries: 1\n                    delay: 100\n                    multiplier: 1\n            failed_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\FailingMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $subjects,
            $this->failedStreamName,
            $this->failedSubject,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    #[Given('I have a messenger transport configured with additional subjects :subjects and a second transport on stream :stream with topic :topic, the test message routed to both')]
    public function iHaveAMessengerTransportWithAdditionalSubjectsAndASecondTransportOnAStreamOfItsOwn(string $subjects, string $stream, string $topic): void
    {
        $this->secondStreamName = $stream;

        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&additional_subjects=%s'\n                serializer: 'messenger.transport.native_php_serializer'\n            test_transport_two:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': [test_transport, test_transport_two]\n",
            $this->testStreamName,
            $this->testSubject,
            $subjects,
            $stream,
            $topic,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    private function writeTransportWithAdditionalSubjects(string $subjects, string $extraQuery): void
    {
        // The wildcards go into the DSN as they are: parse_url() and parse_str() keep them, and a %3E would be
        // read as the start of a container parameter once a DSN holds two of them.
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&additional_subjects=%s%s'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $subjects,
            $extraQuery,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    #[When('I send :count messages to the subject :subject starting at message :firstId')]
    public function iSendMessagesToTheSubjectStartingAtMessage(int $count, string $subject, int $firstId): void
    {
        $this->messagesSent += $count;
        $this->runConsoleCommand(['app:send-test-messages', (string) $count, '--subject=' . $subject, '--first-id=' . $firstId], 'messages to a subject');
    }

    #[When('I send :count messages with :delay milliseconds delay to the subject :subject')]
    public function iSendMessagesWithDelayToTheSubject(int $count, int $delay, string $subject): void
    {
        $this->messagesSent += $count;
        $this->runConsoleCommand(['app:send-test-messages', (string) $count, '--delay=' . $delay, '--subject=' . $subject], 'delayed messages to a subject');
    }

    #[When('I send :count retryable failing message to the subject :subject')]
    public function iSendRetryableFailingMessageToTheSubject(int $count, string $subject): void
    {
        $this->messagesSent += $count;
        $this->runConsoleCommand(['app:send-failing-messages', (string) $count, '--retryable', '--subject=' . $subject], 'failing messages to a subject');
    }

    /**
     * @param list<string> $arguments
     */
    private function runConsoleCommand(array $arguments, string $what): void
    {
        $process = new Process(['php', 'bin/console', ...$arguments, '--env=test'], __DIR__ . '/../..');
        $process->setTimeout(60);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new \RuntimeException(sprintf(
                'Failed to send %s. Exit code: %d. Output: %s. Error: %s',
                $what,
                $process->getExitCode(),
                $process->getOutput(),
                $process->getErrorOutput(),
            ));
        }
    }

    #[Then('the durable consumer :consumerName should filter on :subjects')]
    public function theDurableConsumerShouldFilterOn(string $consumerName, string $subjects): void
    {
        $consumerInfo = $this->createNatsClient()->jetStream()->getConsumer($this->testStreamName, $consumerName)->await();
        $config = is_array($consumerInfo->raw['config'] ?? null) ? $consumerInfo->raw['config'] : [];
        $actual = [];
        if (is_array($config['filter_subjects'] ?? null) && $config['filter_subjects'] !== []) {
            $actual = array_map('strval', $config['filter_subjects']);
        } elseif (isset($config['filter_subject'])) {
            $actual = [(string) $config['filter_subject']];
        }
        $expected = array_map('trim', explode(',', $subjects));
        sort($actual, SORT_STRING);
        sort($expected, SORT_STRING);

        if ($actual !== $expected) {
            throw new \RuntimeException(sprintf(
                'Expected consumer "%s" to filter on [%s], but it filters on [%s]',
                $consumerName,
                implode(', ', $expected),
                implode(', ', $actual),
            ));
        }
    }

    /**
     * Counts the stored messages on one subject with one stream info request filtered to it: the reply's
     * `state.subjects` holds the count of each matching subject, and leaves out a subject with no messages. The
     * stream's default limits retention keeps acknowledged messages, so this sees every message published to the
     * subject. The client's stream info call takes no filter, so the request goes to the API subject directly.
     */
    #[Then('the NATS stream should hold :count messages on subject :subject')]
    public function theNatsStreamShouldHoldMessagesOnSubject(int $count, string $subject): void
    {
        $this->theNatsStreamNamedShouldHoldMessagesOnSubject($this->testStreamName, $count, $subject);
    }

    #[Then('the NATS stream :stream should hold :count messages on subject :subject')]
    public function theNatsStreamNamedShouldHoldMessagesOnSubject(string $stream, int $count, string $subject): void
    {
        $reply = $this->createNatsClient()->request(
            '$JS.API.STREAM.INFO.' . $stream,
            json_encode(['subjects_filter' => $subject], JSON_THROW_ON_ERROR),
        )->await();
        $info = json_decode($reply->payload, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($info) || isset($info['error'])) {
            throw new \RuntimeException(sprintf('Stream info for "%s" failed: %s', $stream, $reply->payload));
        }

        $subjects = is_array($info['state'] ?? null) ? ($info['state']['subjects'] ?? []) : [];
        $actual = is_array($subjects) ? (int) ($subjects[$subject] ?? 0) : 0;

        if ($actual !== $count) {
            throw new \RuntimeException(sprintf('Expected %d messages on subject "%s", but the stream "%s" holds %d', $count, $subject, $stream, $actual));
        }
    }

    #[When('I send :count messages of :sizeKb KB to the transport')]
    public function iSendMessagesOfKbToTheTransport(int $count, int $sizeKb): void
    {
        $this->messagesSent += $count;

        $command = [
            'php',
            'bin/console',
            'app:send-test-messages',
            (string) $count,
            '--size=' . $sizeKb,
            '--env=test'
        ];

        $sendProcess = new Process($command, __DIR__ . '/../..');
        $sendProcess->setTimeout(max(120, $count));
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to send large messages. Exit code: %d. Output: %s. Error: %s',
                    $sendProcess->getExitCode(),
                    $sendProcess->getOutput(),
                    $sendProcess->getErrorOutput()
                )
            );
        }
    }

    /**
     * Configures a transport whose consumer redelivers a message that is not acknowledged within the given
     * number of seconds, for a slow message that takes longer than that to handle.
     */
    #[Given('I have a messenger transport configured with an ack wait of :seconds seconds')]
    public function iHaveAMessengerTransportConfiguredWithAnAckWaitOfSeconds(int $seconds): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&ack_wait=%d'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\SlowMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $seconds
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    #[When('I send a slow message that takes :seconds seconds to handle')]
    public function iSendASlowMessageThatTakesSecondsToHandle(int $seconds): void
    {
        $this->messagesSent += 1;

        $command = [
            'php',
            'bin/console',
            'app:send-slow-message',
            (string) $seconds,
            '--env=test'
        ];

        $sendProcess = new Process($command, __DIR__ . '/../..');
        $sendProcess->setTimeout(60);
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to send the slow message. Exit code: %d. Output: %s. Error: %s',
                    $sendProcess->getExitCode(),
                    $sendProcess->getOutput(),
                    $sendProcess->getErrorOutput()
                )
            );
        }
    }

    /**
     * Starts `messenger:consume --keepalive`, which arms SIGALRM and, from the signal handler, has the
     * transport tell NATS that the message being handled is still in progress. It stops after one message.
     */
    #[When('I start a messenger consumer with a keepalive every :seconds second')]
    #[When('I start a messenger consumer with a keepalive every :seconds seconds')]
    public function iStartAMessengerConsumerWithAKeepaliveEverySeconds(int $seconds): void
    {
        $command = [
            'php',
            'bin/console',
            'messenger:consume',
            'test_transport',
            '--keepalive=' . $seconds,
            '--limit=1',
            '--time-limit=60',
            '--env=test',
            '-vv'
        ];

        $process = new Process($command, __DIR__ . '/../..');
        $process->setTimeout(120);
        $process->start();

        $this->consumerProcesses[] = $process;
    }

    /**
     * Waits until a consumer has started handling the slow message, so that a consumer started next cannot
     * be the one that receives it first.
     */
    #[When('I wait until the slow message is being handled')]
    public function iWaitUntilTheSlowMessageIsBeingHandled(): void
    {
        $attemptFile = $this->retryStateDir . '/slow_message_1.attempt';
        $deadline = microtime(true) + 30;

        while (!file_exists($attemptFile)) {
            foreach ($this->consumerProcesses as $index => $process) {
                if (!$process->isRunning()) {
                    throw new \RuntimeException(
                        sprintf(
                            'Consumer process %d exited before handling the slow message. Exit code: %d. Output: %s. Error: %s',
                            $index + 1,
                            $process->getExitCode(),
                            $process->getOutput(),
                            $process->getErrorOutput()
                        )
                    );
                }
            }

            if (microtime(true) > $deadline) {
                throw new \RuntimeException('No consumer started handling the slow message within 30 seconds.');
            }

            usleep(100000);
        }
    }

    /**
     * Starts another consumer of the same transport for a fixed time. It receives the slow message only if
     * NATS redelivers it, which it does when the consumer handling it does not acknowledge it, or report it
     * in progress, within the ack wait.
     */
    #[When('I start another messenger consumer for :seconds seconds')]
    public function iStartAnotherMessengerConsumerForSeconds(int $seconds): void
    {
        $command = [
            'php',
            'bin/console',
            'messenger:consume',
            'test_transport',
            '--time-limit=' . $seconds,
            '--env=test',
            '-vv'
        ];

        $process = new Process($command, __DIR__ . '/../..');
        $process->setTimeout($seconds + 60);
        $process->start();

        $this->consumerProcesses[] = $process;
    }

    /**
     * Verifies how many times the slow message was delivered to a handler, and that a handler finished it.
     */
    #[Then('the slow message should have been handled :times time')]
    #[Then('the slow message should have been handled :times times')]
    public function theSlowMessageShouldHaveBeenHandledTimes(int $times): void
    {
        $attemptFile = $this->retryStateDir . '/slow_message_1.attempt';
        $attempts = file_exists($attemptFile) ? (int) file_get_contents($attemptFile) : 0;

        $consumerOutput = '';
        foreach ($this->consumerProcesses as $index => $process) {
            $consumerOutput .= sprintf(
                "Consumer %d output:\n%s\nConsumer %d error output:\n%s\n",
                $index + 1,
                $process->getOutput(),
                $index + 1,
                $process->getErrorOutput()
            );
        }

        if ($attempts !== $times) {
            throw new \RuntimeException(
                sprintf("Expected the slow message to be handled exactly %d time(s), but it was handled %d time(s).\n%s", $times, $attempts, $consumerOutput)
            );
        }

        if (!file_exists($this->testFilesDir . '/slow_message_1.txt')) {
            throw new \RuntimeException(sprintf("No handler finished the slow message.\n%s", $consumerOutput));
        }
    }

    /**
     * Configures a transport for the messages of the batch handler, whose consumer redelivers a message that is
     * not acknowledged within the ack wait, and whose pull that finds no message stays open for the whole max
     * batch timeout.
     */
    #[Given('I have a messenger transport for batched messages with an ack wait of :seconds seconds and a max batch timeout of :timeout seconds')]
    public function iHaveAMessengerTransportForBatchedMessages(int $seconds, int $timeout): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&ack_wait=%d&max_batch_timeout=%d'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\BatchedMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $seconds,
            $timeout
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    #[When('I send :count messages to the batch handler')]
    public function iSendMessagesToTheBatchHandler(int $count): void
    {
        $this->messagesSent += $count;

        $sendProcess = new Process(['php', 'bin/console', 'app:send-batched-messages', (string) $count, '--env=test'], __DIR__ . '/../..');
        $sendProcess->setTimeout(60);
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to send the batched messages. Exit code: %d. Output: %s. Error: %s',
                    $sendProcess->getExitCode(),
                    $sendProcess->getOutput(),
                    $sendProcess->getErrorOutput()
                )
            );
        }
    }

    /**
     * Starts `messenger:consume --keepalive` for a fixed time, however many messages it receives: a batch
     * handler's messages are not handled until its batch is processed, so a message limit says nothing here.
     */
    #[When('I start a messenger consumer with a keepalive every :seconds second that runs for :limit seconds')]
    public function iStartAMessengerConsumerWithAKeepaliveThatRunsForSeconds(int $seconds, int $limit): void
    {
        $command = [
            'php',
            'bin/console',
            'messenger:consume',
            'test_transport',
            '--keepalive=' . $seconds,
            '--time-limit=' . $limit,
            '--env=test',
            '-vv'
        ];

        $process = new Process($command, __DIR__ . '/../..');
        $process->setTimeout($limit + 60);
        $process->start();

        $this->consumerProcesses[] = $process;
    }

    /**
     * Verifies, from the line the batch handler writes for each batch it processes, that there was one batch and
     * that it held every message once: a redelivery adds an id to a batch, or starts another one.
     */
    #[Then('the batch handler should have processed one batch with each of the :count messages once')]
    public function theBatchHandlerShouldHaveProcessedOneBatchWithEachMessageOnce(int $count): void
    {
        $batchesFile = $this->testFilesDir . '/batches.txt';
        $batches = file_exists($batchesFile) ? file($batchesFile, FILE_IGNORE_NEW_LINES) : [];

        if ($batches !== [implode(' ', range(1, $count))]) {
            $consumerOutput = '';
            foreach ($this->consumerProcesses as $process) {
                $consumerOutput .= $process->getOutput() . $process->getErrorOutput();
            }

            throw new \RuntimeException(
                sprintf("Expected one batch with each of the %d messages once, got %s.\n%s", $count, json_encode($batches), $consumerOutput)
            );
        }
    }

    /**
     * Configures a transport whose every message gets an id JetStream deduplicates it by.
     */
    #[Given('I have a messenger transport configured with deduplication')]
    public function iHaveAMessengerTransportConfiguredWithDeduplication(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&deduplicate=true'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    /**
     * Sends messages 1 to :count, each with a deduplication id of its own, then message 1 again, as a new
     * envelope, with the same id.
     */
    #[When('I send :count messages with deduplication ids, and then the first one again')]
    public function iSendMessagesWithDeduplicationIdsAndThenTheFirstOneAgain(int $count): void
    {
        $this->messagesSent += $count;

        $command = [
            'php',
            'bin/console',
            'app:send-deduplicated-messages',
            (string) $count,
            '--env=test'
        ];

        $sendProcess = new Process($command, __DIR__ . '/../..');
        $sendProcess->setTimeout(60);
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to send the deduplicated messages. Exit code: %d. Output: %s. Error: %s',
                    $sendProcess->getExitCode(),
                    $sendProcess->getOutput(),
                    $sendProcess->getErrorOutput()
                )
            );
        }
    }

    /**
     * The test server that drops a client that stops answering its pings within about three seconds
     * (tests/nats/nats-stale.conf), on port 4225.
     */
    #[Given('the NATS server that drops idle clients is running')]
    public function theNatsServerThatDropsIdleClientsIsRunning(): void
    {
        $this->shouldNatsBeRunning = true;
        $this->useStaleServer = true;

        $this->startNatsServer();
        $this->waitForTestServer('nats-stale', 4225, $this->createNatsStaleClient(...));
    }

    /**
     * The test server in operator mode (tests/nats/nats-jwt.conf), on port 4229. It has no list of users: a user
     * logs in with a JWT its account signed and a signature made with the user's seed.
     */
    #[Given('the NATS server in operator mode is running')]
    public function theNatsServerInOperatorModeIsRunning(): void
    {
        $this->shouldNatsBeRunning = true;
        $this->useJwtServer = true;

        $this->startNatsServer();
        // Without the credentials the wait below would only retry for a minute before it says so.
        $this->credentials();
        $this->waitForTestServer('nats-jwt', 4229, $this->createNatsJwtClient(...));
    }

    #[Given('I have a messenger transport on that server with the user\'s JWT and seed')]
    public function iHaveAMessengerTransportOnThatServerWithTheUsersJwtAndSeed(): void
    {
        $user = $this->credentials()['jwt_user'];
        $this->writeTransportThatLogsInWith(4229, ['jwt' => $user['jwt'], 'nkey_seed' => $user['seed']]);
    }

    /**
     * The JWT and a signer, with no seed and no nkey: the signing service signs the nonce with the JWT's user's seed.
     */
    #[Given('I have a messenger transport on that server with the user\'s JWT and the signing service')]
    public function iHaveAMessengerTransportOnThatServerWithTheUsersJwtAndTheSigningService(): void
    {
        $this->writeTransportThatLogsInWith(4229, ['jwt' => $this->credentials()['jwt_user']['jwt'], 'nonce_signer' => self::SIGNING_SERVICE_SIGNER]);
    }

    /**
     * The form the README's configuration shows.
     */
    #[Given('I have a messenger transport on that server with the user\'s JWT and seed read from the environment')]
    public function iHaveAMessengerTransportOnThatServerWithTheUsersJwtAndSeedReadFromTheEnvironment(): void
    {
        $user = $this->credentials()['jwt_user'];
        $this->setCommandEnvironment('NATS_USER_JWT', $user['jwt']);
        $this->setCommandEnvironment('NATS_NKEY_SEED', $user['seed']);
        $this->writeTransportThatLogsInWith(4229, ['jwt' => '%env(NATS_USER_JWT)%', 'nkey_seed' => '%env(NATS_NKEY_SEED)%']);
    }

    /**
     * The other seed is a valid one, of a user no server lists, so the only thing wrong with this login is that the JWT
     * is not that user's.
     */
    #[Given('I have a messenger transport on that server with the user\'s JWT and another user\'s seed')]
    public function iHaveAMessengerTransportOnThatServerWithTheUsersJwtAndAnotherUsersSeed(): void
    {
        $this->writeTransportThatLogsInWith(4229, ['jwt' => $this->credentials()['jwt_user']['jwt'], 'nkey_seed' => $this->credentials()['unknown_user']['seed']]);
    }

    /**
     * The server does not check the signature of a bearer JWT, but the client asks for a signer all the same.
     */
    #[Given('I have a messenger transport on that server with a bearer JWT and its seed')]
    public function iHaveAMessengerTransportOnThatServerWithABearerJwtAndItsSeed(): void
    {
        $user = $this->credentials()['bearer_user'];
        $this->writeTransportThatLogsInWith(4229, ['jwt' => $user['jwt'], 'nkey_seed' => $user['seed']]);
    }

    /**
     * Every connection after the restart has to sign the new server's nonce with the seed again.
     */
    #[Given('I have a messenger transport on that server with the user\'s JWT and seed and reconnect enabled')]
    public function iHaveAMessengerTransportOnThatServerWithTheUsersJwtAndSeedAndReconnectEnabled(): void
    {
        $user = $this->credentials()['jwt_user'];
        $this->writeTransportThatLogsInWith(
            4229,
            ['jwt' => $user['jwt'], 'nkey_seed' => $user['seed'], 'reconnect' => 'true', 'max_reconnect_attempts' => '30']
        );
    }

    /**
     * A .creds file holds both values, which makes these two mistakes easy.
     */
    #[Given('I have a messenger transport on that server with the seed in the jwt option')]
    public function iHaveAMessengerTransportOnThatServerWithTheSeedInTheJwtOption(): void
    {
        $seed = $this->credentials()['jwt_user']['seed'];
        $this->writeTransportThatLogsInWith(4229, ['jwt' => $seed, 'nkey_seed' => $seed]);
    }

    #[Given('I have a messenger transport on that server with the text of a .creds file in the jwt option')]
    public function iHaveAMessengerTransportOnThatServerWithTheTextOfACredsFileInTheJwtOption(): void
    {
        $user = $this->credentials()['jwt_user'];
        $this->writeTransportThatLogsInWith(4229, [
            'jwt' => sprintf('-----BEGIN NATS USER JWT----- %s ------END NATS USER JWT------ -----BEGIN USER NKEY SEED----- %s ------END USER NKEY SEED------', $user['jwt'], $user['seed']),
            'nkey_seed' => $user['seed'],
        ]);
    }

    #[Given('I have a messenger transport on that server with the user\'s seed and no JWT')]
    public function iHaveAMessengerTransportOnThatServerWithTheUsersSeedAndNoJwt(): void
    {
        $this->writeTransportThatLogsInWith(4229, ['nkey_seed' => $this->credentials()['jwt_user']['seed']]);
    }

    #[Given('I have a messenger transport on that server with an expired JWT and its seed')]
    public function iHaveAMessengerTransportOnThatServerWithAnExpiredJwtAndItsSeed(): void
    {
        $user = $this->credentials()['expired_user'];
        $this->writeTransportThatLogsInWith(4229, ['jwt' => $user['jwt'], 'nkey_seed' => $user['seed']]);
    }

    #[Given('I have a messenger transport on that server with the JWT and seed of an account without JetStream')]
    public function iHaveAMessengerTransportOnThatServerWithTheJwtAndSeedOfAnAccountWithoutJetStream(): void
    {
        $user = $this->credentials()['no_jetstream_user'];
        $this->writeTransportThatLogsInWith(4229, ['jwt' => $user['jwt'], 'nkey_seed' => $user['seed']]);
    }

    /**
     * The README's creds_file form, with a copy of the user's file that generate.sh wrote (nsc's own output), which the
     * scenario may replace as a rotation does.
     */
    #[Given('I have a messenger transport on that server with the user\'s .creds file')]
    public function iHaveAMessengerTransportOnThatServerWithTheUsersCredsFile(): void
    {
        $this->writeTransportThatLogsInWith(4229, ['creds_file' => $this->credsFileOf('test-user')]);
    }

    #[Given('I have a messenger transport on that server with the user\'s .creds file and reconnect enabled')]
    public function iHaveAMessengerTransportOnThatServerWithTheUsersCredsFileAndReconnectEnabled(): void
    {
        $this->writeTransportThatLogsInWith(
            4229,
            ['creds_file' => $this->credsFileOf('test-user'), 'reconnect' => 'true', 'max_reconnect_attempts' => '30']
        );
    }

    /**
     * The file holds the whole login, so a jwt next to it is refused when the transport is built.
     */
    #[Given('I have a messenger transport on that server with the user\'s .creds file and its JWT in the jwt option')]
    public function iHaveAMessengerTransportOnThatServerWithTheUsersCredsFileAndItsJwtInTheJwtOption(): void
    {
        $this->writeTransportThatLogsInWith(4229, ['creds_file' => $this->credsFileOf('test-user'), 'jwt' => $this->credentials()['jwt_user']['jwt']]);
    }

    #[Given('I have a messenger transport on that server with a .creds file that does not exist')]
    public function iHaveAMessengerTransportOnThatServerWithACredsFileThatDoesNotExist(): void
    {
        $this->credsFile = sys_get_temp_dir() . '/nats-messenger-missing-' . bin2hex(random_bytes(4)) . '.creds';
        $this->writeTransportThatLogsInWith(4229, ['creds_file' => $this->credsFile]);
    }

    /**
     * Stops the server in operator mode, replaces the transport's .creds file while the server is down, as a rotation
     * would, and starts the server again. A worker that runs through this keeps one process across two connections, so
     * its second login shows that the transport reads the file on every connect and not once when it was built.
     */
    #[When('I restart the NATS server, replacing the .creds file with the bearer user\'s while it is down')]
    public function iRestartTheNatsServerReplacingTheCredsFileWithTheBearerUsersWhileItIsDown(): void
    {
        $this->restartTheServerInOperatorModeReplacingTheCredsFileWith('bearer-user');
    }

    #[When('I restart the NATS server, replacing the .creds file with the expired user\'s while it is down')]
    public function iRestartTheNatsServerReplacingTheCredsFileWithTheExpiredUsersWhileItIsDown(): void
    {
        $this->restartTheServerInOperatorModeReplacingTheCredsFileWith('expired-user');
    }

    private function restartTheServerInOperatorModeReplacingTheCredsFileWith(string $user): void
    {
        if ($this->credsFile === null) {
            throw new \RuntimeException('The transport has no .creds file');
        }

        $this->runDocker(['docker', 'stop', 'nats_test_jwt']);
        $next = $this->credsFile . '.next';
        if (!copy($this->generatedCredsFile($user), $next) || !rename($next, $this->credsFile)) {
            throw new \RuntimeException('Cannot replace ' . $this->credsFile);
        }
        $this->runDocker(['docker', 'start', 'nats_test_jwt']);

        $this->waitUntilTheNatsServerAnswersAgain();
    }

    /**
     * The worker started earlier stops on its own, and says what the server refused: the file it read for its new
     * connection holds a JWT that has expired.
     */
    #[Then('the consumer should stop with the server\'s authorization error')]
    public function theConsumerShouldStopWithTheServersAuthorizationError(): void
    {
        if (!$this->consumerProcess) {
            throw new \RuntimeException('Consumer process not started');
        }

        $deadline = microtime(true) + 90;
        while ($this->consumerProcess->isRunning()) {
            if (microtime(true) > $deadline) {
                $this->consumerProcess->stop(5);
                throw new \RuntimeException("The consumer did not stop.\nError output: " . $this->consumerProcess->getErrorOutput());
            }
            usleep(200000);
        }

        $this->assertCommandFailedSaying($this->consumerProcess, 'Authorization Violation');
    }

    /** A copy of the .creds file of $user that generate.sh wrote, for this scenario's transport to read. */
    private function credsFileOf(string $user): string
    {
        $this->credsFile = (string) tempnam(sys_get_temp_dir(), 'nats-messenger-creds-');
        if (!copy($this->generatedCredsFile($user), $this->credsFile)) {
            throw new \RuntimeException('Cannot copy the .creds file of ' . $user);
        }

        return $this->credsFile;
    }

    private function generatedCredsFile(string $user): string
    {
        $file = __DIR__ . '/../../../nats/auth/' . $user . '.creds';
        if (!is_file($file)) {
            throw new \RuntimeException('No .creds file of ' . $user . ': run composer nats:start, which generates it (tests/nats/auth/README.md)');
        }

        return $file;
    }

    /** @param list<string> $command */
    private function runDocker(array $command): void
    {
        $process = new Process($command);
        $process->setTimeout(90);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException(sprintf('%s failed: %s', implode(' ', $command), $process->getErrorOutput()));
        }
    }

    /**
     * The test server whose clients log in with a token (tests/nats/nats-token.conf), on port 4230.
     */
    #[Given('the NATS server that logs clients in with a token is running')]
    public function theNatsServerThatLogsClientsInWithATokenIsRunning(): void
    {
        $this->shouldNatsBeRunning = true;
        $this->useTokenServer = true;

        $this->startNatsServer();
        $this->waitForTestServer('nats-token', 4230, $this->createNatsTokenClient(...));
    }

    #[Given('I have a messenger transport on that server with its token')]
    public function iHaveAMessengerTransportOnThatServerWithItsToken(): void
    {
        $this->writeTransportThatLogsInWith(4230, ['token' => self::TEST_TOKEN]);
    }

    #[Given('I have a messenger transport on that server with a wrong token')]
    public function iHaveAMessengerTransportOnThatServerWithAWrongToken(): void
    {
        $this->writeTransportThatLogsInWith(4230, ['token' => 'not-the-token']);
    }

    /**
     * Only a message the server itself sends says this, so a transport that failed before it reached the server, or
     * for another reason, does not pass.
     */
    #[Then('the setup should fail with the server\'s authorization error')]
    public function theSetupShouldFailWithTheServersAuthorizationError(): void
    {
        $this->assertCommandFailedSaying($this->setupProcess, 'Authorization Violation');
    }

    /**
     * The hub whose JetStream runs under the domain "hub" (tests/nats/nats-hub.conf, port 4232) and its leaf node
     * without JetStream (tests/nats/nats-leaf.conf, port 4231). An open port of the leaf node is not enough: it listens
     * before its link to the hub is up, so this waits until a client on the leaf node reaches the hub's JetStream.
     */
    #[Given('the NATS hub with a JetStream domain and its leaf node are running')]
    public function theNatsHubWithAJetStreamDomainAndItsLeafNodeAreRunning(): void
    {
        $this->shouldNatsBeRunning = true;
        $this->useLeafNode = true;

        $this->startNatsServer();
        $this->waitForTestServer('nats-hub', 4232, $this->createNatsHubClient(...));
        $this->waitForTestServer('nats-leaf', 4231, $this->createNatsLeafClient(...), 'hub');
    }

    #[Given('I have a messenger transport on the leaf node with the hub\'s JetStream domain')]
    public function iHaveAMessengerTransportOnTheLeafNodeWithTheHubsJetStreamDomain(): void
    {
        $this->writeTransportThatLogsInWith(4231, ['jetstream_domain' => 'hub']);
    }

    #[Given('I have a messenger transport on the leaf node without a JetStream domain')]
    public function iHaveAMessengerTransportOnTheLeafNodeWithoutAJetStreamDomain(): void
    {
        $this->writeTransportThatLogsInWith(4231, []);
    }

    /**
     * The second leaf node of the hub, on a release older than message schedules (tests/nats/docker-compose.yaml,
     * nats-leaf-old, port 4233), once a client on it reaches the hub's JetStream. Its release is checked, so that the
     * scenario cannot pass on a leaf node that has message schedules itself.
     */
    #[Given('the leaf node older than message schedules is running')]
    public function theLeafNodeOlderThanMessageSchedulesIsRunning(): void
    {
        $this->waitForTestServer('nats-leaf-old', 4233, $this->createNatsOldLeafClient(...), 'hub');

        $client = $this->createNatsOldLeafClient();
        try {
            $version = (string) $client->serverInfo()?->version;
        } finally {
            $client->disconnect()->await();
        }

        if (!version_compare($version, '2.12.0', '<')) {
            throw new \RuntimeException(sprintf('The leaf node on port 4233 should run a release before 2.12, it reports %s', $version));
        }
    }

    #[Given('I have a messenger transport with scheduled messages on the older leaf node with the hub\'s JetStream domain')]
    public function iHaveAMessengerTransportWithScheduledMessagesOnTheOlderLeafNodeWithTheHubsJetStreamDomain(): void
    {
        $this->writeTransportThatLogsInWith(4233, ['jetstream_domain' => 'hub', 'scheduled_messages' => 'true']);
    }

    #[Then('the stream on the hub should allow message schedules')]
    public function theStreamOnTheHubShouldAllowMessageSchedules(): void
    {
        $client = $this->createNatsHubClient();
        try {
            $config = $client->jetStream()->getStream($this->testStreamName)->await()->raw['config'] ?? [];
        } finally {
            $client->disconnect()->await();
        }

        if (!is_array($config) || ($config['allow_msg_schedules'] ?? false) !== true) {
            throw new \RuntimeException(sprintf('The stream on the hub does not allow message schedules: %s', json_encode($config)));
        }
    }

    #[Given('I have a messenger transport on that server with ping_after_idle of :seconds second')]
    #[Given('I have a messenger transport on that server with ping_after_idle of :seconds seconds')]
    public function iHaveAMessengerTransportOnThatServerWithPingAfterIdleOfSeconds(int $seconds): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4225/%s/%s?stream_max_age=900&ping_after_idle=%d'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $seconds
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    /**
     * Sends a message, idles, and sends another, all in one process and so on one connection, which a server
     * that drops idle clients closes meanwhile.
     */
    #[When('I send a message, idle for :seconds seconds, and send another from the same process')]
    public function iSendAMessageIdleAndSendAnotherFromTheSameProcess(int $seconds): void
    {
        $this->idleSendProcess = new Process(
            ['php', 'bin/console', 'app:send-after-idle', '--idle=' . $seconds, '--env=test'],
            __DIR__ . '/../..'
        );
        $this->idleSendProcess->setTimeout($seconds + 60);
        $this->idleSendProcess->run();
    }

    #[Then('the message sent after the quiet period should have gone out')]
    public function theMessageSentAfterTheQuietPeriodShouldHaveGoneOut(): void
    {
        $process = $this->idleSendProcess ?? throw new \RuntimeException('Nothing was sent after a quiet period');
        if (!$process->isSuccessful()) {
            throw new \RuntimeException(sprintf("The send after the quiet period failed.\nOutput: %s\nError: %s", $process->getOutput(), $process->getErrorOutput()));
        }
    }

    #[Then('the message sent after the quiet period should have failed')]
    public function theMessageSentAfterTheQuietPeriodShouldHaveFailed(): void
    {
        $process = $this->idleSendProcess ?? throw new \RuntimeException('Nothing was sent after a quiet period');
        if ($process->isSuccessful() || !str_contains($process->getOutput(), 'The send after the quiet period failed')) {
            throw new \RuntimeException(sprintf("Expected the send after the quiet period to fail, since the server dropped the connection.\nOutput: %s", $process->getOutput()));
        }
    }

    /**
     * Configures a transport with reconnect on: the NATS client recovers a lost connection on its own and the
     * transport leaves it to that (#81). The attempt budget is generous, so a server restart of a few seconds is
     * well within one recovery cycle.
     */
    #[Given('I have a messenger transport configured with reconnect enabled')]
    public function iHaveAMessengerTransportConfiguredWithReconnectEnabled(): void
    {
        $this->writeTransportConfiguration('stream_max_age=900&reconnect=1&max_reconnect_attempts=30');
    }

    /**
     * As above, with request_timeout at the given number of seconds. The lame duck scenario sets it below the 10 s for
     * which the main test server keeps its connections in lame duck mode (lame_duck_grace_period in nats.conf): a
     * question about a pull's 503 that the transport waited out would then end before the server closes the connection,
     * and the worker with it, so the scenario fails on a transport that does not know lame duck mode (#106). Only a
     * server released before nats-server 2.14.10 and 2.15.3 gives that 503: those two keep JetStream running in lame
     * duck mode until they close the connections.
     */
    #[Given('I have a messenger transport configured with reconnect enabled and a request timeout of :seconds seconds')]
    public function iHaveAMessengerTransportConfiguredWithReconnectEnabledAndARequestTimeout(int $seconds): void
    {
        $this->writeTransportConfiguration('stream_max_age=900&reconnect=1&max_reconnect_attempts=30&request_timeout=' . $seconds);
    }

    /**
     * As above, with auto_setup and a memory stream, which a server restart loses: the fixture for provisioning
     * verified again after the client's own reconnect. ping_after_idle is 2 s, so the send after the quiet period
     * checks the connection first: a PHP process runs the event loop only inside a transport call, so the client
     * notices the lost connection during that check, recovers, and the send goes out on the recovered connection.
     * Without the check the send would write into the dead socket and time out after request_timeout, and only the
     * next one would go out.
     */
    #[Given('I have a messenger transport configured with reconnect enabled, auto_setup and memory storage')]
    public function iHaveAMessengerTransportConfiguredWithReconnectEnabledAutoSetupAndMemoryStorage(): void
    {
        $this->writeTransportConfiguration('stream_max_age=900&reconnect=1&max_reconnect_attempts=30&auto_setup=1&stream_storage=memory&ping_after_idle=2');
    }

    /** Writes the test transport's configuration with the given DSN query string, on the main test server. */
    private function writeTransportConfiguration(string $query): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?%s'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $query
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * Starts a consumer that stops after the given number of messages, before any of them is sent, and returns once it
     * holds a connection. The scenarios that use this restart the server next. A worker whose first connection came after
     * the restart would have nothing to recover, and those scenarios would pass with recovery broken: on a slow machine
     * the console command takes longer to boot than the restart takes to begin, which is what CI's logs showed.
     *
     * It no longer pauses after the connection (#106). With the one consumer these scenarios have, a graceful stop of
     * NATS 2.15 before 2.15.3 leaves about 10 ms, some 50 ms after the signal, in which the server has stopped the
     * consumer and the connection is still open, and a pull written then gets 503. A worker whose pull ended less than
     * --sleep before the signal waits out the rest and can pull right then, which CI's docker is fast enough for. That
     * 503 used to read as a missing consumer and end the worker, and a pause of 300 ms kept these scenarios out of it;
     * the transport now asks for the consumer after a 503 and reads the pull as empty when the server going away leaves
     * the question unanswered, so the scenarios run into it as a worker would. nats-server 2.14.10 and 2.15.3 close the
     * client connections before they stop JetStream and leave no such moment.
     */
    #[When('I start a messenger consumer expecting :count messages')]
    public function iStartAMessengerConsumerExpectingMessages(int $count): void
    {
        $this->messagesSent = $count;
        $this->iStartAMessengerConsumer();

        $deadline = microtime(true) + 30;
        while (!str_contains($this->consumerProcess->getErrorOutput(), 'NATS connection Connected')) {
            if (!$this->consumerProcess->isRunning() || microtime(true) > $deadline) {
                throw new \RuntimeException("The consumer did not connect.\nOutput: " . $this->consumerProcess->getOutput() . "\nError: " . $this->consumerProcess->getErrorOutput());
            }
            usleep(100000);
        }
    }

    /**
     * The client logs this once it has a new connection. With a seed that takes a new signature, as the new server sends
     * a nonce of its own.
     */
    #[Then('the consumer should have reconnected')]
    public function theConsumerShouldHaveReconnected(): void
    {
        if (!$this->consumerProcess) {
            throw new \RuntimeException('Consumer process not started');
        }

        $this->consumerProcess->wait();
        if (!str_contains($this->consumerProcess->getErrorOutput(), 'NATS connection Reconnected')) {
            throw new \RuntimeException("The consumer did not reconnect.\nError output: " . $this->consumerProcess->getErrorOutput());
        }
    }

    /**
     * Restarts the main test server with docker. A graceful stop ends every pull in flight with "409 Server
     * Shutdown" and closes every connection; a memory stream does not survive it. Returns once the server answers
     * JetStream requests again.
     */
    #[When('I restart the NATS server')]
    public function iRestartTheNatsServer(): void
    {
        $container = $this->useJwtServer ? 'nats_test_jwt' : 'nats_test';
        $restart = new Process(['docker', 'restart', $container]);
        $restart->setTimeout(90);
        $restart->run();
        if (!$restart->isSuccessful()) {
            throw new \RuntimeException(sprintf('docker restart %s failed: %s', $container, $restart->getErrorOutput()));
        }

        $this->waitUntilTheNatsServerAnswersAgain();
    }

    /**
     * Puts the main test server into lame duck mode (SIGUSR2) and returns once it is back. In lame duck mode nats-server
     * keeps the client connections for its grace period (10 s in nats.conf), closes them over the rest of its
     * lame_duck_duration (30 s, the least it accepts) and exits; docker starts it again (restart: always), which raises
     * the container's restart count. A server released before 2.14.10 and 2.15.3 stops JetStream at once, so a pull
     * written meanwhile gets 503 on a connection that stays open (#106); 2.14.10 and 2.15.3 keep JetStream running
     * until they close the connections. The signal goes to the server from inside the container: `docker kill`,
     * whatever the signal, marks the container as stopped by hand, and docker then leaves it stopped once it exits.
     */
    #[When('the NATS server leaves in lame duck mode and starts again')]
    public function theNatsServerLeavesInLameDuckModeAndStartsAgain(): void
    {
        $container = 'nats_test';
        $restarts = $this->restartCountOf($container);
        $signal = new Process(['docker', 'exec', $container, 'kill', '-USR2', '1']);
        $signal->setTimeout(30);
        $signal->run();
        if (!$signal->isSuccessful()) {
            throw new \RuntimeException(sprintf('Sending SIGUSR2 to the server in %s failed: %s', $container, $signal->getErrorOutput()));
        }

        $deadline = microtime(true) + 120;
        while ($this->restartCountOf($container) === $restarts) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException('The NATS server did not leave lame duck mode and start again within 120 s.');
            }
            usleep(250000);
        }

        $this->waitUntilTheNatsServerAnswersAgain();
    }

    /** How many times docker has started the container again under its restart policy. */
    private function restartCountOf(string $container): int
    {
        $inspect = new Process(['docker', 'inspect', '--format', '{{.RestartCount}}', $container]);
        $inspect->setTimeout(30);
        $inspect->run();
        if (!$inspect->isSuccessful()) {
            throw new \RuntimeException(sprintf('docker inspect %s failed: %s', $container, $inspect->getErrorOutput()));
        }

        return (int) trim($inspect->getOutput());
    }

    /** Returns once the server answers JetStream requests again, after a restart. */
    private function waitUntilTheNatsServerAnswersAgain(): void
    {
        $deadline = microtime(true) + 60;
        while (true) {
            try {
                $this->createAppropriateNatsClient()->jetStream()->accountInfo()->await();

                return;
            } catch (\Throwable $e) {
                if (microtime(true) > $deadline) {
                    throw new \RuntimeException('The NATS server did not answer again after the restart: ' . $e->getMessage());
                }
                usleep(250000);
            }
        }
    }

    /**
     * The send-after-idle command with the server restarted during its quiet period: the second send runs on the
     * connection the client lost and, with reconnect on, recovers.
     */
    #[When('I send a message, restart the NATS server during a quiet period of :seconds seconds, and send another from the same process')]
    public function iSendAMessageRestartTheServerDuringAQuietPeriodAndSendAnother(int $seconds): void
    {
        $this->idleSendProcess = new Process(
            ['php', 'bin/console', 'app:send-after-idle', '--idle=' . $seconds, '--env=test'],
            __DIR__ . '/../..'
        );
        $this->idleSendProcess->setTimeout($seconds + 120);
        $this->idleSendProcess->start();

        // The first message has to be out before the server goes away.
        $deadline = microtime(true) + 60;
        while (!str_contains($this->idleSendProcess->getOutput(), 'Sent message 1')) {
            if (!$this->idleSendProcess->isRunning() || microtime(true) > $deadline) {
                throw new \RuntimeException("The first send did not happen.\nOutput: " . $this->idleSendProcess->getOutput() . "\nError: " . $this->idleSendProcess->getErrorOutput());
            }
            usleep(100000);
        }

        $this->iRestartTheNatsServer();
        $this->idleSendProcess->wait();
    }

    private function createNatsStaleClient(): NatsClient
    {
        $client = new NatsClient(new NatsOptions(
            servers: ['nats://localhost:4225'],
            username: 'admin',
            password: 'password',
            connectTimeoutMs: 5000,
        ));
        $client->connect()->await();

        return $client;
    }

    /**
     * Cleans up all test resources after each scenario.
     *
     * Stops consumer processes, deletes NATS streams (test + failure), clears
     * marker and retry-state files, removes the temporary YAML config, and resets
     * the Symfony cache. Exceptions during cleanup are intentionally swallowed
     * to prevent one scenario's cleanup failure from cascading into subsequent ones.
     */
    #[AfterScenario]
    public function cleanup(): void
    {
        sleep(1);
        if ($this->advisoryClient !== null) {
            try {
                $this->advisoryClient->disconnect()->await();
            } catch (\Throwable $e) {
                // Ignore cleanup errors
            }
            $this->advisoryClient = null;
            $this->terminations = null;
            $this->consumerAdvisories = null;
        }
        // Stop consumer process if running
        if ($this->consumerProcess && $this->consumerProcess->isRunning()) {
            $this->consumerProcess->stop();
        }

        // Stop multiple consumer processes if running
        foreach ($this->consumerProcesses as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        $this->consumerProcesses = [];

        // Clean up test streams if they exist
        if ($this->shouldNatsBeRunning) {
            try {
                $client = $this->createAppropriateNatsClient();
                $client->jetStream()->getStream($this->testStreamName)->await();
                $client->jetStream()->deleteStream($this->testStreamName)->await();
            } catch (\Exception $e) {
                // Ignore cleanup errors
            }

            if ($this->secondStreamName !== null) {
                try {
                    $this->createNatsClient()->jetStream()->deleteStream($this->secondStreamName)->await();
                } catch (\Exception $e) {
                    // Ignore cleanup errors
                }
            }

            // Clean up failure stream if it exists
            if (!$this->useTls && !$this->useMtls) {
                try {
                    $client = $this->createNatsClient();
                    $client->jetStream()->getStream($this->failedStreamName)->await();
                    $client->jetStream()->deleteStream($this->failedStreamName)->await();
                } catch (\Exception $e) {
                    // Ignore cleanup errors
                }
            }
        }

        // Only stop NATS server if the scenario explicitly required it to be down
        if (!$this->shouldNatsBeRunning) {
            $this->stopNatsServer();
        }

        // Clean the retry state directory
        if (is_dir($this->retryStateDir)) {
            $files = glob($this->retryStateDir . '/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        //clear the var/test_files directory
        if (is_dir($this->testFilesDir)) {
            $files = glob($this->testFilesDir . '/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        foreach ($this->commandEnvironment as $name) {
            unset($_ENV[$name]);
        }
        $this->commandEnvironment = [];

        if ($this->seedFile !== null) {
            unlink($this->seedFile);
            $this->seedFile = null;
        }

        if ($this->credsFile !== null) {
            @unlink($this->credsFile);
            $this->credsFile = null;
        }

        if ($this->signingService !== null) {
            $this->signingService->stop(0);
            $this->signingService = null;
        }

        // Remove temporary config file and clear cache
        $configFile = __DIR__ . '/../../config/packages/test_messenger.yaml';
        if (file_exists($configFile)) {
            unlink($configFile);
        }
        $this->resetSymfonyCache();

        // Reset counters
        $this->messagesSent = 0;
        $this->messagesConsumed = 0;
        $this->consumerProcess = null;
        $this->listingCommand = null;
        $this->useTls = false;
        $this->useMtls = false;
        $this->useStaleServer = false;
        $this->useJwtServer = false;
        $this->useTokenServer = false;
        $this->useLeafNode = false;
        $this->useImportServer = false;
        $this->idleSendProcess = null;
        $this->testStreamName = 'stream';
        $this->testSubject = 'test.messages';
        $this->secondaryTestSubject = null;
        $this->secondStreamName = null;
    }

    private function startNatsServer(): void
    {
        // In CI environments, NATS might already be running
        // First check if NATS is already accessible
        if ($this->isNatsRunning()) {
            return; // NATS is already running
        }

        // The TLS and mTLS servers need the test certificates, which are generated rather than committed (#9).
        $certificates = new Process(['bash', __DIR__ . '/../../../nats/certs/generate.sh']);
        $certificates->run();
        if (!$certificates->isSuccessful()) {
            throw new \RuntimeException('Failed to generate the test TLS certificates: ' . $certificates->getErrorOutput());
        }

        // The NKey user and the logins of the server in operator mode are generated too (#9).
        $credentials = new Process(['bash', __DIR__ . '/../../../nats/auth/generate.sh']);
        $credentials->setTimeout(180);
        $credentials->run();
        if (!$credentials->isSuccessful()) {
            throw new \RuntimeException('Failed to generate the test NKey and JWT credentials: ' . $credentials->getErrorOutput());
        }

        // Use docker compose to start NATS
        $command = ['docker', 'compose', 'up', '-d'];
        $process = new Process($command, __DIR__ . '/../../../nats');
        $process->run();

        if (!$process->isSuccessful()) {
            // In CI, the container might already be running, check if NATS is accessible
            if ($this->isNatsRunning()) {
                return; // NATS is accessible despite docker compose failure
            }
            throw new \RuntimeException('Failed to start NATS server: ' . $process->getErrorOutput());
        }

        // The JetStream cluster the stack also brings up can bootstrap its meta group with only two of its
        // three servers (#222): wait until it has formed, recreating the three containers a bounded number of
        // times when it has not.
        $guard = new Process(['php', __DIR__ . '/../../../../scripts/wait-for-test-cluster.php']);
        $guard->setTimeout(180);
        $guard->run();
        if (!$guard->isSuccessful()) {
            throw new \RuntimeException('The test cluster did not form its JetStream meta group: ' . $guard->getOutput() . $guard->getErrorOutput());
        }
    }

    private function resetSymfonyCache(): void
    {
        $cacheDir = __DIR__ . '/../../var/cache/test';
        if (is_dir($cacheDir)) {
            $process = new Process(['rm', '-rf', $cacheDir]);
            $process->run();
        }
    }

    private function stopNatsServer(): void
    {
        // Stop only the plain test server (service "nats", container nats_test, port 4222), not the whole
        // stack: "down" also took every other container and the network with it, including the JetStream
        // cluster, which then bootstrapped a new meta group once the next scenario brought the stack back up
        // (#222).
        $command = ['docker', 'compose', 'stop', 'nats'];
        $process = new Process($command, __DIR__ . '/../../../nats');
        $process->run();
    }

    private function waitForNatsToBeReady(): void
    {
        $maxAttempts = 30;
        $attempt = 0;

        while ($attempt < $maxAttempts) {
            // First check TCP connectivity
            $socket = @fsockopen('localhost', 4222, $errno, $errstr, 1);
            if ($socket !== false) {
                fclose($socket);

                // TCP is working, now try NATS client
                try {
                    $client = $this->createNatsClient();
                    $client->jetStream()->accountInfo()->await();
                    return; // NATS is ready
                } catch (\Exception $e) {
                    // Continue retrying
                } catch (\Throwable $e) {
                    // Continue retrying
                }
            }

            $attempt++;
            sleep(1);
        }

        throw new \RuntimeException('NATS server did not become ready within 30 seconds');
    }

    /**
     * Writes a transport configuration whose only non-default option is auto_setup.
     *
     * Kept free of stream_max_age and friends so the scenarios exercise provisioning itself rather
     * than any particular stream setting.
     */
    private function writeAutoSetupTransportConfiguration(bool $enabled): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?auto_setup=%s'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $enabled ? 'true' : 'false',
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    private function createNatsClient(): NatsClient
    {
        $client = new NatsClient(new NatsOptions(
            servers: ['nats://localhost:4222'],
            username: 'admin',
            password: 'password',
            connectTimeoutMs: 5000,
        ));
        $client->connect()->await();

        return $client;
    }

    private function isNatsRunning(): bool
    {
        // First, try a simple TCP connection test
        $socket = @fsockopen('localhost', 4222, $errno, $errstr, 2);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        // If TCP connection works, try a simple NATS client test
        try {
            $client = $this->createNatsClient();
            $client->jetStream()->accountInfo()->await();
            return true;
        } catch (\Exception $e) {
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function waitForNatsTlsToBeReady(): void
    {
        $maxAttempts = 30;
        $attempt = 0;

        while ($attempt < $maxAttempts) {
            $socket = @fsockopen('localhost', 4223, $errno, $errstr, 1);
            if ($socket !== false) {
                fclose($socket);

                try {
                    $client = $this->createNatsTlsClient();
                    $client->jetStream()->accountInfo()->await();
                    return;
                } catch (\Exception $e) {
                    // Continue retrying
                } catch (\Throwable $e) {
                    // Continue retrying
                }
            }

            $attempt++;
            sleep(1);
        }

        throw new \RuntimeException('NATS TLS server did not become ready within 30 seconds');
    }

    private function createNatsTlsClient(): NatsClient
    {
        $caFile = realpath(__DIR__ . '/../../../nats/certs/ca.pem');

        $client = new NatsClient(new NatsOptions(
            servers: ['tls://localhost:4223'],
            username: 'admin',
            password: 'password',
            connectTimeoutMs: 5000,
            tlsRequired: true,
            tlsHandshakeFirst: true,
            tlsCaFile: $caFile,
            tlsVerifyPeer: true,
            tlsPeerName: 'localhost',
        ));
        $client->connect()->await();

        return $client;
    }

    private function waitForNatsMtlsToBeReady(): void
    {
        $maxAttempts = 30;
        $attempt = 0;

        while ($attempt < $maxAttempts) {
            $socket = @fsockopen('localhost', 4224, $errno, $errstr, 1);
            if ($socket !== false) {
                fclose($socket);

                try {
                    $client = $this->createNatsMtlsClient();
                    $client->jetStream()->accountInfo()->await();
                    return;
                } catch (\Exception $e) {
                    // Continue retrying
                } catch (\Throwable $e) {
                    // Continue retrying
                }
            }

            $attempt++;
            sleep(1);
        }

        throw new \RuntimeException('NATS mTLS server did not become ready within 30 seconds');
    }

    private function createNatsMtlsClient(): NatsClient
    {
        $caFile = realpath(__DIR__ . '/../../../nats/certs/ca.pem');
        $certFile = realpath(__DIR__ . '/../../../nats/certs/client-cert.pem');
        $keyFile = realpath(__DIR__ . '/../../../nats/certs/client-key.pem');

        $client = new NatsClient(new NatsOptions(
            servers: ['tls://localhost:4224'],
            username: 'admin',
            password: 'password',
            connectTimeoutMs: 5000,
            tlsRequired: true,
            tlsHandshakeFirst: true,
            tlsCaFile: $caFile,
            tlsCertFile: $certFile,
            tlsKeyFile: $keyFile,
            tlsVerifyPeer: true,
            tlsPeerName: 'localhost',
        ));
        $client->connect()->await();

        return $client;
    }

    /**
     * The logins of the test servers, as tests/nats/auth/generate.sh wrote them.
     *
     * @return array<string, array<string, string>>
     */
    private function credentials(): array
    {
        $file = __DIR__ . '/../../../nats/auth/credentials.json';
        if (!is_file($file)) {
            throw new \RuntimeException('No test credentials: run composer nats:start, which generates them (tests/nats/auth/README.md)');
        }

        return json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }

    private function createNatsJwtClient(): NatsClient
    {
        $user = $this->credentials()['jwt_user'];
        $signer = new NkeySeedSigner($user['seed']);

        $client = new NatsClient(new NatsOptions(
            servers: ['nats://127.0.0.1:4229'],
            connectTimeoutMs: 5000,
            jwt: $user['jwt'],
            nkey: $signer->publicKey(),
            nonceSigner: $signer,
        ));
        $client->connect()->await();

        return $client;
    }

    private function createNatsTokenClient(): NatsClient
    {
        $client = new NatsClient(new NatsOptions(
            servers: ['nats://127.0.0.1:4230'],
            connectTimeoutMs: 5000,
            token: self::TEST_TOKEN,
        ));
        $client->connect()->await();

        return $client;
    }

    /** A client on the hub of the leaf node, whose JetStream it reaches without a domain, as its own. */
    private function createNatsHubClient(): NatsClient
    {
        $client = new NatsClient(new NatsOptions(servers: ['nats://127.0.0.1:4232'], connectTimeoutMs: 5000));
        $client->connect()->await();

        return $client;
    }

    /** A client on the leaf node, which reaches the hub's JetStream only with the domain, jetStream(domain: 'hub'). */
    private function createNatsLeafClient(): NatsClient
    {
        $client = new NatsClient(new NatsOptions(servers: ['nats://127.0.0.1:4231'], connectTimeoutMs: 5000));
        $client->connect()->await();

        return $client;
    }

    /** A client on the leaf node older than message schedules, which reaches the same hub's JetStream with the domain. */
    private function createNatsOldLeafClient(): NatsClient
    {
        $client = new NatsClient(new NatsOptions(servers: ['nats://127.0.0.1:4233'], connectTimeoutMs: 5000));
        $client->connect()->await();

        return $client;
    }

    /** A client in the account ORIGIN of tests/nats/nats-import.conf, which holds the streams, as its own JetStream. */
    private function createNatsImportOriginClient(): NatsClient
    {
        $client = new NatsClient(new NatsOptions(
            servers: ['nats://127.0.0.1:4234'],
            connectTimeoutMs: 5000,
            username: self::IMPORT_ORIGIN_USER,
            password: self::IMPORT_ORIGIN_PASSWORD,
        ));
        $client->connect()->await();

        return $client;
    }

    /**
     * Waits until a test server of its own answers JetStream requests, under $domain when one is given. On a stack started
     * before that server was added, port 4222 is up, so startNatsServer() returned at once, and this port is closed:
     * starts that one service.
     *
     * @param \Closure(): NatsClient $createClient
     */
    private function waitForTestServer(string $service, int $port, \Closure $createClient, ?string $domain = null): void
    {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 2);
        if ($socket === false) {
            (new Process(['docker', 'compose', 'up', '-d', $service], __DIR__ . '/../../../nats'))->run();
        } else {
            fclose($socket);
        }

        $deadline = microtime(true) + 60;
        while (true) {
            try {
                $createClient()->jetStream(domain: $domain)->accountInfo()->await();

                return;
            } catch (\Throwable $e) {
                if (microtime(true) > $deadline) {
                    throw new \RuntimeException(sprintf('The test server %s (port %d) did not become ready: %s', $service, $port, $e->getMessage()));
                }
                usleep(500000);
            }
        }
    }

    /**
     * Sets a variable of the environment the scenario's commands run in: Process passes $_ENV on to them. cleanup() removes it.
     */
    private function setCommandEnvironment(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        $this->commandEnvironment[] = $name;
    }

    /**
     * Writes a transport on one test server whose DSN holds no user or password, so that it logs in with these options
     * alone, or with what $query adds to the DSN.
     *
     * @param array<string, string> $options
     */
    private function writeTransportThatLogsInWith(int $port, array $options, string $query = '', string $scheme = 'nats-jetstream'): void
    {
        $optionLines = '';
        foreach ($options as $name => $value) {
            $optionLines .= sprintf("                    %s: '%s'\n", $name, $value);
        }

        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: '%s://127.0.0.1:%d/%s/%s?stream_max_age=900%s'\n                options:\n%s                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\TestMessage': test_transport\n",
            $scheme,
            $port,
            $this->testStreamName,
            $this->testSubject,
            $query,
            $optionLines
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * A console command must have failed, and its output must say $expected. The console wraps a long message at any
     * character, so the two are compared without their whitespace.
     */
    private function assertCommandFailedSaying(?Process $process, string $expected): void
    {
        if ($process === null) {
            throw new \RuntimeException('The command was not run');
        }

        $output = $process->getOutput() . $process->getErrorOutput();
        if ($process->isSuccessful()) {
            throw new \RuntimeException(sprintf("Expected the command to fail saying \"%s\", but it succeeded.\nOutput: %s", $expected, $output));
        }

        if (!str_contains((string) preg_replace('/\s+/', '', $output), (string) preg_replace('/\s+/', '', $expected))) {
            throw new \RuntimeException(sprintf("Expected the command to fail saying \"%s\".\nOutput: %s", $expected, $output));
        }
    }

    /**
     * Selects the correct NATS client (plain, TLS, or mTLS) based on the current
     * scenario's connection flags. This ensures stream verification queries use
     * the same connection type as the transport under test.
     */
    private function createAppropriateNatsClient(): NatsClient
    {
        if ($this->clusterServer !== null) {
            return $this->createNatsClusterClient();
        }
        if ($this->useStaleServer) {
            return $this->createNatsStaleClient();
        }
        if ($this->useJwtServer) {
            return $this->createNatsJwtClient();
        }
        if ($this->useTokenServer) {
            return $this->createNatsTokenClient();
        }
        if ($this->useLeafNode) {
            return $this->createNatsHubClient();
        }
        if ($this->useImportServer) {
            return $this->createNatsImportOriginClient();
        }
        if ($this->useMtls) {
            return $this->createNatsMtlsClient();
        }
        if ($this->useTls) {
            return $this->createNatsTlsClient();
        }
        return $this->createNatsClient();
    }

    private function verifyStreamExists(): void
    {
        $client = $this->createAppropriateNatsClient();

        try {
            $client->jetStream()->getStream($this->testStreamName)->await();
        } catch (\Throwable $e) {
            throw new \RuntimeException("Stream '{$this->testStreamName}' does not exist");
        }
    }

    #[Given('the test files directory is clean')]
    public function theTestFilesDirectoryIsClean(): void
    {
        if (is_dir($this->testFilesDir)) {
            // Remove all files in the directory
            $files = glob($this->testFilesDir . '/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        } else {
            mkdir($this->testFilesDir, 0755, true);
        }
    }

    /**
     * Asserts that the messenger:stats output shows exactly the expected number of
     * messages waiting in the test_transport queue.
     *
     * Verification: runs `messenger:stats --env=test` and parses the output with a
     * regex for `test_transport <count>`. Throws if parsing fails or count differs.
     */
    #[Then('the messenger stats should show exactly :expectedCount messages waiting')]
    public function theMessengerStatsShouldShowExactlyMessagesWaiting(int $expectedCount): void
    {
        $process = new Process([
            'php',
            'bin/console',
            'messenger:stats',
            '--env=test'
        ], __DIR__ . '/../..');

        $process->run();
        $output = $process->getErrorOutput() ?: $process->getOutput();

        if (!preg_match('/test_transport\s+(\d+)/', $output, $matches)) {
            throw new \RuntimeException(
                "Could not parse messenger stats output. Full output: {$output}"
            );
        }

        $actualCount = (int) $matches[1];

        if ($actualCount !== $expectedCount) {
            throw new \RuntimeException(
                sprintf(
                    'Expected exactly %d messages waiting in messenger stats, but found %d. Full output: %s',
                    $expectedCount,
                    $actualCount,
                    $output
                )
            );
        }
    }

    /**
     * Asserts that the test files directory contains exactly the expected number of
     * marker files (message_*.txt). Each file is created by the test message handler
     * as proof that a message was successfully processed.
     */
    #[Then('the test files directory should contain exactly :count files')]
    public function theTestFilesDirectoryShouldContainExactlyFiles(int $count): void
    {
        if (!is_dir($this->testFilesDir)) {
            throw new \RuntimeException("Test files directory does not exist: {$this->testFilesDir}");
        }

        $files = glob($this->testFilesDir . '/message_*.txt');
        $actualCount = count($files);

        if ($actualCount !== $count) {
            throw new \RuntimeException(
                sprintf(
                    'Expected exactly %d files in test directory, but found %d. Directory: %s',
                    $count,
                    $actualCount,
                    $this->testFilesDir
                )
            );
        }
    }

    #[Then('the test files directory should contain :count files')]
    public function theTestFilesDirectoryShouldContainFiles(int $count): void
    {
        if (!is_dir($this->testFilesDir)) {
            throw new \RuntimeException("Test files directory does not exist: {$this->testFilesDir}");
        }

        $files = glob($this->testFilesDir . '/message_*.txt');
        $actualCount = count($files);

        if ($actualCount !== $count) {
            throw new \RuntimeException(
                sprintf(
                    'Expected %d files in test directory, but found %d. Directory: %s',
                    $count,
                    $actualCount,
                    $this->testFilesDir
                )
            );
        }
    }

    /**
     * Like the failure-transport setup, with Symfony's retries carried out by NATS: the transport NAKs a failed
     * delivery with Symfony's delay instead of publishing a retry copy (retry_via=nak).
     */
    #[Given('I have a messenger transport configured with NAK retries and a failure transport')]
    public function iHaveAMessengerTransportConfiguredWithNakRetriesAndAFailureTransport(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        failure_transport: failed_transport\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&retry_via=nak'\n                serializer: 'messenger.transport.native_php_serializer'\n                retry_strategy:\n                    max_retries: 2\n                    delay: 100\n                    multiplier: 2\n            failed_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\FailingMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $this->failedStreamName,
            $this->failedSubject,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    /**
     * Changes the max_deliver of the transport's durable consumer behind the transport's back, as another
     * configuration's setup on the same consumer or a change by hand does, after "the NATS stream is set up" wrote
     * it without one. Up to 5.9.0 the transport took the max_deliver option for the consumer's limit: with the
     * option unset it NAKed the retry of the consumer's last delivery, NATS redelivered nothing, and the message was
     * lost after 2 attempts with no failure-transport copy.
     */
    #[Given('the transport\'s consumer allows :limit deliveries, which the max_deliver option does not say')]
    public function theTransportsConsumerAllowsDeliveriesWhichTheMaxDeliverOptionDoesNotSay(int $limit): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            $jetStream = $client->jetStream();
            $jetStream->addConsumer($this->testStreamName, ConsumerConfiguration::create()
                ->durable('client')
                ->filterSubject($this->testSubject)
                ->ackPolicy(AckPolicy::Explicit)
                ->deliverPolicy(DeliverPolicy::All)
                ->maxDeliver($limit))->await();

            $config = $jetStream->getConsumer($this->testStreamName, 'client')->await()->raw['config'] ?? [];
            if (!is_array($config) || ($config['max_deliver'] ?? null) !== $limit) {
                throw new \RuntimeException(sprintf('The consumer did not take max_deliver %d: %s', $limit, json_encode($config)));
            }
        } finally {
            $client->disconnect()->await();
        }
    }

    /** The proxy that leaves the transport's consumer info requests unanswered, while a scenario runs it (#127). */
    private ?Process $consumerInfoProxy = null;

    /** The server and the login the transport of the consumer info scenarios connects with. */
    private string $consumerInfoServer = 'admin:password@localhost:4222';

    /** @var array{maxDeliver: int, maxRetries: int, requestTimeout: int, ackWait: int} */
    private array $consumerInfoOptions = ['maxDeliver' => 2, 'maxRetries' => 3, 'requestTimeout' => 1, 'ackWait' => 2];

    /**
     * The transport of the consumer info scenarios (#127): Symfony's retries carried out by NAKs, with the given
     * max_deliver, max_retries, request_timeout and ack_wait, and a failure transport. It starts on the main test
     * server as the admin, so that "the NATS stream is set up" creates the consumer with these options; a later step
     * moves it behind the proxy or to a user who may not ask for consumer info.
     */
    #[Given('I have a messenger transport configured for the consumer info reads with NAK retries, max_deliver :maxDeliver, max_retries :maxRetries, request_timeout :requestTimeout, ack_wait :ackWait and a failure transport')]
    public function iHaveAMessengerTransportConfiguredForTheConsumerInfoReads(int $maxDeliver, int $maxRetries, int $requestTimeout, int $ackWait): void
    {
        $this->consumerInfoServer = 'admin:password@localhost:4222';
        $this->consumerInfoOptions = ['maxDeliver' => $maxDeliver, 'maxRetries' => $maxRetries, 'requestTimeout' => $requestTimeout, 'ackWait' => $ackWait];
        $this->writeConsumerInfoTransportConfiguration();
    }

    /**
     * Starts tests/nats/consumer-info-proxy.php in front of the main test server, and points the transport at it: the
     * proxy drops every consumer info request and forwards everything else, so each read of the consumer's max_deliver
     * runs into request_timeout. The failure transport stays on the server itself.
     */
    #[Given('the transport\'s consumer info requests go unanswered')]
    public function theTransportsConsumerInfoRequestsGoUnanswered(): void
    {
        $this->consumerInfoProxy = new Process(['php', __DIR__ . '/../../../nats/consumer-info-proxy.php', '127.0.0.1:4222', '300']);
        $this->consumerInfoProxy->setTimeout(null);
        $this->consumerInfoProxy->start();

        $deadline = microtime(true) + 10;
        while (!preg_match('/^LISTENING (\d+)$/m', $this->consumerInfoProxy->getOutput(), $listening)) {
            if (!$this->consumerInfoProxy->isRunning() || microtime(true) > $deadline) {
                throw new \RuntimeException("The consumer info proxy did not start.\nOutput: " . $this->consumerInfoProxy->getOutput() . "\nError: " . $this->consumerInfoProxy->getErrorOutput());
            }
            usleep(50000);
        }

        $this->consumerInfoServer = 'admin:password@127.0.0.1:' . $listening[1];
        $this->writeConsumerInfoTransportConfiguration();
    }

    /**
     * Points the transport at the user of tests/nats/nats.conf who may publish anything but a consumer info request:
     * the server refuses each read of the consumer's max_deliver at once, for lack of permission.
     */
    #[Given('the transport connects as a user who may not ask for consumer info')]
    public function theTransportConnectsAsAUserWhoMayNotAskForConsumerInfo(): void
    {
        $this->consumerInfoServer = 'no_consumer_info:password@localhost:4222';
        $this->writeConsumerInfoTransportConfiguration();
    }

    /**
     * The consumer ran until its message limit and exited with code 0: no read of the consumer info, unanswered or
     * refused, left the send of a retry and stopped it, as a read that got no answer did up to 5.11.0.
     */
    #[Then('the consumer should have run to its limit, not stopped by a consumer info read')]
    public function theConsumerShouldHaveRunToItsLimitNotStoppedByAConsumerInfoRead(): void
    {
        if (!$this->consumerProcess) {
            throw new \RuntimeException('Consumer process not started');
        }

        $this->consumerProcess->wait();
        $output = $this->consumerProcess->getOutput() . $this->consumerProcess->getErrorOutput();
        if ($this->consumerProcess->getExitCode() !== 0 || str_contains($output, 'TimeoutException') || str_contains($output, 'ConnectionException')) {
            throw new \RuntimeException(sprintf("Expected the consumer to run to its limit and exit with code 0, it exited with code %s.\nConsumer output: %s", var_export($this->consumerProcess->getExitCode(), true), $output));
        }
    }

    /**
     * The proxy dropped at least one consumer info request of the transport's consumer, and nothing else: without
     * that the scenario would not have shown a read that got no answer.
     */
    #[Then('the transport\'s consumer info requests should have gone unanswered')]
    public function theTransportsConsumerInfoRequestsShouldHaveGoneUnanswered(): void
    {
        if ($this->consumerInfoProxy === null) {
            throw new \RuntimeException('The consumer info proxy was not started');
        }

        preg_match_all('/^DROPPED (\S+)$/m', $this->consumerInfoProxy->getOutput(), $dropped);
        $expected = sprintf('$JS.API.CONSUMER.INFO.%s.client', $this->testStreamName);
        if ($dropped[1] === [] || array_unique($dropped[1]) !== [$expected]) {
            throw new \RuntimeException(sprintf('Expected the proxy to drop requests to %s only, it dropped: %s', $expected, json_encode($dropped[1])));
        }

        echo sprintf("The proxy dropped %d consumer info request(s).\n", count($dropped[1]));
    }

    /**
     * The transport warned once per consumer process that the consumer info could not be read and that the
     * max_deliver option decided, through FrameworkBundle's default logger on the consumer's stderr: with the advice to
     * let the user ask for consumer info after a refusal, and that it is asked again otherwise.
     */
    #[Then('the consumer should have warned once that the consumer info could not be read, so the max_deliver option decided')]
    public function theConsumerShouldHaveWarnedOnceThatTheConsumerInfoCouldNotBeRead(): void
    {
        $this->assertConsumerInfoWarning(' It is asked again at the next retry.');
    }

    #[Then('the consumer should have warned once that the user may not ask for consumer info, so the max_deliver option decided')]
    public function theConsumerShouldHaveWarnedOnceThatTheUserMayNotAskForConsumerInfo(): void
    {
        $this->assertConsumerInfoWarning(sprintf(' Let this user ask for consumer info ($JS.API.CONSUMER.INFO.%s.client).', $this->testStreamName));
    }

    private function assertConsumerInfoWarning(string $ending): void
    {
        if (!$this->consumerProcess) {
            throw new \RuntimeException('Consumer process not started');
        }

        $output = $this->consumerProcess->getOutput() . $this->consumerProcess->getErrorOutput();
        $pattern = sprintf(
            '/%s\(.+\), so the max_deliver option \(%d\) tells which delivery is the last one\.%s/',
            preg_quote(sprintf('retry_via=nak on stream "%s": consumer "client" could not be read for its max_deliver ', $this->testStreamName), '/'),
            $this->consumerInfoOptions['maxDeliver'],
            preg_quote($ending, '/'),
        );
        $found = preg_match_all($pattern, $output);
        $any = substr_count($output, 'could not be read for its max_deliver');
        if ($found !== 1 || $any !== 1) {
            throw new \RuntimeException(sprintf("Expected the consumer info warning once, ending \"%s\"; found it %d time(s), and %d such warning(s) in all.\nConsumer output: %s", $ending, $found, $any, $output));
        }
    }

    #[AfterScenario]
    public function stopTheConsumerInfoProxy(): void
    {
        if ($this->consumerInfoProxy !== null) {
            $this->consumerInfoProxy->stop(1);
            $this->consumerInfoProxy = null;
        }
        $this->consumerInfoServer = 'admin:password@localhost:4222';
    }

    /**
     * The consumer info scenarios' transport on $consumerInfoServer, and its failure transport on the main test server
     * as the admin. A delivery left unsettled comes back after ack_wait, which setup() writes to the consumer.
     */
    private function writeConsumerInfoTransportConfiguration(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        failure_transport: failed_transport\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://%s/%s/%s?stream_max_age=900&retry_via=nak&max_deliver=%d&request_timeout=%d&ack_wait=%d'\n                serializer: 'messenger.transport.native_php_serializer'\n                retry_strategy:\n                    max_retries: %d\n                    delay: 100\n                    multiplier: 2\n            failed_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\FailingMessage': test_transport\n",
            $this->consumerInfoServer,
            $this->testStreamName,
            $this->testSubject,
            $this->consumerInfoOptions['maxDeliver'],
            $this->consumerInfoOptions['requestTimeout'],
            $this->consumerInfoOptions['ackWait'],
            $this->consumerInfoOptions['maxRetries'],
            $this->failedStreamName,
            $this->failedSubject,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * Writes a metadata entry and a description onto the transport's durable consumer behind the transport's back, as
     * an operator's `nats consumer edit` does, after "the NATS stream is set up" created it with neither: the
     * consumer's configuration as the transport sends it plus the two fields, then a check that the server took them.
     * Up to 5.10.1 the next setup() sent the consumer's configuration without either, and the server cleared both
     * (#145).
     */
    #[Given('another client adds the consumer metadata entry :name with :value and the consumer description :description')]
    public function anotherClientAddsTheConsumerMetadataEntryAndTheConsumerDescription(string $name, string $value, string $description): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            $jetStream = $client->jetStream();
            $jetStream->addConsumer($this->testStreamName, ConsumerConfiguration::create()
                ->durable('client')
                ->filterSubject($this->testSubject)
                ->ackPolicy(AckPolicy::Explicit)
                ->deliverPolicy(DeliverPolicy::All)
                ->metadata([$name => $value])
                ->description($description))->await();

            $config = $jetStream->getConsumer($this->testStreamName, 'client')->await()->raw['config'] ?? [];
            if (!is_array($config) || $this->consumerMetadataWithoutTheServersEntries($config) !== [$name => $value] || ($config['description'] ?? null) !== $description) {
                throw new \RuntimeException(sprintf('The consumer did not take the metadata entry and the description: %s', json_encode($config)));
            }
        } finally {
            $client->disconnect()->await();
        }
    }

    #[Then('the transport\'s consumer should still have the consumer metadata entry :name with :value and the consumer description :description')]
    public function theTransportsConsumerShouldStillHaveTheConsumerMetadataEntryAndTheConsumerDescription(string $name, string $value, string $description): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            $config = $client->jetStream()->getConsumer($this->testStreamName, 'client')->await()->raw['config'] ?? [];
        } finally {
            $client->disconnect()->await();
        }

        if (!is_array($config) || $this->consumerMetadataWithoutTheServersEntries($config) !== [$name => $value] || ($config['description'] ?? null) !== $description) {
            throw new \RuntimeException(sprintf(
                'Expected the consumer to keep the metadata entry "%s" => "%s" and the description "%s", but its configuration is: %s',
                $name,
                $value,
                $description,
                json_encode($config),
            ));
        }
    }

    /**
     * The entries of a consumer's metadata but the server's own: from 2.11 on the server writes `_nats.req.level`,
     * `_nats.ver` and `_nats.level` into every consumer's, 2.10 none.
     *
     * @param array<mixed> $config
     * @return array<string, mixed>
     */
    private function consumerMetadataWithoutTheServersEntries(array $config): array
    {
        $metadata = is_array($config['metadata'] ?? null) ? $config['metadata'] : [];
        $entries = [];
        foreach ($metadata as $name => $value) {
            if (!str_starts_with((string) $name, '_nats.')) {
                $entries[(string) $name] = $value;
            }
        }

        return $entries;
    }

    /**
     * The transport logs once per transport object that the consumer's max_deliver is not the option's, through the
     * logger the bundle gives it: FrameworkBundle's default logger writes it to the consumer's stderr.
     */
    #[Then('the consumer should have warned once that the consumer allows :limit deliveries and the option says none')]
    public function theConsumerShouldHaveWarnedOnceThatTheConsumerAllowsDeliveriesAndTheOptionSaysNone(int $limit): void
    {
        if (!$this->consumerProcess) {
            throw new \RuntimeException('Consumer process not started');
        }

        $output = $this->consumerProcess->getOutput() . $this->consumerProcess->getErrorOutput();
        $warning = sprintf(
            'retry_via=nak on stream "%s": consumer "client" has max_deliver %d and the max_deliver option is unset (no limit).',
            $this->testStreamName,
            $limit,
        );
        $warnings = substr_count($output, $warning);
        if ($warnings !== 1) {
            throw new \RuntimeException(sprintf("Expected the max_deliver warning once, found it %d time(s).\nConsumer output: %s", $warnings, $output));
        }
    }

    /**
     * With retry_via=copy, the default, and no scheduled_messages, Symfony's retry copy is published at once; the
     * transport warns once per consumer process with the delay it dropped, which carries Symfony's jitter (5.10.0).
     */
    #[Then('the consumer should have warned once that Symfony\'s retry was published without its delay')]
    public function theConsumerShouldHaveWarnedOnceThatSymfonysRetryWasPublishedWithoutItsDelay(): void
    {
        $this->assertConsumerLoggedOnce(sprintf(
            'retry_via=copy on stream "%s", subject "%s": Symfony\'s retry was published at once, without its delay of',
            $this->testStreamName,
            $this->testSubject,
        ));
    }

    /**
     * With scheduled_messages, Symfony's retry copy whose delay the stream's max age would not keep the schedule for is
     * cut to stream_max_age less a second; the transport warns once per consumer process (#218).
     */
    #[Then('the consumer should have warned once that Symfony\'s retry of :asked ms waits :used ms on a stream_max_age of :maxAge s')]
    public function theConsumerShouldHaveWarnedOnceThatSymfonysRetryWasCutToTheStreamsMaxAge(int $asked, int $used, int $maxAge): void
    {
        $this->assertConsumerLoggedOnce(sprintf(
            'Stream "%s", subject "%s": Symfony\'s retry asked for a delay of %d ms, longer than a delayed message can wait'
            . ' with stream_max_age (%d s): the stream removes it once it is %d s old, before it is due. The retry waits'
            . ' %d ms instead (stream_max_age less a second). Give the retry strategy a max_delay of at most %d ms.',
            $this->testStreamName,
            $this->testSubject,
            $asked,
            $maxAge,
            $maxAge,
            $used,
            $used,
        ));
    }

    #[Given('I have a messenger transport configured with the NATS retry handler, max_deliver :maxDeliver and interest retention')]
    public function iHaveAMessengerTransportConfiguredWithTheNatsRetryHandlerMaxDeliverAndInterestRetention(int $maxDeliver): void
    {
        $this->writeTransportConfiguration(sprintf('stream_max_age=900&retry_handler=nats&max_deliver=%d&stream_retention=interest', $maxDeliver));
    }

    /**
     * On a standalone server NATS deletes a message stopped at max_deliver from an interest stream at a restart before
     * 2.12.9, and on 2.14.0 (measured, docs/symfony_retry_via.md); setup() warns on those servers and only there. The
     * oldest-server job's NATS 2.10 gets the warning, the latest server none.
     */
    #[Then('the setup should have warned that NATS deletes a message stopped at max_deliver exactly when the server\'s version does')]
    public function theSetupShouldHaveWarnedThatNatsDeletesAMessageStoppedAtMaxDeliverExactlyWhenTheServersVersionDoes(): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            $client->connect()->await();
            $version = (string) $client->serverInfo()?->version;
        } finally {
            $client->disconnect()->await();
        }

        $release = preg_replace('/^v?(\d+\.\d+\.\d+).*$/', '$1', $version) ?? '';
        $deletes = version_compare($release, '2.12.9', '<') || (version_compare($release, '2.14.0', '>=') && version_compare($release, '2.14.1', '<'));
        $output = $this->setupProcess->getOutput() . $this->setupProcess->getErrorOutput();
        $warnings = substr_count($output, 'deletes a message that reached max_deliver from a stream with interest retention, at a restart of the server');
        if ($warnings !== ($deletes ? 1 : 0)) {
            throw new \RuntimeException(sprintf("Expected %d warning(s) on NATS %s, found %d.\nSetup output: %s", $deletes ? 1 : 0, $version, $warnings, $output));
        }
    }

    private function assertConsumerLoggedOnce(string $text): void
    {
        if (!$this->consumerProcess) {
            throw new \RuntimeException('Consumer process not started');
        }

        $output = $this->consumerProcess->getOutput() . $this->consumerProcess->getErrorOutput();
        $found = substr_count($output, $text);
        if ($found !== 1) {
            throw new \RuntimeException(sprintf("Expected the consumer to log \"%s\" once, found it %d time(s).\nConsumer output: %s", $text, $found, $output));
        }
    }

    #[When('I send :count unrecoverable failing message')]
    #[When('I send :count unrecoverable failing messages')]
    public function iSendUnrecoverableFailingMessages(int $count): void
    {
        $this->messagesSent = $count;

        $sendProcess = new Process(['php', 'bin/console', 'app:send-failing-messages', (string) $count, '--unrecoverable', '--env=test'], __DIR__ . '/../..');
        $sendProcess->setTimeout(60);
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(sprintf('Failed to send failing messages. Exit code: %d. Output: %s. Error: %s', $sendProcess->getExitCode(), $sendProcess->getOutput(), $sendProcess->getErrorOutput()));
        }
    }

    /**
     * Nats mode with max_deliver and the given max_retries, the igbinary serializer, and the message of two handlers
     * routed to the transport (#125).
     */
    #[Given('I have a messenger transport configured with NATS retry handler, max deliver of :maxDeliver and max retries of :maxRetries, routing the message of two handlers')]
    public function iHaveAMessengerTransportConfiguredWithNatsRetryHandlerMaxDeliverAndMaxRetriesRoutingTheMessageOfTwoHandlers(int $maxDeliver, int $maxRetries): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&retry_handler=nats&max_deliver=%d'\n                serializer: '%s'\n                retry_strategy:\n                    max_retries: %d\n        routing:\n            'App\\Async\\TwoHandlersMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $maxDeliver,
            self::IGBINARY_SERIALIZER,
            $maxRetries
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);

        $this->resetSymfonyCache();
    }

    /**
     * Starts listening for every advisory NATS publishes about the transport's consumer
     * (`$JS.EVENT.ADVISORY.CONSUMER.<kind>.<stream>.client`), in the order the server publishes them, for
     * {@see theTransportsConsumerShouldHavePublishedForStreamSequence()}.
     */
    #[Given('I listen for the advisories of the transport\'s consumer')]
    public function iListenForTheAdvisoriesOfTheTransportsConsumer(): void
    {
        $this->advisoryClient = $this->createAppropriateNatsClient();
        $this->consumerAdvisories = $this->advisoryClient
            ->subscribeQueue('$JS.EVENT.ADVISORY.CONSUMER.*.' . $this->testStreamName . '.client')
            ->await();
        $this->advisoryClient->flush()->await();
    }

    /**
     * One message, to {@see \App\Async\FirstOfTwoHandlers} and {@see \App\Async\SecondOfTwoHandlers}, each failing
     * `for good` (an UnrecoverableMessageHandlingException on every run) or `once` (a RuntimeException on its first
     * run, then it succeeds).
     */
    #[When('I send a message to two handlers, the first failing :first and the second :second')]
    public function iSendAMessageToTwoHandlers(string $first, string $second): void
    {
        $this->messagesSent = 1;

        $sendProcess = new Process(['php', 'bin/console', 'app:send-two-handlers-message', $first, $second, '--env=test'], __DIR__ . '/../..');
        $sendProcess->setTimeout(60);
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(sprintf('Failed to send the message. Exit code: %d. Output: %s. Error: %s', $sendProcess->getExitCode(), $sendProcess->getOutput(), $sendProcess->getErrorOutput()));
        }
    }

    /**
     * A consumer that stops after the given number of deliveries, or after 20 s when fewer come.
     */
    #[When('I start a messenger consumer that stops after :count delivery')]
    #[When('I start a messenger consumer that stops after :count deliveries')]
    public function iStartAMessengerConsumerThatStopsAfterDeliveries(int $count): void
    {
        $this->consumerProcess = new Process(
            ['php', 'bin/console', 'messenger:consume', 'test_transport', '--limit=' . $count, '--time-limit=20', '--sleep=0.1', '--env=test', '-vv'],
            __DIR__ . '/../..'
        );
        $this->consumerProcess->setTimeout(60);
        $this->consumerProcess->start();
    }

    /**
     * The NAK, TERM and MAX_DELIVERIES advisories of the transport's consumer, in the order the server published them,
     * each for the given stream sequence: a NAK is MSG_NAKED, a TERM MSG_TERMINATED. The other advisories (the
     * consumer's creation, an ACK nobody asked to be told about) are left out.
     */
    #[Then('the transport\'s consumer should have published :advisories for stream sequence :sequence')]
    public function theTransportsConsumerShouldHavePublishedForStreamSequence(string $advisories, int $sequence): void
    {
        if ($this->advisoryClient === null || $this->consumerAdvisories === null) {
            throw new \RuntimeException('Nothing listened for the advisories of the consumer');
        }

        $published = [];
        try {
            $this->consumerAdvisories->setTimeout(0.5);
            while (($advisory = $this->consumerAdvisories->next()) !== null) {
                $kind = explode('.', $advisory->subject)[4] ?? '';
                if (!in_array($kind, ['MSG_NAKED', 'MSG_TERMINATED', 'MAX_DELIVERIES'], true)) {
                    continue;
                }
                $payload = json_decode($advisory->payload, true);
                $published[] = sprintf('%s of %s', $kind, json_encode(is_array($payload) ? ($payload['stream_seq'] ?? null) : null));
            }
        } finally {
            $this->advisoryClient->disconnect()->await();
            $this->advisoryClient = null;
            $this->consumerAdvisories = null;
        }

        $expected = array_map(static fn (string $kind): string => sprintf('%s of %d', trim($kind), $sequence), explode(',', $advisories));
        if ($published !== $expected) {
            throw new \RuntimeException(sprintf(
                "Expected the advisories %s, got %s.\nConsumer output: %s\nConsumer error: %s",
                json_encode($expected),
                json_encode($published),
                $this->consumerProcess?->getOutput() ?? 'N/A',
                $this->consumerProcess?->getErrorOutput() ?? 'N/A'
            ));
        }
    }

    #[Then('both handlers should have run :times time')]
    #[Then('both handlers should have run :times times')]
    public function bothHandlersShouldHaveRun(int $times): void
    {
        $runs = [];
        foreach (['first', 'second'] as $position) {
            $file = sprintf('%s/two_handlers_%s.attempt', $this->retryStateDir, $position);
            $runs[$position] = file_exists($file) ? (int) file_get_contents($file) : 0;
        }

        if ($runs !== ['first' => $times, 'second' => $times]) {
            throw new \RuntimeException(sprintf(
                "Expected each handler to run %d time(s), got %s.\nConsumer output: %s",
                $times,
                json_encode($runs),
                $this->consumerProcess?->getOutput() ?? 'N/A'
            ));
        }
    }

    /**
     * The handler that fails once succeeded on its second run, the redelivery, and the one that fails for good never
     * succeeded.
     */
    #[Then('the handler that fails once should have succeeded on its second run')]
    public function theHandlerThatFailsOnceShouldHaveSucceededOnItsSecondRun(): void
    {
        $succeeded = [];
        foreach (['first', 'second'] as $position) {
            $file = sprintf('%s/two_handlers_%s.txt', $this->testFilesDir, $position);
            if (file_exists($file)) {
                $succeeded[$position] = trim((string) file_get_contents($file));
            }
        }

        if (count($succeeded) !== 1 || reset($succeeded) !== 'Attempt: 2') {
            throw new \RuntimeException(sprintf(
                "Expected one handler to succeed, on its second run, got %s.\nConsumer output: %s",
                json_encode($succeeded),
                $this->consumerProcess?->getOutput() ?? 'N/A'
            ));
        }
    }

    /**
     * The test transport, on the main test server, with the given DSN query and Symfony's retry strategy, given as a
     * YAML mapping (`{ max_retries: 1, delay: 100, multiplier: 1, jitter: 0 }`), and no failure transport: Symfony
     * gives up on a message by rejecting it, which in symfony mode TERMs it. The failing and the test messages are
     * routed to it.
     */
    #[Given('I have a messenger transport configured with :query and the retry strategy :strategy')]
    public function iHaveAMessengerTransportConfiguredWithTheRetryStrategy(string $query, string $strategy): void
    {
        $this->writeRetryTransportConfiguration($query, $strategy, false, 'messenger.transport.native_php_serializer');
    }

    /** As above, with the failure transport on a stream of its own, which keeps a copy of what Symfony gives up on. */
    #[Given('I have a messenger transport configured with :query, the retry strategy :strategy and a failure transport')]
    public function iHaveAMessengerTransportConfiguredWithTheRetryStrategyAndAFailureTransport(string $query, string $strategy): void
    {
        $this->writeRetryTransportConfiguration($query, $strategy, true, 'messenger.transport.native_php_serializer');
    }

    private function writeRetryTransportConfiguration(string $query, string $strategy, bool $failureTransport, string $serializer, string $host = 'localhost:4222'): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n%s        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@%s/%s/%s?%s'\n                serializer: '%s'\n                retry_strategy: %s\n%s        routing:\n            'App\\Async\\FailingMessage': test_transport\n            'App\\Async\\TestMessage': test_transport\n",
            $failureTransport ? "        failure_transport: failed_transport\n" : '',
            $host,
            $this->testStreamName,
            $this->testSubject,
            $query,
            $serializer,
            $strategy,
            $failureTransport
                ? sprintf(
                    "            failed_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: '%s'\n",
                    $this->failedStreamName,
                    $this->failedSubject,
                    $serializer,
                )
                : '',
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    #[When('I send :count message that fails with a RecoverableMessageHandlingException on its first :failures runs')]
    #[When('I send :count messages that fail with a RecoverableMessageHandlingException on their first :failures runs')]
    public function iSendMessagesThatFailWithARecoverableException(int $count, int $failures): void
    {
        $this->sendFailingMessages($count, ['--recoverable-failures=' . $failures]);
    }

    /** @param list<string> $options What app:send-failing-messages takes after the count. */
    private function sendFailingMessages(int $count, array $options): void
    {
        $this->messagesSent = $count;

        $sendProcess = new Process(array_merge(['php', 'bin/console', 'app:send-failing-messages', (string) $count], $options, ['--env=test']), __DIR__ . '/../..');
        $sendProcess->setTimeout(60);
        $sendProcess->run();

        if (!$sendProcess->isSuccessful()) {
            throw new \RuntimeException(sprintf('Failed to send failing messages. Exit code: %d. Output: %s. Error: %s', $sendProcess->getExitCode(), $sendProcess->getOutput(), $sendProcess->getErrorOutput()));
        }
    }

    /** The failing message ran this many times, and the last run succeeded. */
    #[Then('the failing message should have been handled on its run :run')]
    public function theFailingMessageShouldHaveBeenHandledOnItsRun(int $run): void
    {
        $attemptFile = $this->retryStateDir . '/message_1.attempt';
        $successFile = $this->testFilesDir . '/failing_message_1.txt';
        $attempts = file_exists($attemptFile) ? (int) file_get_contents($attemptFile) : 0;
        $succeededOn = file_exists($successFile) && preg_match('/^Attempt: (\d+)$/m', (string) file_get_contents($successFile), $match) === 1 ? (int) $match[1] : null;

        if ($attempts !== $run || $succeededOn !== $run) {
            throw new \RuntimeException(sprintf(
                "Expected the failing message to run %d times and succeed on the last run; it ran %d times and succeeded on %s.\nConsumer output: %s",
                $run,
                $attempts,
                $succeededOn === null ? 'none' : 'run ' . $succeededOn,
                $this->consumerProcess?->getOutput() ?? 'N/A'
            ));
        }
    }

    /**
     * How long each retry of the failing message waited: the time from the start of each run to the start of the next,
     * as its handler recorded them, is at least each of the given delays and less than the given slack more. A run that
     * came too early shows a delay that was dropped; one that came much later one that was lost and came back only after
     * `ack_wait`.
     */
    #[Then('the retries of the failing message should have waited at least :delays ms, and less than :slack s more')]
    public function theRetriesOfTheFailingMessageShouldHaveWaitedAtLeast(string $delays, int $slack): void
    {
        preg_match_all('/\d+/', $delays, $matches);
        $expected = array_map('intval', $matches[0]);
        $runs = $this->runsOfTheFailingMessage();
        $gaps = [];
        for ($i = 1; $i < count($runs); $i++) {
            $gaps[] = (int) round(($runs[$i] - $runs[$i - 1]) * 1000);
        }

        $fits = count($gaps) === count($expected);
        foreach ($expected as $i => $delay) {
            $fits = $fits && $gaps[$i] >= $delay && $gaps[$i] < $delay + $slack * 1000;
        }
        if (!$fits) {
            throw new \RuntimeException(sprintf(
                "Expected the retries to wait at least %s ms and less than %d s more, they waited %s ms.\nConsumer output: %s",
                json_encode($expected),
                $slack,
                json_encode($gaps),
                $this->consumerProcess?->getOutput() ?? 'N/A'
            ));
        }
    }

    /** @return list<float> When each run of the failing message started, as its handler recorded it. */
    private function runsOfTheFailingMessage(): array
    {
        $file = $this->retryStateDir . '/message_1.runs';
        $lines = file_exists($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return array_map('floatval', $lines === false ? [] : $lines);
    }

    /**
     * The NAK, TERM and MAX_DELIVERIES advisories of the transport's consumer for one stream sequence, in the order the
     * server published them, whatever it published for the other messages: in copy mode the first delivery of a message
     * Symfony retried is TERMed by a worker that rejects it and acknowledged by one that acknowledges it, and the
     * scenarios pass on both.
     */
    #[Then('the transport\'s consumer should have published :advisories for stream sequence :sequence, whatever it published for the others')]
    public function theTransportsConsumerShouldHavePublishedForStreamSequenceWhateverItPublishedForTheOthers(string $advisories, int $sequence): void
    {
        if ($this->advisoryClient === null || $this->consumerAdvisories === null) {
            throw new \RuntimeException('Nothing listened for the advisories of the consumer');
        }

        $published = [];
        $forTheSequence = [];
        try {
            $this->consumerAdvisories->setTimeout(0.5);
            while (($advisory = $this->consumerAdvisories->next()) !== null) {
                $kind = explode('.', $advisory->subject)[4] ?? '';
                if (!in_array($kind, ['MSG_NAKED', 'MSG_TERMINATED', 'MAX_DELIVERIES'], true)) {
                    continue;
                }
                $payload = json_decode($advisory->payload, true);
                $streamSequence = is_array($payload) ? ($payload['stream_seq'] ?? null) : null;
                $published[] = sprintf('%s of %s', $kind, json_encode($streamSequence));
                if ($streamSequence === $sequence) {
                    $forTheSequence[] = $kind;
                }
            }
        } finally {
            $this->advisoryClient->disconnect()->await();
            $this->advisoryClient = null;
            $this->consumerAdvisories = null;
        }

        $expected = $advisories === '' ? [] : array_map('trim', explode(',', $advisories));
        if ($forTheSequence !== $expected) {
            throw new \RuntimeException(sprintf(
                "Expected the advisories %s for stream sequence %d, got %s; all of them: %s.\nConsumer output: %s\nConsumer error: %s",
                json_encode($expected),
                $sequence,
                json_encode($forTheSequence),
                json_encode($published),
                $this->consumerProcess?->getOutput() ?? 'N/A',
                $this->consumerProcess?->getErrorOutput() ?? 'N/A'
            ));
        }
    }

    /** With scheduled_messages a retry copy waits for its delay, so the transport has nothing to warn about. */
    #[Then('the consumer should not have warned that Symfony\'s retry was published without its delay')]
    public function theConsumerShouldNotHaveWarnedThatSymfonysRetryWasPublishedWithoutItsDelay(): void
    {
        if (!$this->consumerProcess) {
            throw new \RuntimeException('Consumer process not started');
        }

        $output = $this->consumerProcess->getOutput() . $this->consumerProcess->getErrorOutput();
        if (str_contains($output, 'without its delay of')) {
            throw new \RuntimeException("Expected no warning that a retry lost its delay.\nConsumer output: " . $output);
        }
    }

    /** As the copy-mode steps, with the igbinary serializer on both transports, the one the README recommends. */
    #[Given('I have a messenger transport configured with :query, the retry strategy :strategy and a failure transport, both with the igbinary serializer')]
    public function iHaveAMessengerTransportConfiguredWithTheRetryStrategyAndAFailureTransportWithTheIgbinarySerializer(string $query, string $strategy): void
    {
        $this->writeRetryTransportConfiguration($query, $strategy, true, self::IGBINARY_SERIALIZER);
    }

    /**
     * A consumer that stops after the given number of deliveries, or after the given time when fewer come: for a
     * scenario where a retry must not come within that time.
     */
    #[When('I start a messenger consumer that stops after :count delivery or :seconds seconds')]
    #[When('I start a messenger consumer that stops after :count deliveries or :seconds seconds')]
    public function iStartAMessengerConsumerThatStopsAfterDeliveriesOrSeconds(int $count, int $seconds): void
    {
        $this->consumerProcess = new Process(
            ['php', 'bin/console', 'messenger:consume', 'test_transport', '--limit=' . $count, '--time-limit=' . $seconds, '--sleep=0.1', '--env=test', '-vv'],
            __DIR__ . '/../..'
        );
        $this->consumerProcess->setTimeout($seconds + 40);
        $this->consumerProcess->start();
    }

    /** The handler ends the worker's process on the message's first run: the delivery is never settled. */
    #[When('I send :count always-failing message that crashes the worker on its first run')]
    #[When('I send :count always-failing messages that crash the worker on their first run')]
    public function iSendAlwaysFailingMessagesThatCrashTheWorkerOnTheirFirstRun(int $count): void
    {
        $this->sendFailingMessages($count, ['--crash-on-first-run']);
    }

    /**
     * How many deliveries of the transport's consumer wait for an acknowledgement: a NAK retry that waits for its delay
     * is one, and so is a delivery nobody settled yet.
     */
    #[Then('the transport\'s consumer should have :count delivery waiting for an acknowledgement')]
    #[Then('the transport\'s consumer should have :count deliveries waiting for an acknowledgement')]
    public function theTransportsConsumerShouldHaveDeliveriesWaitingForAnAcknowledgement(int $count): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            $info = $client->jetStream()->getConsumer($this->testStreamName, 'client')->await()->raw;
        } finally {
            $client->disconnect()->await();
        }

        if (($info['num_ack_pending'] ?? null) !== $count) {
            throw new \RuntimeException(sprintf(
                "Expected %d delivery(ies) waiting for an acknowledgement, got %s (pending %s, redelivered %s).\nConsumer output: %s",
                $count,
                json_encode($info['num_ack_pending'] ?? null),
                json_encode($info['num_pending'] ?? null),
                json_encode($info['num_redelivered'] ?? null),
                $this->consumerProcess?->getOutput() ?? 'N/A'
            ));
        }
    }

    /**
     * Gives the transport's durable consumer a backoff behind the transport's back, as the setup of another
     * configuration without retry_via=nak does, after "the NATS stream is set up" wrote it without one: the builder
     * refuses backoff with retry_via=nak. max_deliver 6 leaves room for it, as NATS asks, and for the scenario's runs.
     */
    #[Given('the transport\'s consumer has the backoff :backoff seconds, which the options do not say')]
    public function theTransportsConsumerHasTheBackoffWhichTheOptionsDoNotSay(string $backoff): void
    {
        preg_match_all('/\d+/', $backoff, $matches);
        $backoffMs = array_map(static fn (string $seconds): int => (int) $seconds * 1000, $matches[0]);

        $client = $this->createAppropriateNatsClient();
        try {
            $jetStream = $client->jetStream();
            $jetStream->addConsumer($this->testStreamName, ConsumerConfiguration::create()
                ->durable('client')
                ->filterSubject($this->testSubject)
                ->ackPolicy(AckPolicy::Explicit)
                ->deliverPolicy(DeliverPolicy::All)
                ->maxDeliver(6)
                ->backoff($backoffMs))->await();

            $config = $jetStream->getConsumer($this->testStreamName, 'client')->await()->raw['config'] ?? [];
            $expected = array_map(static fn (int $ms): int => $ms * 1_000_000, $backoffMs);
            if (!is_array($config) || ($config['backoff'] ?? null) !== $expected) {
                throw new \RuntimeException(sprintf('The consumer did not take the backoff %s: %s', json_encode($backoffMs), json_encode($config)));
            }
        } finally {
            $client->disconnect()->await();
        }
    }

    /**
     * With retry_via=nak the retry of the last delivery the consumer's max_deliver allows goes out as a copy, at once
     * without scheduled_messages; the transport logs that once per consumer process, with the delay the copy lost.
     */
    #[Then('the consumer should have warned once that the retry of the consumer\'s last delivery was published as a copy without its delay')]
    public function theConsumerShouldHaveWarnedOnceThatTheRetryOfTheConsumersLastDeliveryWasPublishedAsACopy(): void
    {
        $this->assertConsumerLoggedOnce(sprintf(
            'retry_via=nak on stream "%s", subject "%s": the retry of the last delivery the consumer allows was published as a copy at once, without its delay of',
            $this->testStreamName,
            $this->testSubject,
        ));
    }

    /**
     * What the stream holds of a message NATS stopped at max_deliver, once later messages were acknowledged and the main
     * test server, a standalone one, restarted: the measured table of docs/symfony_retry_via.md. A work-queue stream on
     * one server keeps it on every version measured (2.10.29 to 2.15.2); an interest stream deletes it at the restart
     * before 2.12.9 and on 2.14.0, and keeps it from 2.12.9 and 2.14.1 on. The later messages were acknowledged, so
     * neither stream holds them. The server's version is read here, from the connection.
     */
    #[Then('the NATS stream should hold the message stopped at max_deliver exactly when the server keeps it on a :retention stream')]
    public function theNatsStreamShouldHoldTheMessageStoppedAtMaxDeliverExactlyWhenTheServerKeepsIt(string $retention): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            $version = (string) $client->serverInfo()?->version;
        } finally {
            $client->disconnect()->await();
        }

        $release = preg_replace('/^v?(\d+\.\d+\.\d+).*$/', '$1', $version) ?? '';
        $kept = match ($retention) {
            'workqueue' => true,
            'interest' => !(version_compare($release, '2.12.9', '<') || (version_compare($release, '2.14.0', '>=') && version_compare($release, '2.14.1', '<'))),
            default => throw new \InvalidArgumentException(sprintf('No measured rule for a %s stream', $retention)),
        };

        // The server deletes the message when it recovers the stream; give it a moment, and longer to delete it.
        $expected = $kept ? 1 : 0;
        $deadline = microtime(true) + ($kept ? 2.0 : 10.0);
        do {
            usleep(250000);
            $client = $this->createAppropriateNatsClient();
            try {
                $state = $client->jetStream()->getStream($this->testStreamName)->await()->raw['state'] ?? [];
            } finally {
                $client->disconnect()->await();
            }
            $held = is_array($state) ? (int) ($state['messages'] ?? 0) : 0;
        } while (($kept || $held !== $expected) && microtime(true) < $deadline);

        if ($held !== $expected) {
            throw new \RuntimeException(sprintf(
                'Expected a %s stream on NATS %s to %s the message stopped at max_deliver (%d message), it holds %d',
                $retention,
                $version,
                $kept ? 'keep' : 'delete',
                $expected,
                $held,
            ));
        }
    }

    /** The servers of the test cluster ("east", tests/nats/nats-cluster*.conf), by container, and their client ports. */
    private const CLUSTER = ['nats_cluster_1' => 4226, 'nats_cluster_2' => 4227, 'nats_cluster_3' => 4228];

    /** The server of the test cluster the transport connects to, while a scenario runs on the cluster. */
    private ?string $clusterServer = null;

    /** The server of the test cluster a scenario stopped, which {@see restoreTheTestCluster()} starts again. */
    private ?string $stoppedClusterServer = null;

    /** @var array{query: string, strategy: string}|null The cluster transport's options, to write it again for another server. */
    private ?array $clusterTransport = null;

    /** When the test released the failing message's held first run, which then failed. */
    private ?float $heldRunReleasedAt = null;

    /**
     * Waits until each server of the test cluster takes part in placing a stream with three replicas, as after a
     * scenario or an example that stopped one of them.
     */
    #[Given('the test cluster is running')]
    public function theTestClusterIsRunning(): void
    {
        $this->shouldNatsBeRunning = true;
        $this->waitUntilTheTestClusterPlacesThreeReplicas();
    }

    /**
     * The test transport on the test cluster, through its first server, with the given DSN query and retry strategy, no
     * failure transport, and the failing and the test messages routed to it.
     */
    #[Given('I have a messenger transport on the test cluster configured with :query and the retry strategy :strategy')]
    public function iHaveAMessengerTransportOnTheTestClusterConfiguredWithTheRetryStrategy(string $query, string $strategy): void
    {
        $this->clusterServer = array_key_first(self::CLUSTER);
        $this->clusterTransport = ['query' => $query, 'strategy' => $strategy];
        $this->writeRetryTransportConfiguration($query, $strategy, false, 'messenger.transport.native_php_serializer', '127.0.0.1:' . self::CLUSTER[$this->clusterServer]);
    }

    /** Points the transport at the server that leads its stream, which a scenario then stops: the hardest case. */
    #[Given('the transport connects to the server that leads its stream')]
    public function theTransportConnectsToTheServerThatLeadsItsStream(): void
    {
        if ($this->clusterTransport === null) {
            throw new \RuntimeException('No transport on the test cluster');
        }

        $client = $this->createNatsClusterClient();
        try {
            $info = $client->jetStream()->getStream($this->testStreamName)->await()->raw;
        } finally {
            $client->disconnect()->await();
        }

        $leader = is_array($info['cluster'] ?? null) ? ($info['cluster']['leader'] ?? null) : null;
        if (!is_string($leader) || !isset(self::CLUSTER[$leader])) {
            throw new \RuntimeException('The stream has no leader on the test cluster: ' . json_encode($info['cluster'] ?? null));
        }

        $this->clusterServer = $leader;
        $this->writeRetryTransportConfiguration($this->clusterTransport['query'], $this->clusterTransport['strategy'], false, 'messenger.transport.native_php_serializer', '127.0.0.1:' . self::CLUSTER[$leader]);
    }

    #[When('I send :count retryable failing message whose first run is held')]
    #[When('I send :count retryable failing messages whose first run is held')]
    public function iSendRetryableFailingMessagesWhoseFirstRunIsHeld(int $count): void
    {
        $this->sendFailingMessages($count, ['--retryable', '--hold-first-run']);
    }

    /**
     * Once the handler holds the message's first run, stops the server the consumer is connected to with `docker stop`,
     * as a deploy or a rolling restart does, and then releases the run, which fails. The server closes the connection on
     * its way out, and the client, which reads the socket only while an operation waits for a reply, has not read that
     * close when the handler returns.
     */
    #[When('the server the consumer is connected to stops while the handler holds the message\'s first run')]
    public function theServerTheConsumerIsConnectedToStopsWhileTheHandlerHoldsTheMessagesFirstRun(): void
    {
        if ($this->clusterServer === null) {
            throw new \RuntimeException('No transport on the test cluster');
        }

        $deadline = microtime(true) + 30;
        while (!file_exists($this->retryStateDir . '/message_1.held')) {
            if (microtime(true) > $deadline || !$this->consumerProcess?->isRunning()) {
                throw new \RuntimeException(sprintf("The handler did not hold the message's first run.\nConsumer output: %s\nConsumer error: %s", $this->consumerProcess?->getOutput() ?? 'N/A', $this->consumerProcess?->getErrorOutput() ?? 'N/A'));
            }
            usleep(50000);
        }

        $server = $this->clusterServer;
        $this->stoppedClusterServer = $server;
        $stop = new Process(['docker', 'stop', $server]);
        $stop->setTimeout(60);
        $stop->run();
        if (!$stop->isSuccessful()) {
            throw new \RuntimeException(sprintf('docker stop %s failed: %s', $server, $stop->getErrorOutput()));
        }

        touch($this->retryStateDir . '/message_1.release');
        $this->heldRunReleasedAt = microtime(true);
    }

    /**
     * How long after the release of its held first run, which then failed, the failing message ran again: its retry
     * reached the cluster through another server rather than coming back after ack_wait.
     */
    #[Then('the failing message should have run again at least :ms ms and less than :seconds s after its held run failed')]
    public function theFailingMessageShouldHaveRunAgainAfterItsHeldRunFailed(int $ms, int $seconds): void
    {
        $runs = $this->runsOfTheFailingMessage();
        if ($this->heldRunReleasedAt === null || count($runs) < 2) {
            throw new \RuntimeException(sprintf("Expected a second run after the held one, got %d run(s).\nConsumer output: %s\nConsumer error: %s", count($runs), $this->consumerProcess?->getOutput() ?? 'N/A', $this->consumerProcess?->getErrorOutput() ?? 'N/A'));
        }

        $waited = (int) round(($runs[1] - $this->heldRunReleasedAt) * 1000);
        if ($waited < $ms || $waited >= $seconds * 1000) {
            throw new \RuntimeException(sprintf("Expected the second run at least %d ms and less than %d s after the held run failed, it came %d ms after.\nConsumer error: %s", $ms, $seconds, $waited, $this->consumerProcess?->getErrorOutput() ?? 'N/A'));
        }
    }

    /** The transport's consumer has delivered everything and waits for no acknowledgement. */
    #[Then('the transport\'s consumer should have nothing left to deliver or to wait for')]
    public function theTransportsConsumerShouldHaveNothingLeftToDeliverOrToWaitFor(): void
    {
        $client = $this->createAppropriateNatsClient();
        try {
            $info = $client->jetStream()->getConsumer($this->testStreamName, 'client')->await()->raw;
        } finally {
            $client->disconnect()->await();
        }

        $state = ['ack pending' => $info['num_ack_pending'] ?? null, 'pending' => $info['num_pending'] ?? null];
        if ($state !== ['ack pending' => 0, 'pending' => 0]) {
            throw new \RuntimeException('Expected nothing left, got ' . json_encode($state));
        }
    }

    /**
     * Starts the server of the test cluster a scenario stopped and waits until the cluster places three replicas again,
     * so that the next scenario and the examples find the cluster as it was; deletes the scenario's stream there.
     */
    #[AfterScenario]
    public function restoreTheTestCluster(): void
    {
        if ($this->clusterServer === null && $this->stoppedClusterServer === null) {
            return;
        }

        try {
            if ($this->stoppedClusterServer !== null) {
                (new Process(['docker', 'start', $this->stoppedClusterServer]))->setTimeout(60)->run();
            }
            $client = $this->createNatsClusterClient();
            try {
                $client->jetStream()->deleteStream($this->testStreamName)->await();
            } catch (\Throwable) {
                // Gone already, with the cleanup above.
            } finally {
                $client->disconnect()->await();
            }
            $this->stoppedClusterServer = null;
            $this->waitUntilTheTestClusterPlacesThreeReplicas();
        } finally {
            $this->clusterServer = null;
            $this->stoppedClusterServer = null;
            $this->clusterTransport = null;
            $this->heldRunReleasedAt = null;
        }
    }

    /** A client on a server of the test cluster that is running: the transport's own, unless a scenario stopped it. */
    private function createNatsClusterClient(): NatsClient
    {
        $servers = array_keys(self::CLUSTER);
        if ($this->clusterServer !== null && $this->clusterServer !== $this->stoppedClusterServer) {
            array_unshift($servers, $this->clusterServer);
        }

        $failure = null;
        foreach (array_unique($servers) as $server) {
            if ($server === $this->stoppedClusterServer) {
                continue;
            }
            $client = new NatsClient(new NatsOptions(
                servers: ['nats://127.0.0.1:' . self::CLUSTER[$server]],
                username: 'admin',
                password: 'password',
                connectTimeoutMs: 5000,
            ));
            try {
                $client->connect()->await();

                return $client;
            } catch (\Throwable $e) {
                $failure = $e;
            }
        }

        throw new \RuntimeException('No server of the test cluster answers: ' . $failure?->getMessage());
    }

    private function waitUntilTheTestClusterPlacesThreeReplicas(): void
    {
        $probe = 'cluster_probe';
        $deadline = microtime(true) + 60;
        while (true) {
            try {
                $client = $this->createNatsClusterClient();
                try {
                    $jetStream = $client->jetStream();
                    $jetStream->addStream((new StreamConfiguration($probe))->subjects($probe . '.messages')->replicas(3))->await();
                    $jetStream->deleteStream($probe)->await();
                } finally {
                    $client->disconnect()->await();
                }

                return;
            } catch (\Throwable $e) {
                if (microtime(true) > $deadline) {
                    throw new \RuntimeException('The test cluster did not place a stream with three replicas within 60 s: ' . $e->getMessage());
                }
                usleep(500000);
            }
        }
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Listing (#217): Symfony's messenger:failed:* commands and messenger:show on a NATS transport, which reads its
    // messages by their stream sequence (ListableReceiverInterface).
    // -----------------------------------------------------------------------------------------------------------------

    /**
     * The transports of "I have a messenger transport with failure transport configured", with retry_via: nak on the
     * failure transport, which retries a message that fails there with Symfony's default strategy (3 retries). A message
     * `messenger:failed:retry` reads by its id is no delivery, so no NAK can carry its retry: the transport has to publish
     * the copy before the original is deleted.
     */
    #[Given('I have a messenger transport with failure transport configured, whose failure transport retries with retry_via nak')]
    public function iHaveAMessengerTransportWithAFailureTransportThatRetriesWithNak(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        failure_transport: failed_transport\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: 'messenger.transport.native_php_serializer'\n                retry_strategy:\n                    max_retries: 1\n                    delay: 100\n                    multiplier: 1\n            failed_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&retry_via=nak'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\FailingMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $this->failedStreamName,
            $this->failedSubject,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * The transports of "I have a messenger transport with failure transport configured", with deduplicate: true on the
     * transport: every message gets a DeduplicationIdStamp on its first send, which its retry and its failure copy keep.
     * The copy a skip or a redispatch of `messenger:failed:retry` sends had the Nats-Msg-Id of a message the stream
     * still held, so JetStream dropped it and the delete of the original lost the message (#230).
     */
    #[Given('I have a messenger transport with failure transport configured, whose transport deduplicates')]
    public function iHaveAMessengerTransportWithAFailureTransportWhoseTransportDeduplicates(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        failure_transport: failed_transport\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&deduplicate=true'\n                serializer: 'messenger.transport.native_php_serializer'\n                retry_strategy:\n                    max_retries: 1\n                    delay: 100\n                    multiplier: 1\n            failed_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\FailingMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $this->failedStreamName,
            $this->failedSubject,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * `messenger:failed:retry <id>` in an interactive session, answering "skip": Symfony's failure listener sends the
     * message back to the failure transport, and the command deletes the one it read.
     */
    #[When('I skip the failed message :id')]
    public function iSkipTheFailedMessage(string $id): void
    {
        $this->listingCommand = new Process(['php', 'bin/console', 'messenger:failed:retry', $id, '--env=test'], __DIR__ . '/../..');
        $this->listingCommand->setInput("skip\n");
        $this->listingCommand->setTimeout(60);
        $this->listingCommand->run();
        $this->assertTheListingCommandSucceeded();
        if (!str_contains($this->listingCommand->getOutput() . $this->listingCommand->getErrorOutput(), 'Please select an action')) {
            throw new \RuntimeException("Expected messenger:failed:retry to ask what to do with the message.\nOutput: " . $this->listingCommand->getOutput());
        }
    }

    /**
     * `messenger:failed:retry <id> --redispatch --force`: from Symfony Messenger 8.2 on, the message goes through the bus
     * to the transport it is routed to, and the one the command read is deleted. Before 8.2 the option does not exist;
     * the step after this one checks either.
     */
    #[When('I redispatch the failed message :id')]
    public function iRedispatchTheFailedMessage(string $id): void
    {
        $this->runListingCommand(['messenger:failed:retry', $id, '--redispatch', '--force', '--no-interaction']);
    }

    /**
     * From Symfony Messenger 8.2 on (FailedMessageRepository came with it): the redispatch succeeded, the NATS stream
     * holds $count messages, the copy included, and the failure stream none. Before 8.2: messenger:failed:retry refused
     * the option, and the failure stream still holds the message.
     */
    #[Then('the failed message should have been redispatched to the NATS stream, which then holds :count messages, from Symfony Messenger 8.2 on')]
    public function theFailedMessageShouldHaveBeenRedispatchedToTheNatsStream(int $count): void
    {
        if (!class_exists(\Symfony\Component\Messenger\Failure\FailedMessageRepository::class)) {
            $output = ($this->listingCommand?->getOutput() ?? '') . ($this->listingCommand?->getErrorOutput() ?? '');
            if ($this->listingCommand === null || $this->listingCommand->isSuccessful() || !str_contains($output, 'The "--redispatch" option does not exist.')) {
                throw new \RuntimeException("Expected messenger:failed:retry without --redispatch before Symfony Messenger 8.2.\nOutput: " . $output);
            }

            $this->theFailureStreamShouldHoldMessages(1);

            return;
        }

        $this->assertTheListingCommandSucceeded();
        $this->theNatsStreamShouldHoldExactlyMessages($count);
        $this->theFailureStreamShouldHoldMessages(0);
    }

    /**
     * The transports of "I have a messenger transport with failure transport configured, whose transport deduplicates",
     * with App\Serializer\ClassNotDeployedSerializer on the transport: a process started with its environment variable
     * set cannot decode the transport's messages, as a worker of a release without the message's class (#232).
     */
    #[Given('I have a messenger transport with failure transport configured, whose transport deduplicates and whose worker may lack the message class')]
    public function iHaveAMessengerTransportWithAFailureTransportWhoseTransportDeduplicatesAndWhoseWorkerMayLackTheMessageClass(): void
    {
        $configContent = sprintf(
            "framework:\n    messenger:\n        failure_transport: failed_transport\n        transports:\n            test_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900&deduplicate=true'\n                serializer: 'App\\Serializer\\ClassNotDeployedSerializer'\n                retry_strategy:\n                    max_retries: 1\n                    delay: 100\n                    multiplier: 1\n            failed_transport:\n                dsn: 'nats-jetstream://admin:password@localhost:4222/%s/%s?stream_max_age=900'\n                serializer: 'messenger.transport.native_php_serializer'\n        routing:\n            'App\\Async\\FailingMessage': test_transport\n",
            $this->testStreamName,
            $this->testSubject,
            $this->failedStreamName,
            $this->failedSubject,
        );

        file_put_contents(__DIR__ . '/../../config/packages/test_messenger.yaml', $configContent);
        $this->resetSymfonyCache();
    }

    /**
     * A consumer that lacks the message class, App\Serializer\ClassNotDeployedSerializer's environment variable set,
     * and stops after the given number of deliveries, or after 20 s when fewer come.
     */
    #[When('I start a messenger consumer that lacks the message class and stops after :count delivery')]
    #[When('I start a messenger consumer that lacks the message class and stops after :count deliveries')]
    public function iStartAMessengerConsumerThatLacksTheMessageClassAndStopsAfterDeliveries(int $count): void
    {
        $this->consumerProcess = new Process(
            ['php', 'bin/console', 'messenger:consume', 'test_transport', '--limit=' . $count, '--time-limit=20', '--sleep=0.1', '--env=test', '-vv'],
            __DIR__ . '/../..',
            [\App\Serializer\ClassNotDeployedSerializer::ENV => '1'],
        );
        $this->consumerProcess->setTimeout(60);
        $this->consumerProcess->start();
    }

    /**
     * From Symfony Messenger 8.1 on the transport delivers a message it cannot decode as the decoding failure, which
     * Symfony fails as unrecoverable, so the failure stream holds it and the NATS stream the first send alone. Before
     * 8.1 the transport TERMs it and the worker stops on the decode error: the failure stream holds nothing.
     */
    #[Then('the failure stream should hold the decoding failure of the message from Symfony Messenger 8.1 on, and the NATS stream the first send')]
    public function theFailureStreamShouldHoldTheDecodingFailureOfTheMessageFromSymfonyMessenger81On(): void
    {
        $this->theFailureStreamShouldHoldMessages($this->messengerWrapsTheSerializersExceptionAsADecodingFailure() ? 1 : 0);
        $this->theNatsStreamShouldHoldExactlyMessages(1);
    }

    /**
     * From Symfony Messenger 8.2 on: the redispatch of the decoding failure decoded the message in a process that has
     * its class and stored it on the NATS stream, which then holds $count messages, the copy included, and the failure
     * stream none. The copy had the Nats-Msg-Id of the first send, which the stream still held: JetStream dropped it,
     * and the delete of the original lost the message (#232). Before 8.2: messenger:failed:retry refused the option,
     * and both streams hold what they held.
     */
    #[Then('the message the worker could not decode should have been redispatched to the NATS stream, which then holds :count messages, from Symfony Messenger 8.2 on')]
    public function theMessageTheWorkerCouldNotDecodeShouldHaveBeenRedispatchedToTheNatsStream(int $count): void
    {
        if (!class_exists(\Symfony\Component\Messenger\Failure\FailedMessageRepository::class)) {
            $output = ($this->listingCommand?->getOutput() ?? '') . ($this->listingCommand?->getErrorOutput() ?? '');
            if ($this->listingCommand === null || $this->listingCommand->isSuccessful() || !str_contains($output, 'The "--redispatch" option does not exist.')) {
                throw new \RuntimeException("Expected messenger:failed:retry without --redispatch before Symfony Messenger 8.2.\nOutput: " . $output);
            }

            $this->theFailureStreamShouldHoldTheDecodingFailureOfTheMessageFromSymfonyMessenger81On();

            return;
        }

        $this->assertTheListingCommandSucceeded();
        $this->theNatsStreamShouldHoldExactlyMessages($count);
        $this->theFailureStreamShouldHoldMessages(0);
    }

    #[When('I list the failed messages')]
    public function iListTheFailedMessages(): void
    {
        $this->runListingCommand(['messenger:failed:show', '--no-interaction']);
    }

    /**
     * The table `messenger:failed:show` printed: a row for each expected id, holding a FailingMessage and its error, and
     * no other row.
     */
    #[Then('the failed messages listed should be:')]
    public function theFailedMessagesListedShouldBe(TableNode $expected): void
    {
        $output = $this->outputOfTheListingCommand();
        $rows = $expected->getHash();
        $listed = preg_match_all('/^\s*\d+\s+App\\\\Async\\\\FailingMessage\s/m', $output);
        if ($listed !== count($rows)) {
            throw new \RuntimeException(sprintf("Expected %d failed message(s) listed, found %d.\nOutput: %s", count($rows), $listed, $output));
        }

        foreach ($rows as $row) {
            $pattern = sprintf('/^\s*%s\s+App\\\\Async\\\\FailingMessage\s.*%s\s*$/m', preg_quote($row['id'], '/'), preg_quote($row['error'], '/'));
            if (preg_match($pattern, $output) !== 1) {
                throw new \RuntimeException(sprintf("Expected the failed message %s listed with the error \"%s\".\nOutput: %s", $row['id'], $row['error'], $output));
            }
        }
    }

    #[When('I show the failed message :id')]
    public function iShowTheFailedMessage(string $id): void
    {
        $this->runListingCommand(['messenger:failed:show', $id, '--no-interaction']);
    }

    #[Then('the failed message shown should have failed with :class saying :error')]
    public function theFailedMessageShownShouldHaveFailedWith(string $class, string $error): void
    {
        $output = $this->outputOfTheListingCommand();
        foreach (['App\\Async\\FailingMessage', $class, $error] as $expected) {
            if (!str_contains($output, $expected)) {
                throw new \RuntimeException(sprintf("Expected the failed message shown with \"%s\".\nOutput: %s", $expected, $output));
            }
        }
    }

    /**
     * As a fix deployed before the failed messages are retried: the handler of FailingMessage succeeds for this message
     * from now on.
     */
    #[When('the failing message :id is fixed')]
    public function theFailingMessageIsFixed(int $id): void
    {
        if (!is_dir($this->retryStateDir)) {
            mkdir($this->retryStateDir, 0755, true);
        }
        touch(sprintf('%s/message_%d.fixed', $this->retryStateDir, $id));
    }

    #[When('I retry the failed message :id')]
    public function iRetryTheFailedMessage(string $id): void
    {
        $this->runListingCommand(['messenger:failed:retry', $id, '--force', '--no-interaction']);
        $this->assertTheListingCommandSucceeded();
    }

    /**
     * `messenger:failed:retry --force` without ids, which runs only in an interactive session: for a listable receiver
     * Symfony lists one message, handles it, and lists again until nothing is left. The process's time limit bounds a run
     * that never ends, as one did while ack() and reject() took a listed message for a delivery (#217).
     */
    #[When('I retry every failed message')]
    public function iRetryEveryFailedMessage(): void
    {
        $this->runListingCommand(['messenger:failed:retry', '--force']);
        $this->assertTheListingCommandSucceeded();
    }

    #[When('I remove the failed message :id')]
    public function iRemoveTheFailedMessage(string $id): void
    {
        $this->runListingCommand(['messenger:failed:remove', $id, '--force', '--no-interaction']);
        $this->assertTheListingCommandSucceeded();
    }

    #[Then('the failing message :id should have been handled on attempt :attempt')]
    public function theFailingMessageShouldHaveBeenHandledOnAttempt(int $id, int $attempt): void
    {
        $successFile = sprintf('%s/failing_message_%d.txt', $this->testFilesDir, $id);
        $content = file_exists($successFile) ? (string) file_get_contents($successFile) : '';
        if (!str_contains($content, 'Attempt: ' . $attempt . "\n")) {
            throw new \RuntimeException(sprintf(
                "Expected the failing message %d handled on attempt %d, the marker says: %s\nCommand output: %s",
                $id,
                $attempt,
                $content === '' ? '(no marker)' : $content,
                $this->listingCommand?->getOutput() ?? 'N/A',
            ));
        }
    }

    #[When('I show the pending messages of the transport')]
    public function iShowThePendingMessagesOfTheTransport(): void
    {
        $this->runListingCommand(['messenger:show', 'test_transport', '--no-interaction']);
    }

    #[When('I show the pending message :id of the transport')]
    public function iShowThePendingMessageOfTheTransport(string $id): void
    {
        $this->runListingCommand(['messenger:show', 'test_transport', $id, '--no-interaction', '-vv']);
    }

    /**
     * `messenger:show` came with Symfony Messenger 8.2. On an earlier release the command does not exist, which is what
     * the step checks there.
     *
     * @param string $ids The stream sequences, such as "1, 2, 3"
     */
    #[Then('the pending messages shown should be the test messages :ids from Symfony Messenger 8.2 on')]
    public function thePendingMessagesShownShouldBeTheTestMessages(string $ids): void
    {
        if (!$this->messengerHasTheShowCommand()) {
            $this->assertTheShowCommandIsMissing();

            return;
        }

        $output = $this->outputOfTheListingCommand();
        $expected = array_map('trim', explode(',', $ids));
        preg_match_all('/^\s*(\d+)\s+App\\\\Async\\\\TestMessage\s*$/m', $output, $matches);
        if ($matches[1] !== $expected) {
            throw new \RuntimeException(sprintf("Expected the pending messages %s listed, found [%s].\nOutput: %s", $ids, implode(', ', $matches[1]), $output));
        }
    }

    #[Then('the pending message shown should be :content from Symfony Messenger 8.2 on')]
    public function thePendingMessageShownShouldBe(string $content): void
    {
        if (!$this->messengerHasTheShowCommand()) {
            $this->assertTheShowCommandIsMissing();

            return;
        }

        $output = $this->outputOfTheListingCommand();
        if (!str_contains($output, 'App\\Async\\TestMessage') || !str_contains($output, $content)) {
            throw new \RuntimeException(sprintf("Expected the message \"%s\" shown.\nOutput: %s", $content, $output));
        }
    }

    /**
     * Listing changes nothing about the consumer: no delivery, and every message still pending.
     */
    #[Then('the transport\'s consumer should still have :count messages pending, none delivered')]
    public function theTransportsConsumerShouldStillHaveMessagesPendingNoneDelivered(int $count): void
    {
        $client = $this->createNatsClient();
        try {
            $info = $client->jetStream()->getConsumer($this->testStreamName, 'client')->await();
        } finally {
            $client->disconnect()->await();
        }

        $delivered = is_array($info->raw['delivered'] ?? null) ? $info->raw['delivered'] : [];
        $state = [
            'pending' => $info->raw['num_pending'] ?? null,
            'ack pending' => $info->raw['num_ack_pending'] ?? null,
            'delivered up to' => $delivered['stream_seq'] ?? null,
        ];
        $expected = ['pending' => $count, 'ack pending' => 0, 'delivered up to' => 0];
        if ($state !== $expected) {
            throw new \RuntimeException('Expected the consumer untouched by the listing, got ' . json_encode($state));
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function runListingCommand(array $arguments): void
    {
        $this->listingCommand = new Process(['php', 'bin/console', ...$arguments, '--env=test'], __DIR__ . '/../..');
        $this->listingCommand->setTimeout(60);
        $this->listingCommand->run();
    }

    private function outputOfTheListingCommand(): string
    {
        $this->assertTheListingCommandSucceeded();

        return $this->listingCommand?->getOutput() ?? '';
    }

    private function assertTheListingCommandSucceeded(): void
    {
        if ($this->listingCommand === null || !$this->listingCommand->isSuccessful()) {
            throw new \RuntimeException(sprintf(
                "The console command failed. Exit code: %s.\nOutput: %s\nError output: %s",
                var_export($this->listingCommand?->getExitCode(), true),
                $this->listingCommand?->getOutput() ?? 'N/A',
                $this->listingCommand?->getErrorOutput() ?? 'N/A',
            ));
        }
    }

    private function messengerHasTheShowCommand(): bool
    {
        return class_exists(\Symfony\Component\Messenger\Command\ShowMessagesCommand::class);
    }

    private function assertTheShowCommandIsMissing(): void
    {
        $output = ($this->listingCommand?->getOutput() ?? '') . ($this->listingCommand?->getErrorOutput() ?? '');
        if ($this->listingCommand === null || $this->listingCommand->isSuccessful() || !str_contains($output, '"messenger:show" is not defined')) {
            throw new \RuntimeException("Expected no messenger:show command before Symfony Messenger 8.2.\nOutput: " . $output);
        }
    }
}
