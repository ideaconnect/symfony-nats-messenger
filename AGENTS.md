# Project Guide

## Overview

Symfony Messenger transport for NATS JetStream. PHP 8.2+, Symfony ^7.3 / ^8.0.
Uses `idct/php-nats-jetstream-client` (amphp-based coroutines).
Ships `IDCTNatsMessengerBundle` (Flex auto-enables it), which registers the transport factory,
the igbinary serializer and the listener nats mode reads several handlers' failures by - no manual wiring needed. Each service has one id, its class name:
Symfony wraps a transport's serializer for signing once per id, so a second id would wrap it twice.

## Project Memory

Read [docs/PROJECT_MEMORY.md](docs/PROJECT_MEMORY.md) when starting work for maintainer preferences,
the local client-library relationship, behavioral pitfalls, and a dated issue/environment snapshot.
Refresh changeable facts from source and GitHub before relying on them; update the memory when new
findings affect future work. This guide remains the project instruction source.

## Installation

```bash
composer require idct/symfony-nats-messenger
```

Development setup:
```bash
composer install
composer test              # PHPStan + fast unit tests (run after every change)
```

## Application Structure

```
src/
├── IDCTNatsMessengerBundle.php                # Symfony bundle - auto-registers factory + serializer services
├── NatsTransport.php                          # TransportInterface, MessageCountAwareInterface, SetupableTransportInterface, KeepaliveReceiverInterface, CloseableTransportInterface, ListableReceiverInterface
├── NatsTransportFactory.php                   # TransportFactoryInterface - DSN parsing, transport creation
├── TypeCoercion.php                           # Safe scalar type coercion helpers (final, static)
├── EventListener/
│   └── AddUnrecoverableFailureStampListener.php  # Tells nats mode whether every handler of a failed message failed for good
├── Options/
│   ├── NatsTransportConfiguration.php         # Immutable readonly config value object
│   ├── NatsTransportConfigurationBuilder.php  # DSN + options parsing, validation, builds Configuration
│   ├── RetryHandler.php                       # Enum: SYMFONY (TERM) | NATS (NAK)
│   ├── RetryVia.php                           # Enum: COPY | NAK, how a Symfony retry reaches NATS
│   └── TransportOption.php                    # Enum: all configurable option keys
└── Serializer/
    ├── AbstractEnveloperSerializer.php         # Base serializer with encode/decode envelope wrapping
    └── IgbinarySerializer.php                  # Default serializer (falls back to PhpSerializer)
```

```
tests/
├── bootstrap.php
├── unit/                                       # PHPUnit 11 to 13 - fast, no NATS required
│   ├── NatsTransportTest.php                   # Transport core: setup, send, get, ack, reject, retry
│   ├── NatsTransportFactoryTest.php            # Factory: DSN scheme detection, transport creation
│   ├── Options/
│   │   ├── NatsTransportConfigurationBuilderTest.php  # Builder validation, DSN parsing, option merging
│   │   └── NatsTransportConfigurationTest.php         # Config accessors, type coercion
│   └── Serializer/
│       ├── AbstractEnveloperSerializerTest.php  # Encode/decode round-trips, error cases
│       └── IgbinarySerializerTest.php           # Igbinary serialize/deserialize
├── functional/                                 # Behat - requires running NATS server
│   ├── features/
│   │   ├── nats_setup.feature                  # Stream creation, update, multi-subject, message flow
│   │   ├── nats_stream_limits.feature          # max_bytes, max_msgs, max_msgs_per_subject
│   │   ├── nats_consumer.feature               # Custom consumer names
│   │   ├── nats_batching.feature               # Batch consumption
│   │   ├── nats_nak.feature                    # NAK retry handler
│   │   ├── nats_term.feature                   # TERM failure handler
│   │   ├── nats_retry_via.feature              # Symfony's retries as NAKs with Symfony's delay (retry_via: nak)
│   │   ├── nats_delayed.feature                # Scheduled/delayed messages
│   │   ├── nats_tls.feature                    # TLS connections
│   │   ├── nats_mtls.feature                   # mTLS with client certificates
│   │   ├── nats_nkey.feature                   # Logins with an NKey seed, and credentials refused when built
│   │   ├── nats_jwt.feature                    # Logins with a JWT and its seed on a server in operator mode
│   │   ├── nats_token.feature                  # Logins with a token
│   │   ├── nats_pull_permission.feature        # A worker whose user may not pull stops with the permission it needs
│   │   ├── nats_account_import.feature         # A worker whose account imports the JetStream API without the pull subject stops
│   │   ├── nats_inbox_prefix.feature           # A user limited to its own inbox prefix works with inbox_prefix
│   │   ├── nats_failed_messages.feature        # messenger:failed:show/retry/remove and messenger:show by stream sequence
│   │   └── nats_leaf_node.feature              # A transport on a leaf node with the hub's JetStream domain
│   └── tests/Behat/NatsSetupContext.php        # All step definitions
└── nats/                                       # Docker Compose + NATS configs for testing
    ├── docker-compose.yaml
    ├── nats.conf / nats-tls.conf / nats-mtls.conf
    ├── nats-jwt.conf / nats-token.conf         # operator mode and token logins
    ├── nats-hub.conf / nats-leaf.conf          # a hub with JetStream under the domain "hub", and its leaf node
    ├── nats-import.conf                        # two accounts, one importing the other's JetStream API without the pull subject
    ├── auth/                                   # generate.sh for the test NKey and JWT credentials (generated, not committed)
    └── certs/                                  # generate.sh for the test TLS certificates (generated, not committed)
```

## Features

- **DSN schemes**: `nats-jetstream://` and `nats-jetstream+tls://`
- **Stream management**: create, update existing (subject merging, config preservation)
- **Retention policies**: `stream_max_age`, `stream_max_bytes`, `stream_max_messages`, `stream_max_messages_per_subject`
- **Storage backends**: `file` or `memory` via `stream_storage`
- **Replication**: `stream_replicas` for HA
- **Consumer strategies**: shared (batching=1) or independent consumers
- **Batching**: configurable `batching` count and `max_batch_timeout`
- **Retry handling**: `retry_handler` - `symfony` (TERM, default: Symfony decides, its failure transport keeps what
  it gives up on) or `nats` (NAK: NATS decides up to `max_deliver`, no failure transport, and an unrecoverable failure
  or a message that cannot be decoded is TERMed); a message that cannot be decoded is handled as Symfony's own transports handle it; in symfony mode,
  `retry_via: nak` NAKs with Symfony's retry delay instead of publishing the retry copy
  (see [docs/symfony_retry_via.md](docs/symfony_retry_via.md))
- **`retry_via: nak` and `max_deliver`**: the last delivery is the last one the consumer's own `max_deliver` allows,
  as the server reports it, not the option's; it is read at the first retry that needs it and kept for a minute
  (`consumersMaxDeliver()`)
- **Delayed messages on an interest stream**: `setup()` and a worker's first pull refuse `scheduled_messages` on a
  stream with interest retention where no consumer's filter covers the delayed subjects, since NATS would store none
  of the delayed messages (`assertTheStreamKeepsDelayedMessages()`)
- **Scheduled messages**: `scheduled_messages` flag, `DelayStamp` → NATS schedule headers; refused at `setup()` and
  at the send of a delayed message when the JetStream API level (ADR-44) of the JetStream the transport uses, read
  once per connection under the domain or prefix, is below 2 (NATS before 2.12), or, when it cannot be read, when
  the connected server's INFO version is before 2.12 (`schedulesUnsupportedByTheServer()`, #193); with
  `stream_max_age` N, a delay above N - 1 s is refused for an application's own message and cut to N - 1 s, with one
  warning, for Symfony's retry copy, as the stream would remove the waiting message first (`delayTheStreamKeeps()`, #218)
- **Per-message subjects**: `NatsSubjectStamp` overrides the topic per message; `additional_subjects` adds the patterns the stream and the one consumer cover (`filter_subjects`); retries go back to the subject a message arrived on (`NatsReceivedSubjectStamp`)
- **Option names**: an option that is not a `TransportOption` case (or `transport_name`) is refused, with the closest one
- **TLS/mTLS**: full TLS config options including client certificates
- **Authentication**: username/password, token, NKey (`nkey_seed`), JWT (`jwt` with `nkey_seed`, or `creds_file`: a
  `.creds` file read on every connect, so a rotated JWT is picked up without a restart), and either login with a
  signer service of the application instead of the seed (`nonce_signer` with `nkey` or `jwt`), which keeps the seed out of PHP
- **Serialization**: igbinary (default with fallback) or custom via `AbstractEnveloperSerializer`
- **Publish validation**: JetStream publish responses are parsed and validated
- **Connection checks**: a lost connection is dialled again; `ping_after_idle` PINGs a connection that sat idle, or that an operation failed on, before reuse, and before the NAK or TERM of a failed delivery
- **JetStream domains**: `jetstream_domain` (the JetStream of a leaf node's hub, `$JS.<domain>.API.`) or `jetstream_api_prefix` (another account's imported JetStream API), handed to the client's `jetStream()` in `connect()`; checked when built with the client's own `JetStreamApi::resolvePrefix()`
- **Inbox prefix**: `inbox_prefix`, the prefix of every inbox the client subscribes to (the request inbox and, from client 2.39.1, the pull inbox), for a user granted only `<prefix>.>` instead of `_INBOX.>`; handed to `NatsOptions::inboxPrefix` only when set, and checked when built (`assertInboxPrefix()`, a subject of non-empty tokens, not `resolvePrefix()`, which strips a trailing dot)
- **Timeouts**: `connection_timeout` (the dial), `request_timeout` (replies from the server), `max_batch_timeout` (pulls)
- **Duplicate protection**: the `deduplicate` option and `DeduplicationIdStamp`, sent as `Nats-Msg-Id`; with `reconnect: true`, `resend_on_reconnect` sends such a publish again on the recovered connection
- **Keepalive**: `messenger:consume --keepalive`, an in-progress acknowledgement queued from the signal handler

## Testing

### After every code change
```bash
composer test                    # PHPStan (level max) + fast unit tests
```

A change to a retry path comes with a Behat scenario on a real server and an example.

### Unit tests with coverage
```bash
composer test:unit               # Coverage report → clover.xml + coverage/
composer coverage:check          # Verify ≥ 90% statement coverage
```

### Unit tests stopped at random moments
```bash
composer test:unit:paused        # Fails a test that depends on how fast its process runs (in CI)
```

### Functional tests (require Docker)
```bash
composer test:functional:setup   # Install Behat dependencies (first time)
composer nats:start              # Generate the test TLS certs and NKey/JWT credentials, then start NATS in Docker
composer test:functional         # Run Behat scenarios
composer examples                # Run examples/*.php against the test NATS (needs nats:start)
composer nats:stop               # Stop NATS
```

### Key testing patterns
- Unit tests use `TestableNatsTransport` (overrides `connect()` to skip live NATS)
- `RuntimeTestableNatsTransport` allows injecting `JetStreamContext` and `NatsClient` test doubles via setters
- The unit suite runs on PHPUnit 11 to 13: PHP 8.2 installs 11, PHP 8.3 installs 12 and PHP 8.4 or later
  installs 13 (CI runs 11 and 13). Make a test double that sets no expectations with `createStub()`, not
  `createMock()`: PHPUnit 12 and later report a notice for a mock without expectations, and CI's PHP 8.5 job
  fails on it. Keep `createMock()` where the test checks calls, for example `expects(self::never())`.
- A unit test must not depend on how fast its process runs: a machine short of CPU pauses it for hundreds of milliseconds.
  Give an operation that has to succeed a budget it never uses up and only one that has to time out a short one, hold a
  recovery until the test releases it rather than for a time, and keep a bound on a duration far from what it normally
  takes. `composer test:unit:paused`, in CI, fails a test that breaks this.
- A pull's 503 has three causes: a missing consumer; a server that is going away, which answers 503 for a consumer it has
  already stopped, when it was released before nats-server 2.14.10 and 2.15.3: in the last moments of a graceful stop
  (NATS 2.15 takes about 10 ms for each durable consumer on a file stream) and for the whole grace period of lame duck
  mode (2.14.10 and 2.15.3 close the client connections before they stop JetStream and give no such 503); and, in a
  cluster, a change of the consumer's leader (#201). After a 503
  the transport asks the client why
  (`pullMetAServerGoingAwayOrALeaderChange()`, the client's `diagnoseNoResponders()`, `^2.29`, #106): a 404 or another
  JetStream error keeps the 503's reading as a missing consumer; the consumer (`ConsumerFound`) and `ServerGoingAway` (no
  answer, with the connection closed, being recovered or replaced, or in lame duck mode) are an empty batch, the consumer
  only until such pulls in a row have lasted three times `request_timeout`, when `get()` throws a `TransportException`
  naming the pull subject nothing serves (an account import without `CONSUMER.MSG.NEXT`, #216); `NoAnswer`
  is asked once more, as a question that arrives during a leader change goes unanswered, and twice keeps the 503's
  reading. The server refuses the question of a user who may not ask for consumer info at once,
  and the client watches the connection until `request_timeout` all the same; client 2.30.1 (#131) keeps to that with
  `reconnect: true` too, which `GracefulStopPullTest` checks with the real client and a held dial. A restart or lame duck scenario on CI that fails with
  `JetStream pull request ended with status 503` is a real failure now.
- A failed `get()` throws `TransportException` (#249): `get()` puts every `\RuntimeException` of `pull()` (the connection,
  `auto_setup`'s `setup()`, the check of the stream, the pull and its recovery) under it, with the same message and the
  exception as its previous one, since `ReceiverInterface` declares that type and the Worker's `cooldown_strategy`
  (Messenger 8.2) sits out no other. What `get()` asks the server before it decodes goes into `pull()`. An exception of
  the serializer, a `\LogicException` and an `\Error` are not wrapped. Test it with `assertGetFailedOver()`
  (`tests/Support/AssertsFailedGets.php`).
- A pull the server refuses for lack of permission is a `TransportException` naming the subject to grant (#130), from
  the `PermissionViolationException` of client 2.36.1 and later, and is no failure of the connection. 2.36.1 does not
  fail a pull that has received a message, nor see a refusal whose subject it cannot match to the pull's
  (ideaconnect/php-nats-jetstream-client#259). The plain test server's user `nopull` (`tests/nats/nats.conf`) may do
  everything but pull from a consumer named `worker`: `nats_pull_permission.feature` and `examples/refused-pull.php`
  use it. Its user `failure` may only publish to `fail.messages` and subscribe to `_INBOX.>`, the grants of a failure
  transport's own credentials: `nats_term.feature` uses it. Its user `own_inbox` may publish anywhere and subscribe only
  under `own_inbox.>`, a user limited to its own inbox prefix (#195): `nats_inbox_prefix.feature` and
  `examples/inbox-prefix.php` use it.
- No frame that waits on a Future takes it as a parameter (#115). With `zend.exception_ignore_args` off, the default
  without a php.ini, the trace of an exception raised in the event loop records the arguments of every frame waiting on
  it, so a Future taken as a parameter, holding that exception, makes a cycle only the cycle collector frees: one per
  empty pull in an idle worker. Pass a closure that starts the call, as `awaitOnConnection()` takes, never one that
  captures a Future made before it. A test of what such an exception leaves behind makes the exception in the event loop
  (`EventLoop::defer()`), as `testAFailedCallLeavesNoReferenceCycle` does: one passed to `Future::error()` is made before
  the wait, records no frame that waits on the Future, and passes on the broken code too.
- Behat step definitions and hooks are **attributes** (`#[Given]`, `#[When]`, `#[Then]`, `#[AfterScenario]`), and the
  Behat configuration is `tests/functional/behat.php`: Behat 4 reads neither doc-comment annotations nor YAML. The
  configuration is strict, so a scenario with an undefined step fails the run instead of being skipped.
- Mock `Future::complete()` / `Future::error()` for async return values
- `self::callback()` for complex assertion on method arguments (e.g., stream options arrays)

## Documentation Maintenance

### Test Coverage Map (`docs/TESTS.md`)
- Keep `docs/TESTS.md` up to date whenever tests are added, removed, or renamed.
- When a new feature is implemented, add it to the appropriate table with the tests that cover it.
- When a test method is renamed or deleted, update the corresponding entry.

### Changelog (`docs/CHANGELOG.md`)
- Every release must have an entry in `docs/CHANGELOG.md`.
- Follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) format.
- Add new items under `## [Unreleased]` as work progresses; move them to a versioned heading at release time.
- Categorize changes as Added, Changed, Fixed, Deprecated, Removed, or Security. Changes to the tests or CI alone go
  under `### Testing & CI`, and changes to the documentation alone under `### Documentation`, after the others.

### Feature Reference (`docs/symfony_retry_via.md`)
- The reference for `retry_via`: the terms, the three retry setups delivery by delivery, what the server does with a
  NAK, and what was measured.
- Update it when a retry path changes, or when a measurement of the server's behaviour does.

### PR Merge Documentation (`docs/PRs/`)
- When a contributor's PR is merged or its features are adapted, add a file to `docs/PRs/` named
  `PR-NNN-short-description.md`. The maintainers' own PRs and dependency updates need none: their issue, their
  description and the changelog entry hold what such a file would.
- Include: what the PR proposed, how the features were implemented, and which tests cover them.
- Land a PR with a merge commit, never a squash or a rebase: one commit per item stays readable and revertable, and a
  contributor's commits keep their ids, which is what marks their PR as merged when the work lands through another branch
  (#89 through #101). Bring `main` into a branch by merging it, for the same reason.
