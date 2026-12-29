# CLAUDE.md

Guidance for Claude Code (and other AI agents) working in this repository.
This file mirrors [AGENTS.md](AGENTS.md) (the cross-tool agent guide) and is the canonical entry point
for Claude Code. For architecture see [STRUCTURE.md](STRUCTURE.md); for human onboarding see [HUMANS.md](HUMANS.md).

## What this is

A Symfony Messenger **transport** for NATS JetStream. It implements `TransportInterface`,
`MessageCountAwareInterface`, `SetupableTransportInterface`, `KeepaliveReceiverInterface`,
`CloseableTransportInterface` and `ListableReceiverInterface`, bridging Symfony's message bus to
NATS via the async `idct/php-nats-jetstream-client` (`^2.39.1`, amphp-based). It ships
`IDCTNatsMessengerBundle` (auto-enabled by Flex), which registers the transport factory
and the igbinary serializer so projects need no manual wiring.

- **PHP:** `^8.2` · **Symfony:** `^7.3 || ^8` · **NATS:** `^2.9` (`^2.10` for `additional_subjects` and `stream_metadata`, `^2.12` for scheduled messages)
- Everything NATS-specific lives behind the `IDCT\NATS\…` client; this library is the synchronous adapter.

## Project memory

Read [docs/PROJECT_MEMORY.md](docs/PROJECT_MEMORY.md) when starting work for maintainer preferences,
the local client-library relationship, behavioral pitfalls, and a dated issue/environment snapshot.
Refresh changeable facts from source and GitHub before relying on them; update the memory when new
findings affect future work. This file remains the project instruction source, with AGENTS.md.

## Commands (prefer composer scripts over ad-hoc invocations)

```bash
composer install                 # install dependencies

composer test                    # PHPStan (level max) + fast unit suite - RUN AFTER EVERY CHANGE
composer analyse                 # PHPStan only
composer test:unit:fast          # PHPUnit only, no coverage
composer test:unit:paused        # PHPUnit, stopped at random moments: fails a test that depends on how fast its process runs
composer test:unit               # PHPUnit with coverage → clover.xml + coverage/ (HTML)
composer coverage:check          # enforce ≥ 90% statement coverage from clover.xml

composer nats:start              # generate the test TLS certs and NKey/JWT credentials, then start NATS in Docker (tests/nats/docker-compose.yaml)
composer test:functional:setup   # install Behat deps (first time only)
composer test:functional         # run Behat scenarios (needs nats:start)
composer examples                # run examples/*.php against the test NATS (needs nats:start)
composer nats:stop               # stop NATS
```

## Definition of done for a code change

1. `composer test` is green (PHPStan **level max**, all unit tests pass).
2. New behavior has unit tests; coverage stays **≥ 90%** (`composer test:unit` + `composer coverage:check`). They also pass
   `composer test:unit:paused`, which CI runs.
3. If transport wiring / Docker / NATS scenarios changed, run the functional suite
   (`composer nats:start` → `composer test:functional` → `composer nats:stop`).
4. Docs updated (see below).
5. A change to a retry path comes with a Behat scenario on a real server and an example.

## Conventions

- PHPStan **level max** must stay clean - no new baseline entries; fix the types instead.
- Keep PHPUnit metadata as **attributes** (`#[DataProvider]`, `#[Test]`), not doc-comment annotations
  (doc-comment metadata is deprecated in PHPUnit 11, removed in 12).
- The unit suite runs on PHPUnit 11 to 13: PHP 8.2 installs 11, PHP 8.3 installs 12 and PHP 8.4 or later
  installs 13 (CI runs 11 and 13). Make a test double that sets no expectations with `createStub()`, not
  `createMock()`: PHPUnit 12 and later report a notice for a mock without expectations, and CI's PHP 8.5 job
  fails on it.
- A unit test must not depend on how fast its process runs: a machine short of CPU pauses it for hundreds of milliseconds.
  Give an operation that has to succeed a budget it never uses up and only one that has to time out a short one, hold a
  recovery until the test releases it rather than for a time, and keep a bound on a duration far from what it normally
  takes. `composer test:unit:paused`, in CI, fails a test that breaks this.
- Behat step definitions and hooks are **attributes** (`#[Given]`, `#[When]`, `#[Then]`, `#[AfterScenario]`), and the
  Behat configuration is `tests/functional/behat.php`: Behat 4 reads neither doc-comment annotations nor YAML. The
  configuration is strict, so a scenario with an undefined step fails the run instead of being skipped.
- `TransportOption` is the single source of truth for option keys; every case needs a `DEFAULT_OPTIONS`
  entry in `NatsTransportConfigurationBuilder` (guarded by `testDefaultOptionsCoversAllTransportOptionCases`). The
  builder refuses any other key but `transport_name`, which FrameworkBundle adds (`assertKnownOptions()`), so an
  option a test or an example passes must be a case.
- Mark DSN/credential parameters with `#[\SensitiveParameter]`.
- Use `TypeCoercion` (static helpers) for `mixed → scalar` casting rather than ad-hoc casts.
- Match the surrounding style: typed properties, readonly value objects, rich doc-comments.

## Non-obvious behavior (read before changing the transport)

- **Async client, sync contract.** Client calls return `Amp\Future`; resolve them with `->await()`.
  Symfony Messenger's transport API is blocking.
- **No frame that waits on a Future takes it as a parameter (#115).** With `zend.exception_ignore_args` off, the
  default without a php.ini, the trace of an exception raised in the event loop records the arguments of every frame
  waiting on it, so a Future taken as a parameter, holding that exception, makes a cycle only the cycle collector frees:
  one per empty pull in an idle worker. Pass a closure that starts the call, as `awaitOnConnection()` takes, never one
  that captures a Future made before it. A test of what such an exception leaves behind makes the exception in the event
  loop (`EventLoop::defer()`), as `testAFailedCallLeavesNoReferenceCycle` does: one passed to `Future::error()` is made
  before the wait, records no frame that waits on the Future, and passes on the broken code too.
- **Lazy connection.** No socket opens in the constructor - `jetStream()` connects on first use, and dials
  again once the client has closed (unless `reconnect: true`, it runs with reconnect off, so a lost connection
  leaves it Closed). A
  connection unused for longer than `ping_after_idle`, or one an operation just failed on (not counting
  JetStream replies, but counting a pull the server did not answer), gets a PING first and is replaced if
  it goes unanswered. So does the NAK/TERM of a failed delivery (`reject()`, and `ack()` NAKing a left-out
  retry): the client reads the socket only while an operation waits for a reply, so a close the server sent
  during the handler is unread and a fire-and-forget write would be lost. Since client 2.28.0 the client sees
  such a close on a plain socket before it writes (ACK included); keep the PING for the close it cannot see,
  behind unread bytes (a TLS server's close_notify). `ping_after_idle: 0` turns these
  checks off, and `keepalive()` never pings or dials (it
  runs in a signal handler).
- **Reconnect mode (`reconnect: true`): the client owns recovery.** The transport leaves a Connecting client
  alone (no PING, no dial; the operation waits within its own budget), reads a failed PING by the client's state
  and reconnect count (recovering or already recovered: kept; the same connection silent: replaced; Closed:
  dialled again, which runs the client's attempt loop inline), verifies `auto_setup` provisioning again once the
  count moved and re-provisions once when the first publish after a reconnect gets 503 "No JetStream responder".
  The count is read only with the option on; mocked clients in the default-mode tests have no stats stub. The
  factory's optional logger reaches the client (the bundle passes `logger`); a reconnect that gives up logs the
  discarded buffer at error level. `409 Server Shutdown` and `409 Leadership Change` end a pull as an empty batch
  in both modes. `resend_on_reconnect` maps to the client's `resendJetStreamPublishOnReconnect` (a publish with a
  Nats-Msg-Id written again on the recovered connection); the builder requires `reconnect: true` with it and a
  configured `stream_duplicate_window` longer than `request_timeout`.
- **Logins with a signature.** `jwt` and `nkey` need a signer: the client throws before it writes the CONNECT without one, on
  every server. The transport has three sources of a signer: `nkey_seed`; `nonce_signer`, the id of a service of the
  application that implements the client's `NonceSignerInterface` (#105), which keeps the seed out of PHP (a KMS, an HSM,
  Vault, a sidecar); and `creds_file` (below). The bundle tags such a service `idct_nats_messenger.nonce_signer` by
  autoconfiguration and hands the factory a `tagged_locator` of that tag as its second argument (`$nonceSigners`); a
  transport constructed directly takes it as its fifth. The id is looked up when the transport is built, and the client
  gets the service itself, never a wrapper that looks it up at the first `sign()`. So the builder refuses `jwt` or `nkey`
  without a signer, a signer next to a username, password or token (a server with both kinds of users ignores them
  without a word), a seed next to `nonce_signer`, `nonce_signer` with neither `nkey` nor `jwt` (the client then signs
  nothing and sends no credentials), an id the locator does not have, no locator, a service that is not a signer, a blank
  or non-string seed or id, a seed that is not a user's, a `jwt` that does not have a JWT's three parts, and a credential
  after a second `?` or a `;` in the DSN query. With a seed `nkey` stays as an optional check of the seed's key; next to
  `nonce_signer` it names the key the signer signs with, as `NonceSignerInterface` has only `sign()`, so it must be a
  user's public key (`U` and 55 of `A-Z2-7`) and is passed on as it is. Word such a rule as "no signer", not "no seed".
  `creds_file` (#104) is the path of a `.creds` file and holds the whole login: it is refused next to `jwt`, `nkey`,
  `nkey_seed`, `nonce_signer`, a username, a password or a token, and checked when built.
  `Options\CredentialsFile` is the client's `jwtProvider` and its nonce signer, and gives both from **one read per
  CONNECT**: the provider's read keeps the seed for the `sign()` that follows and drops it there (a connect that fails
  before it signs, a server with no nonce in its INFO, leaves it until a later connect's read); a second read could pair
  one user's JWT with another's seed. Its errors name the option and the path and chain no exception of the client's
  `CredentialsParser`, whose frames hold the file's text. With `creds_file`, `get()` reads `User Authentication Expired`
  (on the exception or a previous one, as the client reports it as `Reconnect is disabled` too) as an empty pull while the
  JWT the file holds now has not expired (`pullEndedByAnExpiryTheFileRenewed()`); the failed pull has already armed the
  connection check. Not `Account Authentication Expired`, and not without `creds_file`. On each `composer test`
  `LoginCombinationsTest` refuses the 128 combinations of a user, token, `jwt`, `nkey`, seed, signer and `creds_file` when
  built, or sends them through the real client as a CONNECT; the other refusals are in the builder's tests,
  `CredsFileOptionTest` and `SecretsInExceptionsTest`, the container's part in `IDCTNatsMessengerBundleTest`, and the
  real logins are in `nats_nkey.feature`, `nats_jwt.feature` (a second process holds the seed for the signer,
  `examples/_signing-service.php`), `nats_token.feature` and the examples. Test keys are never committed (#9): the unit
  tests build theirs with `TestNkeys` (and `.creds` files with `TestCredsFiles`), and `tests/nats/auth/generate.sh` makes
  the servers' at `composer nats:start`. An option stored in
  `NatsOptions` proves nothing about a login, which is how `jwt` and `nkey` shipped unable to log in.
- **Pull consumers + explicit ACK.** A message is only "processed" once ACK'd. This underpins
  `retry_handler` and shared-consumer load balancing.
- **A failed `get()` throws `TransportException` (#249).** `get()` puts every `\RuntimeException` of `pull()` (the
  connection, `auto_setup`'s `setup()`, the check of the stream, the pull and its recovery) under Symfony's
  `TransportException`, with the same message and the exception as its previous one; a `TransportException` passes as it
  is. `ReceiverInterface::get()` declares that type, and with a transport's `cooldown_strategy` (Messenger 8.2) the
  Worker sits out only that type: any other exception ends it, and its other transports with it. So what `get()` asks
  the server before it decodes goes into `pull()`, whose own catches still see the client's types. Not wrapped: an
  exception of the serializer (the decode loop is outside `pull()`), a `\LogicException` or an `\Error`, which a
  cooldown would hide behind a warning, and what `send()`, `ack()` and `reject()` throw, where the Worker catches nothing.
- **`get()` reads JetStream 408 and 404 as an empty pull** (no messages); over any other code it fails. A
  missing consumer reports 503, not 404: with `auto_setup` it is re-provisioned once, otherwise `get()` throws.
  The client also reports a pull that got no answer before its own deadline as 408 ("No messages received
  within timeout"); that one makes the next operation PING first, since the server did not answer.
  A server released before nats-server 2.14.10 and 2.15.3 that is going away answers a pull with that same 503, from a
  consumer it has already stopped (#106): in the last moments of a graceful stop (NATS 2.15 stops each durable
  consumer on a file stream in about 10 ms), and for the whole grace period of lame duck mode (10 s by default), as it
  stops JetStream at once and keeps the connections; 2.14.10 and 2.15.3 close the client connections before they stop
  JetStream and give no such 503. So
  after a 503 the transport asks the client why (`pullMetAServerGoingAwayOrALeaderChange()`, the client's
  `diagnoseNoResponders()`, `^2.29`), which asks for the consumer while it watches the connection: a server that stays
  answers, and a 404 or another JetStream error keeps the 503's reading, while the consumer itself makes the pull an
  empty batch (#201) until such pulls in a row have lasted three times `request_timeout`, when `get()` throws a
  `TransportException` naming the pull subject nothing serves, as for an account import without `CONSUMER.MSG.NEXT`
  (#216); a server going away leaves the question unanswered (Server.Shutdown() drops
  JetStream API replies before it stops the first consumer, lameDuckMode() stops JetStream before it sends the `ldm`
  INFO) and closes the connection or announces lame duck mode: `ServerGoingAway`, an empty batch, and the next
  operation checks the connection first. `NoAnswer`, on a connection that stays, is asked once more: a cluster leaves a
  question unanswered while the consumer's leader changes, and answers the next one from the new leader (#201).
  `NoAnswer` twice (a user not allowed to ask for consumer
  info, whose question the server refuses at once and the client then watches the connection for until
  `request_timeout`), keeps the reading too, so a missing consumer is never hidden. Client 2.30.1 (#131) keeps that watch
  to `request_timeout` with `reconnect: true` as well: 2.30.0 returned only once the reconnect was over. The client, not the transport, ends the wait
  once the connection is closed, being recovered or replaced, or in lame duck mode. To reproduce lame duck mode in a
  test, signal the server from inside its container (`docker exec <c> kill -USR2 1`): `docker kill` marks the container
  stopped by hand, and docker then does not start it again under `restart: always`.
- **A pull refused at the subscription limit throws `TransportException`.** The transport holds two subscriptions
  per connection (the request reply inbox and the pull's inbox). At a limit of one, the client's
  `SubscriptionLimitException` (client `^2.27`) becomes Symfony's `TransportException` naming the stream, consumer
  and limit, in `fetchBatchMessages()`. The next operation still PINGs first: the server sends the same error when
  an account's limit is lowered and then closes the connection, so the error does not prove the connection is alive.
- **A pull refused for lack of permission throws `TransportException` (#130).** A user who may not publish to
  `$JS.API.CONSUMER.MSG.NEXT.<stream>.<consumer>` gets each pull refused with a permissions violation, the connection
  kept open. The `fetchBatch()` of client 2.36.1 and later throws `PermissionViolationException` for it as soon as it
  reads the refusal; before, it ended the pull as the 408 of an empty one, and `get()` returned nothing for ever.
  2.36.1 does not fail a pull that has received a message (it goes on to its usual end, and the next pull fails), nor
  see a refusal whose subject it cannot match to the pull's (a mapped subject, a name written with `\u` escapes:
  ideaconnect/php-nats-jetstream-client#259). `fetchBatchMessages()` turns it into a `TransportException` naming the
  stream, the consumer and `getSubject()`. It adds no check of its own: `awaitOnConnection()` rethrows the exception
  before it sets `checkBeforeNextUse`, so the next operation is subject only to the usual `ping_after_idle` check.
  The test server's user `nopull` (`tests/nats/nats.conf`) may do everything but pull from a consumer named `worker`;
  its user `failure` may only publish to `fail.messages` and subscribe to `_INBOX.>` (a failure transport's own
  credentials, `nats_term.feature`); its user `own_inbox` may subscribe only under `own_inbox.>`, for `inbox_prefix`
  (#195, `nats_inbox_prefix.feature`).
- **`setup()` create-then-update.** On a stream conflict it reads the live config, **merges** subjects,
  preserves server fields, and updates - it never blindly overwrites an existing stream. `stream_metadata`
  follows the placement options: each entry it names is set in the live `metadata` map, or removed from it when its
  value is null (which the placement options cannot do, and a DSN cannot say), every other entry stays (the server's
  `_nats.` ones included, which the builder refuses to set or remove), and a live map that PHP holds as a list goes
  out as a JSON object. NATS before 2.10 drops the field, so `setup()` refuses the option there
  (`metadataUnsupportedByTheServer()`): by the connected server's version first, and before it refuses a version
  before 2.10 by the JetStream API level, read once per connection with `scheduled_messages` (`jetStreamApiLevel()`),
  where 1 or more (2.11+) lets a leaf node of 2.9 through; 2.9 and 2.10 report none. After the write it compares the
  returned stream's `metadata` with the entries set (`assertTheStreamKeptItsMetadata()`), for a hub before 2.10
  behind a newer leaf node (#204). An existing consumer keeps its filters too: the configured ones are added to them,
  never written in their place, except on a JetStream before NATS 2.10, which gets `filter_subject` with the topic
  alone. That JetStream is told by the stream it returns, the create's reply or the stream as it exists before the
  update (`jetStreamPredatesFilterSubjects()`, `compression` in the config from 2.10 on), not by the connected
  server's version; with `additional_subjects` it is refused there, before the update and the consumer (#212).
- **Retry strategy:** `retry_handler=symfony` (default) → TERM (Symfony's failure transport retries);
  `retry_handler=nats` → NAK (NATS redelivers), and `send()` skips the copy Symfony's retry sends (a received
  envelope with a retry count), so Symfony's `max_retries` has no effect in nats mode. Nats mode TERMs what can
  never succeed: a failure Symfony marks as unrecoverable and a message that cannot be decoded; a failure transport
  is not for that mode (README). A HandlerFailedException is unrecoverable only when every exception it wraps
  directly is (#125): the bundle's `AddUnrecoverableFailureStampListener` (priority -101, after Symfony's copies) says
  so with an `UnrecoverableFailureStamp`, `false` included, and only without it does the transport go by the first
  exception, which Symfony's `ErrorDetailsStamp` names. The listener stamps only a delivery `get()` marked in nats mode
  with a `ReceivedInNatsModeStamp` holding the token of its `TransportMessageIdStamp`. In symfony mode,
  `retry_via: nak` (default `copy`) leaves that copy out as well, and the worker's `ack()` or `reject()` of the
  delivery NAKs it with the copy's `DelayStamp` delay (0 a plain NAK). A retry no NAK can carry is still
  published: a copy without its delivery token, and the retry of the last delivery `max_deliver` allows. `get()`
  adds `numDelivered - 1` to the retry count a message carries. With `nak` the builder refuses a positive
  `nak_delay` and `backoff`, and in nats mode it refuses any `retry_via`. See
  [docs/symfony_retry_via.md](docs/symfony_retry_via.md).
- **`retry_via: nak` follows the consumer's own `max_deliver` (5.9.1).** The last delivery, whose retry goes out as a
  copy, is the last one the limit the server enforces allows, not the option's: another configuration's `setup()`, or
  an option raised without one, leaves the two apart. `consumersMaxDeliver()` asks for the consumer at the first retry
  that needs it and again once the answer is a minute old (`CONSUMER_MAX_DELIVER_TTL`), follows a limit that is not
  the option's and logs that once. For a user who may not ask for consumer info the last value read, or the option,
  decides, logged once, and the consumer is not asked again on that connection. What any other failure of the read
  does is in the method's docblock.
- **A message that cannot be decoded is handled as Symfony's own transports handle it** (Doctrine, Redis, AMQP):
  only a `MessageDecodingFailedException` counts. From Symfony Messenger 8.1 on it becomes a
  `MessageDecodingFailedException` message (`decodingFailure()`, made through reflection so that PHPStan passes
  on 7.4 as well), as 8.1's `ReceiverInterface` asks; before 8.1 `get()` TERMs it and throws, which stops the worker
  (`messengerPassesOnDecodeFailures()`). Any other exception propagates with the message unsettled. Bartosz asked
  for this behaviour, not a logger that decides. Messenger 8.1.11 and later fail a thrown failure once, as
  unrecoverable; 8.1.0 to 8.1.10 retry it, which the delivery count keeps bounded with `nak`. The serializers turn
  every failure of their decoder, warnings included, into that exception, but not a warning or notice of the
  application's code that unserializing runs (a message's `__wakeup()`, an autoloader): that one goes to the error
  handler there was, and an exception that handler throws propagates as it is (#122). Which code raised it is read
  from the call stack (`raisedByTheDecoder()`), not from a file or line range.
- **`keepalive()` queues, never waits.** Symfony calls it from a SIGALRM handler, where fibers cannot switch,
  so it queues `inProgress()->ignore()`, which goes out the next time the event loop runs. With the `event` extension
  PHP runs that handler only once something wakes the loop, so `get()` starts an unreferenced timer of one second with
  an empty static callback before it yields its first message (`startWakingTheEventLoop()`, #251); `close()` and the
  destructor end it.
- **Duplicate protection:** a `DeduplicationIdStamp`, added on the first send with `deduplicate` or by the
  application, becomes `Nats-Msg-Id` = `<id>:<subject>:<retry count>`, plus `:failed:<receiver>` on a
  failure-transport copy, and last `:copy-of:<stream>:<sequence>` from the last `CopiedFromStreamStamp`. That stamp is
  sendable and `listedEnvelope()` adds it next to a `DeduplicationIdStamp` (#230) and to a decoding failure, whatever
  it carries (#232): the copy a skip of `messenger:failed:retry` or a redispatch sends of a listed message had a stored
  message's id, JetStream dropped it, and the delete of the original lost the message. A decoding failure's id may be
  inside its encoded payload, where the transport cannot read it, and the redispatch sends the decoded message with
  the failure's stamps. A worker of an older release cannot decode the stamp with `PhpSerializer`, so no other
  envelope gets it. A duplicate PubAck is not an error: it is the
  resend protection of #53 and #95. The subject is the resolved publish subject (the schedule target for a delayed
  message, not `{topic}.delayed.{uuid}`). JetStream deduplicates per stream, whatever the subject.
- **Serializers strip non-sendable stamps** (`NonSendableStampInterface`, such as the worker's `AckStamp`,
  which holds a closure) before encoding, as Symfony's own serializers do.
- **`scheduled_messages` on a stream with interest retention (5.9.1).** NATS stores nothing published to a subject no
  consumer's filter matches on such a stream, so every delayed message, Symfony's delayed retries included, would be
  lost with its publish acknowledged. `setup()`, before it writes the stream, and a worker, before its first pull,
  refuse the option there unless a consumer's filter covers `{topic}.delayed.<uuid>`
  (`assertTheStreamKeepsDelayedMessages()`); a process that only publishes is not checked, and a stream or consumer
  list the user may not read is logged once and let through.
- **Scheduled messages:** only when `scheduled_messages=true` does a `DelayStamp` route to
  `{topic}.delayed.{uuid}` with `Nats-Schedule` headers; otherwise the delay is ignored. A server before 2.12
  ignores the stream setting without rejecting it, so `setup()` and the send of a delayed message read the
  server's version from the connection and refuse (`schedulesUnsupportedByTheServer()`). A waiting delayed message is a
  message of the stream, so with `stream_max_age` N a delay above N - 1 s is refused for an application's own message
  and cut to N - 1 s, with one warning, for Symfony's retry copy (`delayTheStreamKeeps()`, #218).
- **Publish subject:** a `NatsSubjectStamp` (non-sendable) wins when the transport's consumer reads its subject
  (the topic, or a match of an `additional_subjects` pattern), as Symfony hands every transport a message is routed
  to the same envelope; then, for Symfony's retry, the subject `get()`
  recorded in `NatsReceivedSubjectStamp`, always (the consumer delivered it from there); then the topic. One
  rule, `isSymfonyRetry()`, says what a retry is for the subject and for the copy nats mode leaves out: a
  `ReceivedStamp` from the worker and a retry count above 0. A failure-transport copy has a retry count of 0
  (Symfony's listener appends a `RedeliveryStamp(0)`), so it goes to the topic without a stamp check; a message
  retried on the failure transport is a retry like any other.
  The consumer filters on the topic plus `additional_subjects`, and on the filters the live consumer had:
  `filter_subjects` whenever that union has more than one entry (a renamed topic too), `filter_subject` otherwise;
  a JetStream before NATS 2.10, by the stream it returns, always gets `filter_subject` with the topic.
- **Serializer security:** the default `IgbinarySerializer` `unserialize()`s payloads - unsafe on
  untrusted subjects. Don't weaken the README security warnings.
- **The bundle registers each service under one id, its class name.** An application's own entry under that id
  (the setup before the bundle) replaces the bundle's. Symfony 7.4+ wraps the serializer each transport names in
  a `SigningSerializer`, one for each service id in the transports' configuration, compared as strings. An alias
  next to the id it points to would wrap it twice for the transport that names the alias, and that transport
  could then never decode a message that must be signed (`RunCommandMessage`, any `sign: true` handler). Don't
  give the bundle's services a second id.

## Documentation maintenance (required, per AGENTS.md)

- `docs/TESTS.md` - update whenever tests are added, removed, or renamed (feature → test map).
- `docs/CHANGELOG.md` - Keep a Changelog format; add items under `## [Unreleased]` as you go.
- `docs/PRs/` - when a contributor's PR is merged or adapted, add `PR-NNN-short-description.md` (not for the
  maintainers' own PRs or dependency updates).
- `docs/symfony_retry_via.md` - the reference for `retry_via`: update it when a retry path changes, or when a
  measurement of the server's behaviour does.
- Keep README "Tested by:" references pointing at real test method names.

## Repository facts

- Default branch: `main`. Author commits as the repository owner, never as the agent.
- PRs land with a merge commit, never a squash or a rebase: one commit per item stays readable and revertable, and a
  contributor's commits keep their ids, which is what marks their PR as merged when the work lands through another branch
  (#89 through #101). Bring `main` into a branch by merging it, for the same reason.
- Tasks and findings are tracked as **GitHub issues** (`gh issue …`).
- CI matrix: PHP `8.2` and `8.5`; functional suite runs against plain / TLS / mTLS / operator-mode / token NATS in Docker.
  The PHP 8.2 leg runs the lowest client release, and a Symfony Messenger that rejects a message it sent for retry
  (7.4.0 in the unit tests, 7.4.21 in the functional test app); the PHP 8.5 leg runs one that acknowledges it.
  `scripts/check-messenger-rejects-a-retry.php` fails the lowest leg if that ever stops being so.
