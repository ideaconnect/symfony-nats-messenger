# Project Structure

Architecture and layout reference for `idct/symfony-nats-messenger` - a Symfony Messenger
transport that bridges Symfony's message bus to [NATS JetStream](https://docs.nats.io/nats-concepts/jetstream).

For day-to-day commands and conventions see [CLAUDE.md](CLAUDE.md) / [AGENTS.md](AGENTS.md).
For a human-friendly onboarding see [HUMANS.md](HUMANS.md).

## High-level picture

```
Symfony Messenger  ──dispatch──▶  NatsTransportFactory ──▶ NatsTransport ──▶ idct/php-nats-jetstream-client ──▶ NATS JetStream
   (Envelope)                       (DSN → instance)        (TransportInterface)        (amphp / Future)            (stream + pull consumer)
```

- **Symfony side:** the library implements `TransportInterface`, `MessageCountAwareInterface`,
  `SetupableTransportInterface`, `KeepaliveReceiverInterface`, `CloseableTransportInterface` and
  `ListableReceiverInterface`, so it plugs into `messenger:consume` (with `messenger:consume --keepalive`, Symfony
  has the transport tell NATS that a message is still in progress), `messenger:setup-transports`,
  `messenger:show`, the `messenger:failed:*` commands, the Worker's call of `close()` each time it stops (from
  Symfony Messenger 7.4.24 and 8.1.12 on) and the failure/retry machinery like any first-party transport.
- **NATS side:** every operation goes through the async `idct/php-nats-jetstream-client` (`^2.39.1`,
  amphp-based). Calls return `Amp\Future`; the transport resolves them synchronously with `->await()`
  because Symfony Messenger's transport contract is blocking.

## Directory layout

```
src/
├── IDCTNatsMessengerBundle.php                # Symfony bundle: auto-registers the factory + serializer services
├── NatsTransport.php                          # Core transport: send/get/ack/reject/setup/getMessageCount
├── NatsTransportFactory.php                   # TransportFactoryInterface - DSN scheme detection + instantiation
├── TypeCoercion.php                           # Safe mixed → int/float/string coercion (final, static)
├── EventListener/
│   └── AddUnrecoverableFailureStampListener.php # Tells nats mode whether every handler of a failed message failed for good
├── Options/
│   ├── NatsTransportConfiguration.php         # Immutable readonly value object of resolved settings
│   ├── NatsTransportConfigurationBuilder.php  # Parses DSN + options, validates, builds the NatsClient
│   ├── RetryHandler.php                        # Enum: SYMFONY (TERM) | NATS (NAK)
│   ├── RetryVia.php                            # Enum: COPY | NAK, how a Symfony retry reaches NATS
│   └── TransportOption.php                     # Enum of every recognized option key
├── Stamp/
│   ├── CopiedFromStreamStamp.php               # The stream and sequence a listed message with a deduplication id, or a listed decoding failure, was read from; ends the copy's Nats-Msg-Id, when it has one (sent)
│   ├── DeduplicationIdStamp.php                # The id JetStream deduplicates a message by (Nats-Msg-Id)
│   ├── ListedFromStreamStamp.php               # The stream sequence all()/find() read a message at; ack/reject delete it (not sent)
│   ├── NatsSubjectStamp.php                    # Publish one message to a chosen subject instead of the default
│   ├── NatsReceivedSubjectStamp.php            # The subject get() received a message on; retries go back to it
│   ├── ReceivedInNatsModeStamp.php             # Marks a delivery received in nats mode, with its token (not sent)
│   └── UnrecoverableFailureStamp.php           # Whether every handler of a failed delivery failed for good (not sent)
└── Serializer/
    ├── AbstractEnveloperSerializer.php         # Base encode/decode envelope wrapping + validation
    └── IgbinarySerializer.php                  # Default serializer (igbinary), falls back to PhpSerializer

tests/
├── bootstrap.php                               # autoloader + BypassFinals; takes Infection's file swap over in mutant processes
├── Support/
│   ├── AssertsFailedGets.php                   # what a failed get() throws: a TransportException over the failure (#249)
│   ├── ClientInjectedNatsTransport.php         # the transport with a client the test gives it, and a limit on pause()
│   ├── FaultInjectingNatsServer.php            # the scripted server behind a connection that fails the way a real one does
│   ├── MessengerTestKernel.php                 # a FrameworkBundle + Messenger kernel for tests that need a compiled container
│   ├── PhpProcess.php                          # runs a PHP script in a child process
│   ├── RttCountingNatsClient.php               # the real client, counting the transport's connection checks
│   ├── StrictHeaderNameSerializer.php          # a serializer that reads header names as strings under strict types
│   ├── SubscriptionLimitNatsServer.php         # a scripted server with a stream, a pull consumer and a subscription limit
│   └── TestNkeys.php                           # NKeys built when the tests run, so that no private key is committed
├── unit/                                       # PHPUnit 11 to 13 - fast, no live NATS required
│   ├── IDCTNatsMessengerBundleTest.php         # the bundle in a compiled kernel: factory discovery, the README serializer
│   ├── FunctionalSuiteConfigTest.php           # the Behat config fails the functional suite on undefined steps
│   ├── UnitSuiteConfigTest.php                 # PHPUnit deprecations and, on PHPUnit 13, notices fail the unit suite
│   ├── NatsTransportTest.php                   # send/get/ack/reject/setup/retry/count/scheduled
│   ├── NatsTransportFactoryTest.php            # scheme detection, transport creation
│   ├── MutationTestingBootstrapTest.php        # mutant processes can double final classes and load the mutant
│   ├── MutationTestingChecksTest.php           # the mutation canary and infection.log checks fail closed
│   ├── MutationTestingCommandsTest.php         # the Infection runs in composer.json write no GitHub annotations
│   ├── ComposerScriptsTest.php                 # composer test:functional runs past Composer's process timeout
│   ├── SubscriptionLimitPullTest.php           # pulls at the subscription limit, real client over a scripted server
│   ├── FailedGetTest.php                       # a failed get() is a TransportException, which a worker's cooldown_strategy sits out (#249)
│   ├── KeepaliveTimerTest.php                  # the timer that wakes the event loop while messages are handled, so --keepalive works with ext-event (#251)
│   ├── UnansweredPullTest.php                  # a pull the server never answered calls for a connection check
│   ├── GracefulStopPullTest.php                # a pull's 503 from a server going away or a change of the consumer's leader is an empty batch (#106, #201)
│   ├── ReconnectModeTest.php                   # reconnect: true, the real client over a connection that fails like a real one
│   ├── ListableReceiverTest.php                # all()/find() by stream sequence, a listed envelope deleted on ack/reject, its retry published (#217)
│   ├── RunTestsWithPausesTest.php              # composer test:unit:paused really stops the tests and keeps PHPUnit's exit code
│   ├── LoginCombinationsTest.php               # every combination of credentials: refused when built, or through the real client
│   ├── TestNkeysTest.php                       # the keys tests/Support/TestNkeys.php builds when the tests run
│   ├── EventListener/
│   │   └── AddUnrecoverableFailureStampListenerTest.php  # the stamp nats mode reads several handlers' failures by
│   ├── Options/
│   │   ├── NatsTransportConfigurationBuilderTest.php  # DSN parsing, validation, option merging
│   │   ├── SecretsInExceptionsTest.php                 # a failed build leaves no seed or password in its exception
│   │   └── NatsTransportConfigurationTest.php          # accessor coercion, defaults
│   └── Serializer/
│       ├── AbstractEnveloperSerializerTest.php
│       └── IgbinarySerializerTest.php
├── functional/                                 # Behat - requires a running NATS server (Docker)
│   ├── features/*.feature                      # setup, batching, consumer, nak, term, retry_via,
│   │                                           # retry_via_consumer_info, retry_copy, delayed, tls, mtls,
│   │                                           # stream_limits, nkey, jwt, token, pull_permission, ack_sync,
│   │                                           # auto_setup, deduplicate, idle_connection, keepalive, large_messages,
│   │                                           # leaf_node, max_deliver, reconnect, stream_placement, subjects, type_coercion,
│   │                                           # stream_metadata, inbox_prefix, failed_messages, account_import
│   ├── tests/Behat/NatsSetupContext.php        # all step definitions
│   └── src/, config/, bin/, public/            # a minimal Symfony app exercising the transport end-to-end
└── nats/                                       # Docker Compose + NATS configs + test TLS certificate generator
                                                # (nats-cluster*.conf: the three-server cluster "east" for the examples;
                                                # nats-jwt.conf: the server in operator mode; nats-token.conf: the server
                                                # with a token; auth/: the generator of the NKey and JWT credentials)
                                                # nats-import.conf: two accounts, the second importing the first's
                                                # JetStream API without the pull subject (#216)
                                                # consumer-info-proxy.php: drops consumer info requests (#127)

examples/                                       # Runnable scripts, one per behaviour (composer examples)
├── _bootstrap.php                              # shared setup: autoloader, server, stream, test cluster and docker helpers
├── _retry_via.php                              # shared by the examples that wire Symfony's retry listener: Symfony's Worker
                                                # with its retry and failure-transport listeners, and a record of one run
├── _signing-service.php                        # the process that holds the seed: used by external-signer and by the signer
                                                # scenarios of nats_nkey.feature and nats_jwt.feature
└── *.php                                       # send-and-consume, duplicate-protection, nats-retry, request-timeout, keepalive,
                                                # connection-checks, jwt-login, nkey-login, token-login, reconnect, cluster-failover,
                                                # handler-failing-during-failover, handler-succeeding-during-failover, nats-retry-on-a-cluster,
                                                # stream-placement, delayed-messages, retry-via-nak, retry-via-nak-edge-cases,
                                                # retry-via-nak-past-max-deliver, retry-via-nak-consumer-info, retry-via-nak-server-behaviour,
                                                # retry-via-nak-across-a-restart, retry-via-copy-or-nak,
                                                # nats-retry-several-handlers, retry-via-copy, nats-retry-backoff, external-signer,
                                                # serializer-exception, empty-body, refused-pull, inbox-prefix, creds-login, leaf-node,
                                                # stream-metadata, per-message-subjects

scripts/
├── run-examples.sh                             # runs examples/*.php, strict mode for CI
├── run-tests-with-pauses.php                   # composer test:unit:paused: the unit tests, stopped at random moments
├── check-mutation-canary.php                   # composer test:mutation:canary: mutants that change nothing all escape
├── check-mutation-log.php                      # composer test:mutation:check-log: no mutant killed by the harness
└── check-messenger-rejects-a-retry.php         # CI's lowest leg: the installed Symfony Messenger rejects a retried message

docs/
├── CHANGELOG.md                                # Keep a Changelog format
├── PROJECT_MEMORY.md                           # maintainer context, pitfalls and a dated snapshot for agents
├── TESTS.md                                    # Feature → test coverage map (kept in sync with the suite)
├── symfony_retry_via.md                        # Reference for retry_via: terms, the setups delivery by delivery, server facts
└── PRs/                                         # One file per merged/adapted PR (PR-NNN-*.md)
```

## Components

### IDCTNatsMessengerBundle
- A thin `AbstractBundle` (no semantic configuration) registering the library's services in the
  application container, each under one id, its class name: `NatsTransportFactory`, tagged
  `messenger.transport_factory`, and `IgbinarySerializer`, the README's `serializer:` value. An entry an
  application defines under the same id, as it had to before the bundle, replaces the bundle's. The
  serializer must keep that one id: Symfony 7.4+ wraps the serializer a transport names in a
  `SigningSerializer` once for each id in the transports' configuration, so a second id (an alias) would
  wrap it twice for the transport naming it, which could then never decode a message that must be signed.
- Symfony Flex enables the bundle automatically when the package is installed or updated (and leaves it
  in `config/bundles.php` on a downgrade); without Flex it is added to `config/bundles.php` manually. Manual service registration (the pre-bundle approach) keeps
  working alongside it.

### NatsTransportFactory
- Recognizes two DSN schemes: `nats-jetstream://` and `nats-jetstream+tls://` (see `supports()`).
- Creates `NatsTransport`, forwarding Symfony's resolved serializer. When no serializer service is
  configured for the transport, the transport builds its own default (see Serialization below).
- Holds no state; one factory is shared for all NATS transports.

### NatsTransport
The heart of the bridge. Responsibilities map almost 1:1 to `TransportInterface`:

| Method | What it does |
|--------|--------------|
| `send()` | Stamps a UUIDv4 `TransportMessageIdStamp`, serializes the envelope, publishes to the subject through `JetStreamContext::publish()`, which waits for the publish acknowledgement and throws `JetStreamException` on an error or an invalid acknowledgement. A `DelayStamp` (when `scheduled_messages` is on) is published to `{topic}.delayed.{uuid}` with `Nats-Schedule` headers. A `DeduplicationIdStamp` (added with `deduplicate`) is sent as `Nats-Msg-Id`. With `retry_handler=nats`, and with `retry_via=nak` when a NAK can carry the retry, the copy Symfony's retry sends is not published; the retry of a listed envelope always is, since no NAK can carry it. With `scheduled_messages`, a delayed send first refuses a server before NATS 2.12. The subject is the topic, a `NatsSubjectStamp`'s subject when the consumer reads it, or for Symfony's retry the subject the message arrived on. |
| `get()` | Pulls a batch via `fetchBatch(stream, consumer, batching, timeoutMs)`. A pull that found no messages (408, or 404) is an empty result. A missing consumer reports 503: `auto_setup` re-provisions it once, otherwise `get()` fails with it. A failure of the connection, of `auto_setup` or of the pull is Symfony's `TransportException` with the client's exception, or `setup()`'s, as its previous one, the type `ReceiverInterface` declares and a `cooldown_strategy` of Messenger 8.2 takes (#249); an exception of the serializer is not wrapped. A pull refused at the connection's subscription limit (the client's `SubscriptionLimitException`) fails with Symfony's `TransportException` naming the stream, the consumer and the limit, since the transport needs two subscriptions per connection (#76). Decodes each message and yields an `Envelope` carrying the JetStream reply token as its `TransportMessageIdStamp`, with `additional_subjects` the subject it arrived on as a `NatsReceivedSubjectStamp`, and in nats mode a `ReceivedInNatsModeStamp` with the same token, by which `AddUnrecoverableFailureStampListener` tells the deliveries whose failure nats mode reads (#125). |
| `ack()` | Sends JetStream ACK for the message's reply token; a listed envelope (`ListedFromStreamStamp`, read by `all()` or `find()`) is deleted from the stream by its sequence instead. A delivery whose retry copy `send()` left out is NAKed instead, with Symfony's delay under `retry_via=nak`. |
| `reject()` | Deletes a listed envelope by its sequence, as `ack()` does; otherwise delegates to `handleFailedDelivery()` → TERM (Symfony retry) or NAK (NATS retry). A delivery whose retry copy `send()` left out is NAKed, as in `ack()`. |
| `getMessageCount()` | Tries consumer info (`num_ack_pending` / `num_pending`), falls back to stream `state.messages`, then 0. |
| `setup()` | Creates the stream with configured retention/storage/replicas; if it already exists, reads the live config, merges subjects, and updates. The stream's subjects are the topic, any `additional_subjects` and, with `scheduled_messages`, `{topic}.delayed.>`. Then creates a durable **pull** consumer with explicit ACK / deliver-all and asserts it matches expectations. The consumer filters on the topic plus any `additional_subjects`; an existing consumer keeps the filters it has and gets the configured ones added. That union goes out as `filter_subjects` whenever it has more than one entry (a renamed topic too), as `filter_subject` otherwise; a JetStream before NATS 2.10 always gets `filter_subject` with the topic alone. Which JetStream holds the stream is read from the stream it returns, the create's reply or the stream as it exists before the update (`jetStreamPredatesFilterSubjects()`: `compression` in the config from 2.10 on), never from the connected server, which on a leaf node is not the hub; with `additional_subjects` such a JetStream is refused there, before the update and before the consumer (#212). With `scheduled_messages` it first refuses a server before NATS 2.12, which would ignore the stream's setting. |
| `all()` | `ListableReceiverInterface` (#217): one consumer info read gives the ack floor and the live filters; each filter is walked from floor + 1 with the leader's `STREAM.MSG.GET` (`getNextMessageForSubject()`, one request per message), the walks merged in stream order, lazily, up to the limit. The id is the stream sequence, in a `TransportMessageIdStamp` and a `ListedFromStreamStamp`; an envelope with a `DeduplicationIdStamp`, or whose message is a decoding failure, also gets a sendable `CopiedFromStreamStamp` (stream and sequence), which gives the copy a skip or a redispatch sends a `Nats-Msg-Id` of its own when the message has a deduplication id (#230, #232: a decoding failure's id may be inside its payload). Nothing about the consumer changes. |
| `find()` | Reads one message by its stream sequence (`getStreamMessage()`); null for an id that is no sequence, at or below the ack floor, no longer stored, or on a subject no filter takes. |
| `keepalive()` | `KeepaliveReceiverInterface`: queues an in-progress acknowledgement (`+WPI`) for the message's reply token, which restarts its `ack_wait`; Symfony's `$seconds` is not passed on. `messenger:consume --keepalive` calls it from a `SIGALRM` handler, where PHP cannot switch fibers, so it goes out the next time the event loop runs (#48). Nothing is dialled or checked first, and a transport without a connection sends nothing. An envelope `all()` or `find()` read from the stream was not delivered, so nothing is sent for it (#252). |
| `close()` | `CloseableTransportInterface`: ends the timer that wakes the event loop for `keepalive()` (#251), disconnects the client and forgets the connection's state, so the next operation dials again, and with `auto_setup` the next send or read runs `setup()` once more; a no-op when no connection was opened. The Worker calls it each time it stops, from Symfony Messenger 7.4.24 and 8.1.12 on. |

Cross-cutting behavior:
- **Lazy connection.** No socket is opened in the constructor. `jetStream()` calls `connectIfNeeded()`,
  which connects on first use and caches the `JetStreamContext`. Unless `reconnect: true`, the client runs
  with reconnect off, so a lost connection leaves it Closed; `connectIfNeeded()` then dials again on the
  next operation (#49). With `reconnect: true` the client recovers a lost connection itself and the transport
  steps back (`clientOwnsRecovery()`, `keptAfterFailedPing()`, `clientReconnectedSinceSetup()`, #81). A
  connection unused for longer than `ping_after_idle`, or one an operation just failed on (other than with
  a JetStream reply; a pull the server did not answer counts as a failure, and so does one refused at the
  subscription limit, since the server may close the connection right behind that error), is checked with
  a PING first and replaced when the server does not answer within `connection_timeout` (or
  `request_timeout`, when that is shorter); `keepalive()` skips the check.
- **Pull consumers, explicit ACK.** Messages are only considered processed once explicitly ACK'd;
  this is what makes `retry_handler` and shared-consumer load balancing work.
- **`scheduled_messages` on an interest stream.** `setup()`, before it writes the stream, and `get()`, before a
  worker's first pull, refuse a stream with interest retention where no consumer's filter covers the delayed
  subjects: NATS would store none of the delayed messages (`assertTheStreamKeepsDelayedMessages()`).
- **`retry_via: nak` and the consumer's `max_deliver`.** `send()` leaves Symfony's retry copy out, for `ack()` or
  `reject()` to NAK the delivery, only when the delivery is not the last one the consumer's own `max_deliver`
  allows; that limit is read from the server at the first retry that needs it and kept for a minute
  (`consumersMaxDeliver()`), not taken from the option.

### Options/ - configuration model
Configuration is resolved once, up front, into an **immutable** object:

```
DSN string + options array
        │  NatsTransportConfigurationBuilder::build()
        ▼
parse_url() → host/port/path/query/credentials
        │  merge:  method options  >  DSN query  >  DEFAULT_OPTIONS
        │  validate (positive/non-negative numbers, enums, non-empty strings, NATS name charset)
        ▼
NatsClient (idct/php-nats-jetstream-client) built with NatsOptions (TLS + auth)
        ▼
NatsTransportConfiguration  ← immutable, typed accessors apply clamping/unit conversion
```

- **`TransportOption`** is the single source of truth for option keys; `DEFAULT_OPTIONS` must have an
  entry for every case (enforced by `testDefaultOptionsCoversAllTransportOptionCases`). The builder refuses any
  other key but `transport_name`, which FrameworkBundle adds (`assertKnownOptions()`).
- **`NatsTransportConfiguration`** never returns raw option values - accessors normalize (e.g.
  `maxBatchTimeoutMs()` converts seconds→ms and clamps to ≥1, `streamMaxAgeSeconds()` clamps to ≥0).
- **`RetryHandler`** encodes the TERM-vs-NAK failure strategy.
- **`RetryVia`** chooses, in symfony mode, between publishing Symfony's retry copy and NAKing the delivery with
  its delay.

### Serializer/ - payload encoding
- `AbstractEnveloperSerializer` implements Symfony's `SerializerInterface` `encode()`/`decode()`,
  wrapping the `body`/`headers` envelope shape and validating that decode produces a real `Envelope`.
- Concrete serializers only implement `serialize()`/`deserialize()` for the raw format.
- `IgbinarySerializer` is the default (compact binary). If `ext-igbinary` is missing, the transport
  emits a notice and falls back to Symfony's `PhpSerializer`.
- ⚠️ Both default serializers `unserialize()` raw payloads - only safe on trusted subjects. For
  untrusted publishers, supply a JSON/Protobuf serializer. See the README Security section.

### TypeCoercion
A `final` class of pure, `public static` `mixed → int|float|string` helpers. DSN query params arrive
as strings (`parse_str`) while YAML config is already typed, and JetStream JSON responses are loosely
typed; this class centralizes safe casting so every call site behaves the same. Used by the transport,
the configuration, and the builder, and covered by its own unit tests plus a functional scenario. The
fields the client's own readers already type (a consumer's `max_deliver`, `filter_subjects` and
`replay_policy` and its `description`, and a stream's `retention`, `replicas` and `cluster`) come
through `ConsumerInfo::maxDeliver()`, `filterSubjects()`, `replayPolicy()`, `description()` and
`StreamInfo::retention()`, `replicas()`, `clusterName()` instead of this class, except in
`NatsTransport::filterSubjectsOf()`, which still reads a consumer's `filter_subjects` and
`filter_subject` through `TypeCoercion::stringValue()` (#129).

## Data flow examples

**Sending `new MyMessage()`**
1. `MessageBus::dispatch()` → Messenger routes to the NATS transport → `NatsTransport::send()`.
2. UUIDv4 stamp added → serializer encodes to `{body, headers}`.
3. `jetStream()->publish(topic, body, headers)->await()`: the client waits for the publish acknowledgement
   and throws `JetStreamException` on an error or an invalid acknowledgement.

**Consuming**
1. `messenger:consume nats_transport` loops `NatsTransport::get()`.
2. `fetchBatch(...)` pulls up to `batching` messages (bounded by `max_batch_timeout`).
3. Each message is decoded and yielded with its reply token, one with an empty body too; a server marker (an empty
   body with a `Nats-Marker-Reason` header) is TERMed instead.
4. Handler success → `ack()`; failure/exception → `reject()` → TERM or NAK per `retry_handler`; a delivery sent
   for retry is NAKed, with Symfony's delay under `retry_via=nak`.

**Setup**
1. `messenger:setup-transports` → `NatsTransport::setup()`.
2. `addStream(StreamConfiguration)`; on conflict, `getStream()` → merge subjects → `updateStream()`.
3. `addConsumer(ConsumerConfiguration)` (durable, pull, explicit ACK, deliver-all) → assert configuration.

## Dependency boundary

All NATS specifics live behind `idct/php-nats-jetstream-client` (namespace `IDCT\NATS\…`). This
library imports its `NatsClient`, `JetStreamContext`, `NatsMessage`, `NatsHeaders`, `Schedule`, the
`Models\*` value objects, the `Enum\StorageBackend`, and `JetStreamException`. The client is async
(amphp `Future`); this bridge is the synchronous adapter Symfony expects.
