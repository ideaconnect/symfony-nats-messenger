<?php

declare(strict_types=1);

/*
 * Waits until the JetStream meta group of the test cluster (tests/nats/docker-compose.yaml, "east") has formed
 * with all three servers, recreating the three containers a bounded number of times when it does not. Run as
 * the last command of `composer nats:start` (composer.json), and by
 * tests/functional/tests/Behat/NatsSetupContext.php's startNatsServer() after its own `docker compose up -d`.
 *
 * Why this is needed (#222): nats-server 2.10.29 can bootstrap a meta group of three and elect a leader that
 * knows only two of them (logging "Decreasing our clustersize: 3 -> 2"), without the group ever growing back to
 * three, however long the servers keep running and routing to each other. Met during Behat or the examples, such
 * a cluster refuses every stream with three replicas with "no suitable peers for placement" for the rest of the
 * job.
 *
 * NATS_TEST_CLUSTER_REFORMS sets how many times the three containers are recreated before giving up (default
 * 2). Exits 0 once the meta group has formed, printing the leader, the three servers, the time taken and how
 * many re-forms it took. Exits 1, with one diagnostic line per server (the format
 * examples/_bootstrap.php:printTestClusterState() prints), when it never forms.
 *
 * Run from the project root, where composer runs it.
 */

const CLUSTER_MONITORING = ['nats_cluster_1' => 8227, 'nats_cluster_2' => 8228, 'nats_cluster_3' => 8229];
const CLUSTER_SERVICES = ['nats-cluster-1', 'nats-cluster-2', 'nats-cluster-3'];
const WAIT_SECONDS = 30.0;
const POLL_SECONDS = 0.5;
const DEFAULT_REFORMS = 2;
const NATS_DIR = __DIR__ . '/../tests/nats';

/**
 * The JSON a monitoring endpoint of a test server answers, within 2 s, or null when it does not.
 *
 * @return array<mixed>|null
 */
function monitoringJson(int $port, string $endpoint): ?array
{
    $url = sprintf('http://127.0.0.1:%d/%s', $port, $endpoint);
    $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 2.0]]));
    if ($body === false) {
        return null;
    }

    $json = json_decode($body, true);

    return is_array($json) ? $json : null;
}

/**
 * The /jsz of every server of the cluster, keyed by server name; null where a server did not answer.
 *
 * @return array<string, array<mixed>|null>
 */
function clusterJsz(): array
{
    $jsz = [];
    foreach (CLUSTER_MONITORING as $server => $port) {
        $jsz[$server] = monitoringJson($port, 'jsz');
    }

    return $jsz;
}

/**
 * The meta leader every server's /jsz agrees on, or null when one is missing it or they disagree.
 *
 * @param array<string, array<mixed>|null> $jsz
 */
function clusterLeader(array $jsz): ?string
{
    $leaders = [];
    foreach ($jsz as $serverJsz) {
        $meta = is_array($serverJsz['meta_cluster'] ?? null) ? $serverJsz['meta_cluster'] : null;
        $leader = $meta !== null && is_string($meta['leader'] ?? null) && $meta['leader'] !== '' ? $meta['leader'] : null;
        if ($leader === null) {
            return null;
        }
        $leaders[] = $leader;
    }

    return count(array_unique($leaders)) === 1 ? $leaders[0] : null;
}

/**
 * Whether every server reports a meta group of all three, with the same leader, and that leader's two other
 * peers both current.
 *
 * @param array<string, array<mixed>|null> $jsz
 */
function metaGroupFormed(array $jsz): bool
{
    foreach ($jsz as $serverJsz) {
        $meta = is_array($serverJsz['meta_cluster'] ?? null) ? $serverJsz['meta_cluster'] : null;
        if ($meta === null || ($meta['cluster_size'] ?? null) !== 3) {
            return false;
        }
    }

    $leader = clusterLeader($jsz);
    if ($leader === null || !isset($jsz[$leader])) {
        return false;
    }

    $leaderMeta = is_array($jsz[$leader]['meta_cluster'] ?? null) ? $jsz[$leader]['meta_cluster'] : null;
    $current = 0;
    foreach (is_array($leaderMeta['replicas'] ?? null) ? $leaderMeta['replicas'] : [] as $peer) {
        if (is_array($peer) && ($peer['current'] ?? false) === true) {
            $current++;
        }
    }

    return $current >= 2;
}

/**
 * Waits up to $timeoutSeconds, polling every POLL_SECONDS, for the meta group to form. Returns the final /jsz of
 * every server when it formed in time, or null when the deadline passed first.
 *
 * @return array<string, array<mixed>|null>|null
 */
function waitOnce(float $timeoutSeconds): ?array
{
    $deadline = microtime(true) + $timeoutSeconds;
    while (true) {
        $jsz = clusterJsz();
        if (metaGroupFormed($jsz)) {
            return $jsz;
        }
        if (microtime(true) >= $deadline) {
            return null;
        }
        usleep((int) (POLL_SECONDS * 1_000_000));
    }
}

/**
 * One line per server of the cluster, in the format of examples/_bootstrap.php's printTestClusterState(): the
 * meta leader, the cluster size, the peers the meta leader lists (current or not, and when heard from), the
 * route count and the servers routed to. A server that does not answer is named as such instead.
 *
 * @return list<string>
 */
function clusterDiagnosticLines(): array
{
    $lines = [];
    foreach (CLUSTER_MONITORING as $server => $port) {
        $jsz = monitoringJson($port, 'jsz');
        $routez = monitoringJson($port, 'routez');
        if ($jsz === null || $routez === null) {
            $lines[] = sprintf('  %s (127.0.0.1:%d): did not answer', $server, $port);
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

    return $lines;
}

/**
 * Recreates the three containers of the cluster. Never merely restarts them: a restarted server keeps its
 * JetStream store and recovers the meta state it had, short group included.
 */
function recreateClusterContainers(): void
{
    $command = sprintf(
        'cd %s && docker compose up -d --force-recreate %s 2>&1',
        escapeshellarg(NATS_DIR),
        implode(' ', array_map('escapeshellarg', CLUSTER_SERVICES)),
    );
    exec($command, $output, $status);
    if ($status !== 0) {
        fwrite(STDERR, "docker compose up -d --force-recreate failed:\n" . implode("\n", $output) . "\n");
    }
}

function fail(int $reformsDone): never
{
    fwrite(STDERR, sprintf(
        "The test cluster did not form its JetStream meta group of three servers after %d re-form(s):\n",
        $reformsDone,
    ));
    foreach (clusterDiagnosticLines() as $line) {
        fwrite(STDERR, $line . "\n");
    }
    exit(1);
}

$reformsEnv = getenv('NATS_TEST_CLUSTER_REFORMS');
$reformsAllowed = $reformsEnv !== false && $reformsEnv !== '' ? max(0, (int) $reformsEnv) : DEFAULT_REFORMS;
$start = microtime(true);
$reformsDone = 0;

$jsz = waitOnce(WAIT_SECONDS);
while ($jsz === null) {
    if ($reformsDone >= $reformsAllowed) {
        fail($reformsDone);
    }

    $reformsDone++;
    fwrite(STDERR, sprintf(
        "The test cluster's meta group did not form within %d s (re-form %d of %d):\n",
        (int) WAIT_SECONDS,
        $reformsDone,
        $reformsAllowed,
    ));
    foreach (clusterDiagnosticLines() as $line) {
        fwrite(STDERR, $line . "\n");
    }
    recreateClusterContainers();

    $jsz = waitOnce(WAIT_SECONDS);
}

printf(
    "The test cluster's meta group formed with %s as leader (%s), in %.1f s, after %d re-form(s).\n",
    clusterLeader($jsz) ?? '?',
    implode(', ', array_keys(CLUSTER_MONITORING)),
    microtime(true) - $start,
    $reformsDone,
);
