# NATS Messenger Transport - Functional Tests

This directory contains functional tests using Behat that verify the NATS transport setup functionality with a real NATS server.

## Prerequisites

- Docker (for running NATS server)
- Composer dependencies installed (`composer install`)
- PHP 8.2+

## Running the Tests

### 1. Install Dependencies

```bash
cd tests/functional
composer install
```

### 2. Run All Tests

```bash
# Run all functional tests
vendor/bin/behat

# Run tests with verbose output
vendor/bin/behat -v
```

### 3. Run Specific Scenarios

```bash
# Run a specific scenario by line number
vendor/bin/behat features/nats_setup.feature:9

# Run all scenarios in a feature
vendor/bin/behat features/nats_setup.feature
```

### 4. Dry Run (Parse Only)

```bash
# Check if tests are properly configured without running them
vendor/bin/behat --dry-run
```

`behat.php` turns on strict result interpretation, so a scenario with an undefined or pending step fails the
run. A dry run skips every step, so under strict interpretation it always exits 1: read its summary, where a
step without a definition shows as "undefined" rather than "skipped".

## Performance Benchmark

The functional test suite includes a comprehensive performance benchmark to measure throughput and memory usage:

### Quick Start

```bash
# Run the benchmark with 1,000,000 messages
./run-benchmark.sh

# See all options
./run-benchmark.sh --help
```

### What the Benchmark Tests

- **1,000,000 messages** sent and received
- **Multiple batch configurations**: 1, 100, 1,000, 10,000, 1,000,000
- **Metrics collected**:
  - Total time (seconds)
  - Memory used (MB)
  - Peak memory (MB)
  - Throughput (messages/second)

### Example Benchmark Commands

```bash
# Full benchmark with defaults
./run-benchmark.sh

# Custom message count (for faster testing)
./run-benchmark.sh --count 100000

# Specific batch sizes
./run-benchmark.sh --batches "1,50,500,5000"

# Only test sending (skip consumption)
./run-benchmark.sh --skip-consume

# Only test consumption (skip sending)
./run-benchmark.sh --skip-send

# Combined: 500K messages, custom batches, skip sending
./run-benchmark.sh --count 500000 --batches "1,100,1000" --skip-send
```

### Expected Output

The benchmark produces a comparison table:

```
┌───────────────────┬──────────────┬──────────────┬────────────┬──────────────┬────────────────┬──────────────────┐
│ Phase             │ Batch Size   │ Messages     │ Total Time │ Memory Used  │ Peak Memory    │ Throughput       │
├───────────────────┼──────────────┼──────────────┼────────────┼──────────────┼────────────────┼──────────────────┤
│ SEND              │ 1            │ 1,000,000    │ 12.34 s    │ 45.20 MB     │ 128.50 MB      │ 81,038.52 msg/s  │
│ CONSUME (batch=1) │ 1            │ 1,000,000    │ 8.56 s     │ 32.10 MB     │ 95.20 MB       │ 116,822.43 msg/s │
│ CONSUME (batch=100) │ 100        │ 1,000,000    │ 7.21 s     │ 28.50 MB     │ 87.30 MB       │ 138,697.11 msg/s │
└───────────────────┴──────────────┴──────────────┴────────────┴──────────────┴────────────────┴──────────────────┘
```

### Benchmark Components

The benchmark suite is driven by `run-benchmark.sh` (see the `composer test:benchmark` script).
Key components:
- `BenchmarkMessage.php` - Lightweight message for testing
- `BenchmarkMessageHandler.php` - Zero-work handler
- `BenchmarkMetrics.php` - Metrics collection and formatting
- `BenchmarkMessengerCommand.php` - Main benchmark command
- `run-benchmark.sh` - Executable benchmark script

## Test Scenarios

The functional suite is organized into the following feature files under `features/`. For the full
scenario-to-test mapping, see [`docs/TESTS.md`](../../docs/TESTS.md) in the repository root.

| Feature file | Covers |
|--------------|--------|
| `nats_setup.feature` | Stream creation, existing-stream handling, multi-subject merge, NATS-unavailable failure, full send→consume flow |
| `nats_consumer.feature` | Custom durable consumer names |
| `nats_batching.feature` | Batch consumption (various batch sizes) |
| `nats_stream_limits.feature` | `max_bytes`, `max_msgs`, `max_msgs_per_subject` enforcement |
| `nats_nak.feature` | `retry_handler: nats` (NAK redelivery) |
| `nats_term.feature` | `retry_handler: symfony` (TERM, stop redelivery), with the native PHP and the igbinary serializer |
| `nats_delayed.feature` | Scheduled / delayed messages (`DelayStamp` → NATS schedule headers) |
| `nats_tls.feature` | TLS connections |
| `nats_mtls.feature` | mTLS with client certificates |
| `nats_nkey.feature` | Login with an NKey seed, over TLS and mTLS too and across a server restart, a seed the server refuses, and credentials refused when the transport is built |
| `nats_jwt.feature` | Login with a JWT and its seed on a server in operator mode, a bearer JWT, a server restart, what the server refuses, and an account without JetStream |
| `nats_token.feature` | Login with a token, and a wrong token refused |
| `nats_ack_sync.feature` | Consuming with synchronous acknowledgement (`ack_sync`) |
| `nats_auto_setup.feature` | `auto_setup`: the stream and consumer provisioned on the first send, a removed consumer provisioned again by a worker started after it, and no stream provisioned without it |
| `nats_deduplicate.feature` | `deduplicate`: a message dispatched again with the same deduplication id stored once, distinct messages all stored, and a message routed to two deduplicating transports on one stream stored for each |
| `nats_idle_connection.feature` | `ping_after_idle`: a message sent after the server dropped the idle connection goes out, and fails without the check |
| `nats_keepalive.feature` | `messenger:consume --keepalive`: a message handled for longer than `ack_wait` is not redelivered, and neither are the messages a batch handler holds for longer |
| `nats_large_messages.feature` | Large messages through one consumer, with the native PHP and the igbinary serializer, and load-balanced across consumers, each processed exactly once |
| `nats_leaf_node.feature` | A transport on a leaf node: with the hub's JetStream domain it sets up, sends, counts and consumes; without one it meets no JetStream responder |
| `nats_max_deliver.feature` | `retry_handler: nats` with `max_deliver`: redelivery stops after `max_deliver` attempts, Symfony's retry strategy is ignored, setup warns about an interest stream where the server deletes such a message, and a message stopped at `max_deliver` across a server restart |
| `nats_pull_permission.feature` | A worker whose user may not pull stops with the permission it needs |
| `nats_inbox_prefix.feature` | `inbox_prefix`: a user who may subscribe only under its own prefix sets up, sends, consumes and counts with the option, and its send fails naming `_INBOX.>` without it |
| `nats_reconnect.feature` | `reconnect: true`: a worker consumes across a server restart and across a server that leaves in lame duck mode, and a send after a restart goes out with the memory stream recreated |
| `nats_retry_copy.feature` | `retry_via: copy`: Symfony's retries published as copies, a message given up on without a failure transport, an unrecoverable failure, retries past `max_retries`, and a copy that waits for its delay with `scheduled_messages` |
| `nats_retry_via.feature` | `retry_via: nak`: Symfony's retries carried out by NATS as NAKs with Symfony's delay: giving up with one failure copy, an unrecoverable failure, the consumer's last delivery with and without `max_deliver` in the options, a delivery nobody settled, a delay cut for the server, `stream_max_age`, a consumer's backoff, a server restart, and a message that cannot be decoded |
| `nats_retry_via_consumer_info.feature` | `retry_via: nak` when the consumer's `max_deliver` cannot be read: a read that gets no answer within `request_timeout`, and a user who may not ask for consumer info; in both the `max_deliver` option decides that retry, with one warning, and the worker carries on |
| `nats_stream_metadata.feature` | `stream_metadata`: the metadata set up from the DSN, the configured entries set on an existing stream and its other entries kept, an existing stream's metadata kept when the option is unset, an entry given null removed, and a name NATS keeps for itself refused |
| `nats_stream_placement.feature` | `stream_placement_cluster` and `stream_placement_tags`: the placement set up from tags in the DSN, applied at an update of an existing stream, and the parts of an existing placement the options do not set kept |
| `nats_subjects.feature` | Per-message subjects (`NatsSubjectStamp`, `additional_subjects`): one consumer reading the topic and a stamped subject, a delayed stamped message, Symfony's retry keeping its subject, a stamped message routed to two transports, and the filters of an existing consumer widened, kept and not replayed |
| `nats_type_coercion.feature` | Numeric options given in the DSN query string are coerced and applied |

## Test Architecture

### Docker Integration
- Tests automatically start/stop NATS server using Docker Compose
- Uses isolated container (`nats_test`) to avoid conflicts
- NATS runs with JetStream enabled and authentication configured

### Configuration Management
- Creates temporary messenger configuration files for each test
- Uses test environment (`--env=test`) to isolate from development config
- Automatically cleans up configuration files after tests

### Stream Management
- Uses test-specific stream names (`test_stream`) to avoid conflicts
- Automatically deletes test streams after each scenario
- Handles both creation and cleanup of NATS resources

## Configuration Files

### `behat.php`
Main Behat configuration file defining test contexts and formatters. Behat 4 reads only PHP configuration.

### `features/nats_setup.feature`
Gherkin feature file describing test scenarios in human-readable format.

### `tests/Behat/NatsSetupContext.php`
PHP context class implementing the test step definitions.

### `nats/docker-compose.yaml`
Docker Compose configuration for NATS server with JetStream.

### `nats/nats.conf`
NATS server configuration with authentication and JetStream enabled. It lists a user with a password and an NKey user.
`nats-jwt.conf` is the server in operator mode and `nats-token.conf` the server with a token.

### `nats/auth/generate.sh`
Generates the NKey and JWT credentials of those servers. `composer nats:start` runs it, and none of it is committed, see
[`nats/auth/README.md`](../nats/auth/README.md).

## Debugging Tests

### View Test Output
```bash
# Run with maximum verbosity
vendor/bin/behat -vvv

# List the step definitions (use "i" instead of "l" to also see the method behind each)
vendor/bin/behat --definitions l
```

### Manual Testing
```bash
# Start NATS manually, from the repository root: this also generates the test certificates and credentials
composer nats:start

# Test setup command manually, from tests/functional. The transport is in a file the scenarios write and remove
cd tests/functional
cp config/packages/test_messenger.yaml.dist config/packages/test_messenger.yaml
php bin/console messenger:setup-transports test_transport --env=test

# Check NATS logs
cd ../nats && docker compose logs nats
```

### Check NATS Status
```bash
# Verify NATS is running
docker ps | grep nats_test

# Access NATS monitoring (if needed)
curl http://localhost:8223/varz
```

## Error Handling

The tests include comprehensive error handling for common issues:

- **Docker not available**: Tests will fail with clear message
- **Ports already in use**: Docker Compose uses alternative ports (6223, 8223)
- **NATS connection failures**: Tests verify error messages are descriptive
- **Configuration errors**: Temporary config files are validated

## Cleanup

Tests automatically clean up after themselves:
- Docker containers are stopped
- Test streams are deleted
- Temporary configuration files are removed

To manually clean up if tests are interrupted, from tests/functional:
```bash
rm -f config/packages/test_messenger.yaml
cd ../nats && docker compose down
```

## Integration with CI/CD

These tests can be integrated into CI/CD pipelines:

```bash
# In your CI script
cd tests/functional
composer install --no-dev --optimize-autoloader
vendor/bin/behat --no-interaction
```

Ensure Docker is available in your CI environment for the tests to run successfully.