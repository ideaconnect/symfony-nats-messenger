<?php

/**
 * Shared setup for the examples: the autoloader, the server they run against, a message class, and a way to
 * remove the stream an example created. Not an example itself (the runner skips files starting with "_").
 *
 * The examples use the transport directly, outside a Symfony application, so that each one shows a single
 * behaviour end to end. In an application the same DSN and options go under framework.messenger.transports.
 *
 * NATS_DSN points them at a server, as "nats-jetstream://[user:password@]host:port". The default is the test
 * server `composer nats:start` runs.
 *
 * The examples that need a JetStream cluster run against the test cluster `composer nats:start` runs as well
 * (EXAMPLE_CLUSTER below), whatever NATS_DSN says, and the ones that take a server away stop and start its test
 * container with docker. Without the cluster or docker they print SKIP. The login examples need a server that knows
 * the credentials they show, so they too run against their own test server, and print SKIP without it.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use IDCT\NATS\JetStream\Configuration\StreamConfiguration;
use IDCT\NATS\JetStream\JetStreamContext;
use IDCT\NatsMessenger\NatsTransport;
use IDCT\NatsMessenger\Options\NatsTransportConfigurationBuilder;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

final class ExampleMessage
{
    public function __construct(public readonly string $text)
    {
    }
}

/**
 * The DSN of a transport on its own stream, so that examples do not see each other's messages.
 */
function exampleDsn(string $stream, string $query = ''): string
{
    $server = rtrim(getenv('NATS_DSN') ?: 'nats-jetstream://admin:password@127.0.0.1:4222', '/');

    return sprintf('%s/%s/%s.messages%s', $server, $stream, $stream, $query === '' ? '' : '?' . $query);
}

/**
 * A unique stream name for one run of an example.
 */
function exampleStream(string $example): string
{
    return 'ex_' . $example . '_' . bin2hex(random_bytes(3));
}

/**
 * When the example has to have ended, as a Unix time: EXAMPLE_DEADLINE, which the runner (scripts/run-examples.sh)
 * sets to 10 s before it stops the example, or null when the example runs on its own. waitUntil() gives up by then.
 */
function exampleDeadline(): ?float
{
    $deadline = getenv('EXAMPLE_DEADLINE');

    return is_string($deadline) && is_numeric($deadline) ? (float) $deadline : null;
}

/**
 * The time $seconds from now, as microtime(true), or the example's deadline when that comes first.
 */
function deadlineIn(float $seconds): float
{
    $deadline = microtime(true) + $seconds;
    $exampleDeadline = exampleDeadline();

    return $exampleDeadline !== null && $exampleDeadline < $deadline ? $exampleDeadline : $deadline;
}

/**
 * What waitUntil() shares with the helpers its checks call.
 */
final class ExampleWait
{
    /** When the waitUntil() running now gives up, as microtime(true), or null outside one. */
    public static ?float $ends = null;

    /** Whether the example runs on the test cluster (requireTestCluster()), so that a wait that gives up prints its state. */
    public static bool $onTheCluster = false;
}

/**
 * The request_timeout of the clients the helpers below build: the transport's default of 10 s, cut to what is left
 * of the waitUntil() running now and of the example, but at least a second. A check against a server that answers
 * nothing then ends with its wait, not up to 10 s after it.
 */
function helperRequestTimeout(): float
{
    $left = 10.0;
    foreach ([ExampleWait::$ends, exampleDeadline()] as $end) {
        if ($end !== null) {
            $left = min($left, $end - microtime(true));
        }
    }

    return max(1.0, $left);
}

/**
 * Runs $use with a JetStream context of its own, on a client built from the example's DSN.
 *
 * @template T
 * @param \Closure(JetStreamContext): T $use
 * @return T
 */
function withJetStream(string $stream, \Closure $use): mixed
{
    $client = (new NatsTransportConfigurationBuilder())->build(exampleDsn($stream), ['request_timeout' => helperRequestTimeout()])->client;
    $client->connect()->await();

    try {
        return $use($client->jetStream());
    } finally {
        $client->disconnect()->await();
    }
}

/**
 * How many messages the stream stores, whether or not any consumer has seen them.
 */
function storedMessages(string $stream): int
{
    return withJetStream($stream, static function (JetStreamContext $jetStream) use ($stream): int {
        $state = $jetStream->getStream($stream)->await()->raw['state'] ?? [];

        return is_array($state) && is_int($state['messages'] ?? null) ? $state['messages'] : 0;
    });
}

/**
 * Removes the stream an example created, leaving the server as it found it.
 */
function deleteExampleStream(string $stream): void
{
    withJetStream($stream, static function (JetStreamContext $jetStream) use ($stream): void {
        $jetStream->deleteStream($stream)->await();
    });
}

/**
 * The version of the server the examples run against, as it reports it when a client connects ("2.12.1").
 */
function serverVersion(): string
{
    $client = (new NatsTransportConfigurationBuilder())->build(exampleDsn('unused'))->client;
    $client->connect()->await();

    try {
        return (string) $client->serverInfo()?->version;
    } finally {
        $client->disconnect()->await();
    }
}

/**
 * Whether that server has message schedules, which `scheduled_messages` needs: NATS 2.12 and later.
 */
function serverHasMessageSchedules(): bool
{
    return version_compare(serverVersion(), '2.12', '>=');
}

/**
 * A PSR-3 logger that keeps what it is given, so an example can show what the NATS client logged. In an
 * application the bundle hands the client the application's `logger` instead (README, "Logging").
 */
final class ExampleLogger extends AbstractLogger
{
    /** @var list<string> "level: message", in the order they were logged */
    public array $lines = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->lines[] = sprintf('%s: %s', is_string($level) ? $level : 'log', $message);
    }

    /** @return list<string> the messages logged at $level, in order, without the level */
    public function linesAt(string $level): array
    {
        $prefix = $level . ': ';

        return array_values(array_map(
            static fn (string $line): string => substr($line, strlen($prefix)),
            array_filter($this->lines, static fn (string $line): bool => str_starts_with($line, $prefix)),
        ));
    }

    /** Whether a line containing $text was logged. */
    public function logged(string $text): bool
    {
        foreach ($this->lines as $line) {
            if (str_contains($line, $text)) {
                return true;
            }
        }

        return false;
    }

    /** Prints what was logged, one indented line each, after an example's OK line. */
    public function printLines(): void
    {
        foreach ($this->lines as $line) {
            echo '    ', $line, "\n";
        }
    }
}

/**
 * The servers of the test cluster `composer nats:start` runs (tests/nats/docker-compose.yaml), by server name, which
 * is also the name of each one's container, with the port it is published on. They form the JetStream cluster
 * "east"; nats_cluster_1 and nats_cluster_2 carry the tag "disk:ssd", nats_cluster_3 the tag "disk:hdd".
 */
const EXAMPLE_CLUSTER = ['nats_cluster_1' => 4226, 'nats_cluster_2' => 4227, 'nats_cluster_3' => 4228];

/**
 * The monitoring port each server of the test cluster is published on (tests/nats/docker-compose.yaml).
 */
const EXAMPLE_CLUSTER_MONITORING = ['nats_cluster_1' => 8227, 'nats_cluster_2' => 8228, 'nats_cluster_3' => 8229];

/**
 * How long the first wait of a cluster example (requireTestCluster()) waits for all three servers together. On a
 * healthy cluster cluster-failover.php takes about 1.3 s in all; this keeps the examples step within its 5 minutes
 * when every cluster example gives up there (docs/TESTS.md, "Examples").
 */
const EXAMPLE_CLUSTER_READY_SECONDS = 20;

/**
 * The DSN of a transport on its own stream that connects to one server of the test cluster. It names that one
 * server only: the client learns the others from it (INFO connect_urls) and, with `reconnect: true`, fails over
 * to them.
 */
function clusterDsn(string $server, string $stream, string $query = ''): string
{
    return sprintf('nats-jetstream://admin:password@127.0.0.1:%d/%s/%s.messages%s', EXAMPLE_CLUSTER[$server], $stream, $stream, $query === '' ? '' : '?' . $query);
}

/**
 * Runs $use with a JetStream context of its own, on a client connected to one server of the test cluster.
 *
 * @template T
 * @param \Closure(JetStreamContext): T $use
 * @return T
 */
function withClusterJetStream(string $server, \Closure $use): mixed
{
    $client = (new NatsTransportConfigurationBuilder())->build(clusterDsn($server, 'unused'), ['request_timeout' => helperRequestTimeout()])->client;
    $client->connect()->await();

    try {
        return $use($client->jetStream());
    } finally {
        $client->disconnect()->await();
    }
}

/**
 * What the cluster reports about a stream (`nats stream info`): its configuration under "config", and under
 * "cluster" the server that leads it and the other replicas. Asked through any server that is up.
 *
 * @return array<string, mixed>
 */
function clusterStreamInfo(string $stream, string $server = 'nats_cluster_1'): array
{
    return withClusterJetStream($server, static fn (JetStreamContext $jetStream): array => $jetStream->getStream($stream)->await()->raw);
}

/**
 * The servers that hold a replica of a stream, the leader first. While the stream has no leader, a member of its
 * group answers for it, and the list holds every peer, a stopped one too, sorted by name (NATS 2.10): the first one
 * is then no leader. {@see streamLeader()} says who leads.
 *
 * @param array<string, mixed> $info What {@see clusterStreamInfo()} returned.
 * @return list<string>
 */
function streamPeers(array $info): array
{
    $cluster = is_array($info['cluster'] ?? null) ? $info['cluster'] : [];
    $peers = is_string($cluster['leader'] ?? null) ? [$cluster['leader']] : [];
    foreach (is_array($cluster['replicas'] ?? null) ? $cluster['replicas'] : [] as $replica) {
        if (is_array($replica) && is_string($replica['name'] ?? null)) {
            $peers[] = $replica['name'];
        }
    }

    return $peers;
}

/**
 * The server that leads a stream, from the "leader" field of what the cluster reports about it, or null while the
 * stream has no leader: the server then leaves the field out.
 *
 * @param array<string, mixed> $info What {@see clusterStreamInfo()} returned.
 */
function streamLeader(array $info): ?string
{
    $cluster = is_array($info['cluster'] ?? null) ? $info['cluster'] : [];
    $leader = $cluster['leader'] ?? null;

    return is_string($leader) && $leader !== '' ? $leader : null;
}

/**
 * Waits until a server leads the stream, other than $stopped when it is given, asking through a server other than
 * $stopped, and returns its name. A stream that was just created, or whose leader just stopped, has no leader for a
 * moment.
 */
function waitForStreamLeader(string $stream, ?string $stopped = null): string
{
    $askVia = $stopped === 'nats_cluster_1' ? 'nats_cluster_2' : 'nats_cluster_1';
    $leader = null;
    waitUntil(
        $stopped === null ? 'the stream to have a leader' : sprintf('a server other than %s to lead the stream', $stopped),
        30,
        static function () use ($stream, $stopped, $askVia, &$leader): bool {
            $info = clusterStreamInfo($stream, $askVia);
            $leader = streamLeader($info);
            if ($leader === null || $leader === $stopped) {
                throw new RuntimeException(sprintf('%s reports the leader %s and the peers [%s]', $askVia, $leader ?? 'none', implode(', ', streamPeers($info))));
            }

            return true;
        },
    );
    assert(is_string($leader));

    return $leader;
}

/**
 * Whether every replica of a stream has a leader and has caught up with it, so the stream can take the next change.
 *
 * @param array<string, mixed> $info What {@see clusterStreamInfo()} returned.
 */
function streamIsCurrent(array $info): bool
{
    $cluster = is_array($info['cluster'] ?? null) ? $info['cluster'] : [];
    if (!is_string($cluster['leader'] ?? null) || isset($cluster['desired'])) {
        return false;
    }
    foreach (is_array($cluster['replicas'] ?? null) ? $cluster['replicas'] : [] as $replica) {
        if (!is_array($replica) || ($replica['current'] ?? false) !== true) {
            return false;
        }
    }

    return true;
}

/**
 * Calls $check every 250 ms until it returns true; fails with $what, and the error of its last try, once $seconds
 * have passed, or at the example's deadline when that comes first (exampleDeadline()), so that the runner never
 * stops an example in a wait with nothing said. The message goes to stderr at once as well: it is printed even when
 * the cleanup the exception runs through outlasts the runner's limit. In a cluster example the state of the test
 * cluster is printed before it (printTestClusterState()).
 *
 * @param \Closure(): bool $check
 */
function waitUntil(string $what, float $seconds, \Closure $check): void
{
    $start = microtime(true);
    $deadline = deadlineIn($seconds);
    $cut = $deadline < $start + $seconds;

    $outer = ExampleWait::$ends;
    ExampleWait::$ends = $outer === null ? $deadline : min($outer, $deadline);
    try {
        while (true) {
            try {
                if ($check()) {
                    return;
                }
                $error = '';
            } catch (\Throwable $e) {
                $error = ': ' . $e->getMessage();
            }
            if (microtime(true) > $deadline) {
                $message = sprintf(
                    'gave up after %.0f s%s waiting for %s%s',
                    $cut ? microtime(true) - $start : $seconds,
                    $cut ? ', at the example\'s deadline,' : '',
                    $what,
                    $error,
                );
                if (ExampleWait::$onTheCluster) {
                    printTestClusterState();
                }
                fwrite(STDERR, $message . "\n");

                throw new RuntimeException($message);
            }
            usleep(250000);
        }
    } finally {
        ExampleWait::$ends = $outer;
    }
}

/**
 * Exits with SKIP when the test cluster is not running, and otherwise waits, EXAMPLE_CLUSTER_READY_SECONDS for all
 * three together, until a stream with three replicas can be created through each of its servers (a cluster that just
 * started needs a few seconds to elect its leader, see waitForClusterServer()). When it gives up, the message names
 * each server that did not get there, and the error of its last try.
 */
function requireTestCluster(string $example): void
{
    $up = 0;
    foreach (EXAMPLE_CLUSTER as $port) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 1.0);
        if ($socket !== false) {
            fclose($socket);
            $up++;
        }
    }
    if ($up === 0) {
        printf("SKIP %s: needs the test cluster on ports %s (composer nats:start)\n", $example, implode(', ', EXAMPLE_CLUSTER));
        exit(0);
    }

    ExampleWait::$onTheCluster = true;

    // One name for all tries: when a try created the stream and failed to delete it, the next one finishes that.
    $probe = exampleStream('placement_probe');
    $ready = [];
    waitUntil('each server of the test cluster to create a stream with three replicas', EXAMPLE_CLUSTER_READY_SECONDS, static function () use ($probe, &$ready): bool {
        $failed = [];
        foreach (EXAMPLE_CLUSTER as $server => $port) {
            if (isset($ready[$server])) {
                continue;
            }
            try {
                placeProbeStream($server, $probe);
                $ready[$server] = true;
            } catch (\Throwable $e) {
                $failed[] = sprintf('%s (127.0.0.1:%d) did not, its last try failed with: %s', $server, $port, $e->getMessage());
            }
        }
        if ($failed !== []) {
            throw new RuntimeException(implode('; ', $failed) . ($ready === [] ? '' : '; ' . implode(' and ', array_keys($ready)) . ' did'));
        }

        return true;
    });
}

/**
 * Whether the server behind $jetStream answers a JetStream request; throws when it does not.
 */
function answersJetStream(JetStreamContext $jetStream): bool
{
    $jetStream->accountInfo()->await();

    return true;
}

/**
 * Creates the stream $probe with three replicas through one server of the test cluster and deletes it again; throws
 * when either fails. A server whose port refuses the connection fails at once: the client's dial would take 6 s for
 * it (amphp tries a refused dial three times, 2 and 4 s apart).
 */
function placeProbeStream(string $server, string $probe): void
{
    $socket = @fsockopen('127.0.0.1', EXAMPLE_CLUSTER[$server], $errno, $error, 1.0);
    if ($socket === false) {
        throw new RuntimeException(sprintf('its port took no connection (%s)', $error));
    }
    fclose($socket);

    withClusterJetStream($server, static function (JetStreamContext $jetStream) use ($probe): void {
        $jetStream->addStream((new StreamConfiguration($probe))->subjects($probe . '.messages')->replicas(3))->await();
        $jetStream->deleteStream($probe)->await();
    });
}

/**
 * Waits until one server of the test cluster takes part in the cluster again, after it started or rejoined: until a
 * stream with three replicas can be created through it. Answering JetStream requests is not enough. For a moment after
 * that, NATS 2.10 can still refuse such a stream with "no suitable peers for placement, peer offline", while the meta
 * leader's /jsz shows every peer online and current, so only a real placement tells.
 */
function waitForClusterServer(string $server): void
{
    // One name for all tries: when a try created the stream and failed to delete it, the next one finishes that.
    $probe = exampleStream('placement_probe');
    waitUntil($server . ' to place a stream with three replicas', 60, static function () use ($server, $probe): bool {
        placeProbeStream($server, $probe);

        return true;
    });
}

/**
 * Prints to stderr how each server of the test cluster sees it, from its monitoring port: the meta leader, the peers
 * (the meta leader lists them, with whether each is current and when it was last heard from), the routes, and the
 * last 30 lines of each server's log when docker is there. Under the runner once per run (EXAMPLES_RUN_DIR), as the
 * first example that gives up on the cluster shows it for the ones after it.
 */
function printTestClusterState(): void
{
    $runDir = getenv('EXAMPLES_RUN_DIR');
    if (is_string($runDir) && $runDir !== '' && !@mkdir($runDir . '/cluster-state-printed')) {
        fwrite(STDERR, "The state of the test cluster is printed with the first example of this run that gave up on it.\n");

        return;
    }

    $lines = ['The test cluster as each server sees it (/jsz and /routez of its monitoring port):'];
    foreach (EXAMPLE_CLUSTER_MONITORING as $server => $port) {
        try {
            $jsz = monitoringJson($port, 'jsz');
            $routez = monitoringJson($port, 'routez');
        } catch (\Throwable $e) {
            $lines[] = sprintf('  %s (127.0.0.1:%d): %s', $server, $port, $e->getMessage());
            continue;
        }

        $meta = is_array($jsz['meta_cluster'] ?? null) ? $jsz['meta_cluster'] : [];
        $peers = [];
        foreach (is_array($meta['replicas'] ?? null) ? $meta['replicas'] : [] as $peer) {
            if (!is_array($peer)) {
                continue;
            }
            $peers[] = sprintf(
                '%s (%s%s%s)',
                is_string($peer['name'] ?? null) ? $peer['name'] : '?',
                ($peer['current'] ?? false) === true ? 'current' : 'not current',
                ($peer['offline'] ?? false) === true ? ', offline' : '',
                is_int($peer['active'] ?? null) ? sprintf(', heard from %.1f s ago', $peer['active'] / 1e9) : '',
            );
        }
        $remotes = [];
        foreach (is_array($routez['routes'] ?? null) ? $routez['routes'] : [] as $route) {
            if (is_array($route) && is_string($route['remote_name'] ?? null)) {
                $remotes[$route['remote_name']] = true;
            }
        }
        ksort($remotes);

        $lines[] = sprintf(
            '  %s (127.0.0.1:%d): meta leader %s, cluster size %s, peers %s; %s routes, to %s',
            $server,
            $port,
            is_string($meta['leader'] ?? null) && $meta['leader'] !== '' ? $meta['leader'] : 'none',
            is_int($meta['cluster_size'] ?? null) ? (string) $meta['cluster_size'] : '?',
            $peers === [] ? 'listed by the meta leader only' : implode(', ', $peers),
            is_int($routez['num_routes'] ?? null) ? (string) $routez['num_routes'] : '?',
            $remotes === [] ? 'no server' : implode(', ', array_keys($remotes)),
        );
    }

    foreach (array_keys(EXAMPLE_CLUSTER) as $server) {
        exec('docker logs --tail 30 ' . escapeshellarg($server) . ' 2>&1', $log, $status);
        if ($status !== 0) {
            $lines[] = sprintf('No log of %s from docker (exit %d): %s', $server, $status, implode(' ', array_slice($log, 0, 2)));
            $log = [];
            continue;
        }
        $lines[] = sprintf('The last %d lines of the log of %s:', count($log), $server);
        foreach ($log as $line) {
            $lines[] = '  ' . $line;
        }
        $log = [];
    }

    fwrite(STDERR, implode("\n", $lines) . "\n");
}

/**
 * The JSON a monitoring endpoint of a test server answers, within 2 s.
 *
 * @return array<mixed>
 */
function monitoringJson(int $port, string $endpoint): array
{
    $url = sprintf('http://127.0.0.1:%d/%s', $port, $endpoint);
    $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 2.0]]));
    if ($body === false) {
        throw new RuntimeException(sprintf('%s did not answer: %s', $url, error_get_last()['message'] ?? 'no reason given'));
    }
    $json = json_decode($body, true);
    if (!is_array($json)) {
        throw new RuntimeException(sprintf('%s answered no JSON object: %s', $url, substr($body, 0, 200)));
    }

    return $json;
}

/**
 * Exits with SKIP unless docker can stop and start the running test container $container, as the examples that
 * take a server away do.
 */
function requireDockerFor(string $example, string $container): void
{
    exec('docker inspect --format {{.State.Running}} ' . escapeshellarg($container) . ' 2>/dev/null', $output, $status);
    if ($status !== 0 || ($output[0] ?? '') !== 'true') {
        printf("SKIP %s: needs docker and the running test container %s (composer nats:start)\n", $example, $container);
        exit(0);
    }
}

/**
 * Runs a docker command and waits for it, failing when it fails.
 */
function docker(string ...$arguments): void
{
    exec('docker ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $status);
    if ($status !== 0) {
        throw new RuntimeException(sprintf('docker %s failed: %s', implode(' ', $arguments), implode("\n", $output)));
    }
}

/**
 * The logins of the test servers, as tests/nats/auth/generate.sh wrote them. Exits with SKIP without them: composer
 * nats:start generates them, and they are not committed.
 *
 * @return array<string, array<string, string>>
 */
function loginCredentials(string $example): array
{
    $file = __DIR__ . '/../tests/nats/auth/credentials.json';
    if (!is_file($file)) {
        printf("SKIP %s: needs the test credentials (composer nats:start)\n", $example);
        exit(0);
    }

    $credentials = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    assert(is_array($credentials));

    return $credentials;
}

/**
 * The DSN of a transport on one test server, with no credentials in it: a login example passes them as options, as
 * the README recommends.
 */
function loginDsn(int $port, string $stream): string
{
    return sprintf('nats-jetstream://127.0.0.1:%d/%s/%s.messages', $port, $stream, $stream);
}

/**
 * Exits with SKIP when the test server a login example needs is not running.
 */
function requireLoginServer(string $example, int $port): void
{
    $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 1.0);
    if ($socket === false) {
        printf("SKIP %s: needs the test server on port %d (composer nats:start)\n", $example, $port);
        exit(0);
    }
    fclose($socket);
}

/**
 * What a sender and a worker do, over connections that log in with $options: setup(), a send, the queue depth, a get
 * and an ack. Fails unless the message made the whole trip, and removes the stream again. $nonceSigners holds the
 * services nonce_signer can name, as the transport's fifth argument.
 *
 * @param array<string, mixed> $options
 */
function assertLoginWorks(int $port, string $stream, array $options, ?ContainerInterface $nonceSigners = null): void
{
    $dsn = loginDsn($port, $stream);
    $transport = new NatsTransport($dsn, $options, new PhpSerializer(), null, $nonceSigners);
    $transport->setup();

    try {
        $transport->send(new Envelope(new ExampleMessage('logged in')));
        $waiting = $transport->getMessageCount();

        $envelopes = iterator_to_array($transport->get(), false);
        foreach ($envelopes as $envelope) {
            $transport->ack($envelope);
        }

        $message = ($envelopes[0] ?? null)?->getMessage();
        if ($waiting !== 1 || count($envelopes) !== 1 || !$message instanceof ExampleMessage || $message->text !== 'logged in') {
            throw new RuntimeException(sprintf('expected 1 waiting and 1 received, got %d and %d', $waiting, count($envelopes)));
        }
    } finally {
        $transport->close();

        $client = (new NatsTransportConfigurationBuilder())->build($dsn, $options, null, $nonceSigners)->client;
        $client->connect()->await();
        $client->jetStream()->deleteStream($stream)->await();
        $client->disconnect()->await();
    }
}

/**
 * Fails unless the server refuses a login with $options. A server that lets anyone in would pass assertLoginWorks()
 * too, so this is what shows that the server checked the credentials.
 *
 * @param array<string, mixed> $options
 */
function assertLoginIsRefused(int $port, array $options, ?ContainerInterface $nonceSigners = null): void
{
    $transport = new NatsTransport(loginDsn($port, exampleStream('refused')), $options, new PhpSerializer(), null, $nonceSigners);

    try {
        $transport->setup();
    } catch (\RuntimeException $refused) {
        if (str_contains($refused->getMessage(), 'Authorization Violation')) {
            return;
        }

        throw $refused;
    } finally {
        $transport->close();
    }

    throw new RuntimeException('the server accepted a login it should have refused');
}

/**
 * Fails unless the transport refuses $options when it is built, with no connection at all, in a message that says
 * $expected.
 *
 * @param array<string, mixed> $options
 */
function assertRefusedWhenBuilt(int $port, array $options, string $expected, ?ContainerInterface $nonceSigners = null): void
{
    try {
        new NatsTransport(loginDsn($port, exampleStream('refused')), $options, new PhpSerializer(), null, $nonceSigners);
    } catch (\InvalidArgumentException $refused) {
        if (str_contains($refused->getMessage(), $expected)) {
            return;
        }

        throw $refused;
    }

    throw new RuntimeException(sprintf('the transport was built, though it should have said: %s', $expected));
}
