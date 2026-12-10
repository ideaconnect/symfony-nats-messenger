# Project memory

Established on 2026-10-09 by reading both local repositories, transport source and tests,
Composer manifests, CI, changelogs, and the open GitHub issue lists. This is a durable starting
point for future sessions, not a replacement for source or current issue status.

## Maintainer context and scope

- Bartosz owns both this Symfony transport and its underlying `idct/php-nats-jetstream-client`.
- Transport checkout: `/home/bartosz/dev/idct/symfony-nats-messenger`.
- Client checkout: `/home/bartosz/dev/idct/php-nats-jetstream-client`.
- GitHub repositories: [transport](https://github.com/ideaconnect/symfony-nats-messenger) and
  [client](https://github.com/ideaconnect/php-nats-jetstream-client).
- The maintainer explicitly permits upgrading or improving the client when needed for transport
  work. Issues in both repositories are often solved together. Investigate the root cause in the
  appropriate library instead of treating the client as an unchangeable external dependency.
- Local `gh` is permitted; the maintainer also reports a linked GitHub connector. Use available
  capabilities, with `gh` as a practical option for repository and issue reads.
- This authorization does not make every upstream issue part of the current task. Avoid unrelated
  upgrades, releases, or edits. Follow the client's own `AGENTS.md` when working there and respect
  session filesystem permissions (the sibling checkout may need write approval).
- Preserve pre-existing work. At initial inspection, this repository had an untracked `promo/`;
  the client had several untracked planning/audit files, `.claude/`, `behat.yml`, `composer.lock`,
  and `promo/`. Recheck `git status` in both repositories before editing.
- Existing agent guidance says to author commits as the owner, never as the agent. Do not invent
  author identity. Tasks and findings are tracked in GitHub issues.

## Where knowledge already lives

| Reference | Purpose |
|---|---|
| [AGENTS.md](../AGENTS.md) | Project instructions and required checks/documentation |
| [CLAUDE.md](../CLAUDE.md) | More detailed agent conventions and transport pitfalls |
| [STRUCTURE.md](../STRUCTURE.md) | Architecture and repository layout |
| [HUMANS.md](../HUMANS.md) | Contributor onboarding |
| [README.md](../README.md) | Public behavior, options, retry/consumer strategies, security |
| [docs/TESTS.md](TESTS.md) | Feature-to-test map, examples, mutation testing caveats |
| [docs/CHANGELOG.md](CHANGELOG.md) | Releases and reasons for behavior changes |
| [docs/PRs/](PRs/) | Notes on previously adapted PRs |
| [docs/symfony_retry_via.md](symfony_retry_via.md) | Reference for `retry_via`: terms, the retry setups delivery by delivery, what the server does with a NAK |
| Client `AGENTS.md`, `README.md`, `TESTS.md`, `CHANGELOG.md` | Upstream workflow, APIs, coverage and changes |

Prefer source and manifests when documentation disagrees. For example, this transport now also
implements `KeepaliveReceiverInterface`, `CloseableTransportInterface` and `ListableReceiverInterface` (#217), and
includes a `Stamp/` directory and `StreamCompression` enum beyond the abbreviated AGENTS structure.

## Architecture and ownership boundary

`NatsTransportFactory` selects `nats-jetstream://` or `nats-jetstream+tls://` and constructs
`NatsTransport`. The configuration builder parses `/stream/topic`, merges method options over
DSN query parameters over defaults, validates them, and constructs a configured `NatsClient`.
`NatsTransportConfiguration` is an immutable readonly value object. Public PHP namespaces are
`IDCT\NatsMessenger\` here and `IDCT\NATS\` in the client.

The transport translates Symfony envelopes, stamps, retry semantics, and synchronous receiver
calls into client operations. Client methods return `Amp\Future`; transport calls normally
`await()` them. The client owns socket/TLS/authentication handling, protocol parsing, subscription
and request inboxes, JetStream API requests, publish acknowledgements, and acknowledgement tokens.

Start in these locations for a bug:

| Symptom | Transport entry point | Client entry point |
|---|---|---|
| Options, credentials or wrong units | `Options/NatsTransportConfigurationBuilder.php`, configuration accessors, `TypeCoercion.php` | `Connection/NatsOptions.php`, `Auth/`, `Transport/` |
| Send fails, duplicate or scheduled copy | `NatsTransport::send()`, `natsMessageId()`, `Stamp/DeduplicationIdStamp.php` | `JetStreamContext::publish()`, `Schedule.php`, request handling |
| Empty/missing batch or pull error | `get()`, `fetchBatchMessages()`, `recoverFromFetchFailure()` | `JetStreamContext::fetchBatch()`, guarded subscriptions in `NatsConnection` |
| Stale connection or failure recovery | `connectIfNeeded()`, `connectionUsable()`, `awaitOnConnection()` | `Core/NatsClient.php`, `Connection/NatsConnection.php`, connection states |
| Stream/consumer setup changes | `setup()`, stream update helpers, `resolveReplayPolicy()` | `JetStream/Configuration/`, API/model handling |
| Retry/ACK/keepalive | `reject()`, `sendNak()`, `ack()`, `keepalive()` | `ack()`, `ackSync()`, `nakWithDelay()`, `term()`, `inProgress()` |
| Serialization failure | `Serializer/AbstractEnveloperSerializer.php`, `IgbinarySerializer.php` | Header codec only if wire headers are involved |

The transport uses one-shot `fetchBatch()`, explicit ACKs, and `disconnect()`. It does not use
`PullConsumerIterator::handle()`, client graceful `drain()`, KeyValue, ObjectStore, or services.
Its builder turns pedantic mode off, and the client's automatic reconnect off unless the transport
option `reconnect: true` (5.7.0, off by default) turns it on. Assess upstream changes against
these actual paths; many iterator/drain issues have different preconditions, and reconnect issues
apply only with the option on.

## Behavior to preserve

- **Connections:** construction opens no socket. First use connects; a Closed client is dialled
  again. An idle connection (strictly longer than `ping_after_idle`), a failed operation, or the NAK/TERM of a
  failed delivery calls for an RTT PING before reuse. An unanswered PING causes replacement. The wait is bounded by
  `connection_timeout`, or the client's shorter `request_timeout`. `ping_after_idle: 0` disables
  idle and post-failure checks, but Closed-state recovery still applies. `close()` resets the
  connection and provisioning state; the same transport remains reusable.
- **Default mode** (`reconnect: false`; decided in #81, kept in #95 and client #249): Symfony owns
  recovery. The operation that meets a lost connection fails with the client's exception and the
  transport sends nothing again; the next operation checks the connection and dials. A worker exits on
  a failed pull, ACK (`ack_sync` included) or retry copy, its supervisor starts a new one, and the
  message comes back after `ack_wait`. Do not add a resend of a failed write in this mode: a worker that
  should outlive the loss of its server is what `reconnect: true` is for (`resend_on_reconnect` requires
  it). The PING before a failed delivery's NAK/TERM is a check before the write, not a resend.
- **Reconnect mode** (`reconnect: true`, 5.7.0, #81): the client owns recovery. A Connecting
  client gets no PING and no dial; the operation waits within its own budget. After a failed
  PING, the client's state and reconnect count decide: recovering or recovered is kept, the same
  connection silent is replaced, Closed is dialled (running the client's attempt loop inline).
  With `auto_setup`, provisioning is verified again once the count moved, and a first publish
  after a reconnect that gets 503 "No JetStream responder" re-provisions once and republishes.
  The count is read only with the option on; default-mode mocks have no stats stub. An ACK/NAK/
  TERM whose write meets the dead socket is buffered and returns at once from client 2.27.1
  (#244), hence the `^2.27.1` floor since 5.7.1. The factory's optional PSR-3 logger reaches the
  client; the bundle passes `logger` on Monolog's `messenger` channel. Since 5.8.0 the floor is `^2.28`:
  client 2.28.0 asks the socket transport, before a publish or request write, whether the server already
  closed the connection (`PeerCloseAwareTransportInterface::peerClosed()`, a MSG_PEEK; client #252) and
  treats a yes as a failed write, so the ACK of a handled message and Symfony's retry copy written after a
  server stopped during the handler go out on the recovered connection (reconnect on) or fail with
  "Reconnect is disabled" (off), instead of vanishing. A close behind unread bytes (TLS close_notify,
  a WebSocket Close frame) is still invisible to it, which is why the PING before a failed delivery's
  NAK/TERM stays (with reconnect off it also dials another server, where the client would fail the NAK).
  The transport option `resend_on_reconnect` (5.8.0, off) maps to the client's
  `resendJetStreamPublishOnReconnect` (#249): a publish with a Nats-Msg-Id is written again once the
  connection its frame went out on is replaced; the builder requires `reconnect: true` and a configured
  `stream_duplicate_window` longer than `request_timeout`. Measured 2026-11-04 on the test cluster
  (nats 2.15.1, client 2.28.0, Messenger 8.1.10, the handler `docker stop`ping the worker's server): with
  reconnect on, both retry modes carry on and nothing is lost or handled twice (retry copy stored 0.3 s
  after the first delivery, NAK effective after nak_delay, ACK delivered); with reconnect off an ACK or
  retry copy ends the worker at once and the message returns after ack_wait, while nats mode's NAK still
  carries on through another server.
  History (#95, before 2.28.0):
  a handler failing while the worker's server goes away ended the worker in symfony mode:
  Symfony's retry send is a request whose reply the lost connection cannot bring, so it timed out (#95, README
  "A Handler Failing During the Loss"; measured 2026-11-01, nats 2.15.1, client 2.27.2). #95
  analysed a transport re-publish after the timeout (misfires on a slow but connected leader with
  409 err_code 10158, doubles the wait with no server to fail over to) and pointed at the client
  instead: ideaconnect/php-nats-jetstream-client#249, merged in its #251 (`58106f4`, 2026-11-02,
  released in 2.28.0), adds the opt-in `NatsOptions::$resendJetStreamPublishOnReconnect` (off by
  default): a publish with a `Nats-Msg-Id` goes out again once the connection its frame went out on
  is replaced. On the test cluster (2.15.1) a publish right after the leader's `docker stop` was
  stored 0.01 s later with it, and timed out after 10 s without it. In nats mode the NAK at that moment did not take effect
  (redelivery after `ack_wait`) up to 5.7.1. Cause (measured 2026-11-02, nats 2.15.1, client 2.27.2): the
  client reads the socket only while an operation waits for a reply, so a close the server sent during the handler
  stays unread (the socket sat in CLOSE-WAIT, the client reported Open 1.5 s after `docker stop`), and a write that
  waits for no reply (ACK, NAK, TERM, WPI) is taken by the socket and lost; #244's buffer only catches writes that
  fail. Since 5.8.0 `reject()` and `ack()`'s NAK of a left-out retry arm `checkBeforeNextUse` first, so a PING reads
  the close and the NAK/TERM goes out on the recovered or newly dialled connection. The ACK of a handled message
  stays unchecked by the transport (no round trip per message); client 2.28.0 covers it on plain sockets.
- **Pull status:** 408 is empty; 404 is historically empty. A missing consumer normally gives 503,
  and deletion during a pull can give 409. With `auto_setup`, 404/409/503 cause one provisioning
  attempt and one retried pull; repeated 409/503 propagate. Since 5.7.0, `409 Server Shutdown`
  (which also checks the connection next time) and `409 Leadership Change` are empty batches in
  both modes, on the first and the retried pull; other 409s keep the handling above. Since #106 a 503, on
  either pull, is first diagnosed by the client (`pullMetAServerGoingAwayOrALeaderChange()` calls
  `diagnoseNoResponders()`, client `^2.29`, which asks one CONSUMER.INFO while it watches the connection): a 404 or
  another JetStream error keeps the handling above; `ServerGoingAway` (no answer, with the connection closed, being
  recovered or replaced, or its server in lame duck mode) is an empty batch and checks the connection next time;
  `NoAnswer`, on a connection that stays, is asked once more (#201: a cluster drops a question that arrives while the
  consumer's leader changes); the consumer (`ConsumerFound`), from either question, is an empty batch without
  provisioning until such pulls in a row have lasted three times `request_timeout`, when `get()` throws a
  `TransportException` naming the pull subject nothing serves (#216: an account import without `CONSUMER.MSG.NEXT`
  idled for ever); `NoAnswer` twice keeps the handling above too (a user allowed to pull but not to ask for consumer info
  must not poll a missing consumer forever) and checks the connection next time. The client's own unanswered-pull
  deadline is also a JetStream 408, distinguished by the prefix `No messages received within
  timeout`. It triggers a check next time. A server-answered empty pull counts as connection use.
- **Delivery identity:** outgoing `TransportMessageIdStamp` is a UUID; incoming it holds the
  JetStream reply/ACK subject. ACK, reject and keepalive depend on that incoming token. Messages
  without it are skipped; empty payloads are TERMed to avoid an endless poison-message loop.
  A decode failure (a `MessageDecodingFailedException`) is handled as Symfony's own transports
  handle it (5.10.0): from Symfony Messenger 8.1 on it becomes a decoding-failure message; before
  8.1 `get()` TERMs it and throws. Any other serializer exception propagates unsettled. Nats mode
  TERMs a decoding-failure message when it is settled. Received headers with integer array keys are omitted before decode.
  The serializers make a decode failure of the decoder's own warnings only: the outermost `igbinary_unserialize()` or
  `unserialize()` call's, and those of code running on the serializer object. A warning of code the parser runs
  (`__wakeup()`, `__unserialize()`, an autoloader) or of a codec helper of another object goes to the error handler
  there was, whose exception propagates as it is (#122; 5.10.0 converted them all and TERMed such messages). A file
  and line check of `deserialize()` was tried and rejected: an override calling `parent::deserialize()` and a closure
  autoloader declared in `deserialize()` defeat it.
- **Retry ownership:** default `retry_handler=symfony` sends TERM; Symfony owns retries and the
  failure transport. `retry_handler=nats` sends NAK, optionally delayed; `send()` suppresses
  Symfony's retry copy when it carries `ReceivedStamp` and a positive retry count. NATS owns
  redelivery through `nak_delay`, `backoff`, `max_deliver`, etc. Publishing both copies formerly
  multiplied failures (#47). Symfony delay stamps only take effect with scheduled messages on.
  The worker settles a delivery it sent for retry with `reject()` up to Messenger 7.4.21/8.1.9
  and with `ack()` from 7.4.22/8.1.10 on (symfony/symfony#67038). `send()` therefore remembers
  the delivery token of a suppressed copy (a `WeakMap` by message) and `ack()` NAKs that one
  delivery; an ACK there lost the message (#90). Any code path that settles a received message
  must keep both Messenger lines in mind. The first copy left out logs a warning, once per transport object,
  that Symfony's retry strategy is on (#94), through the logger the transport now keeps besides handing it to
  the client; it parses no configuration, and with `max_retries: 0` it fires only for a
  `RecoverableExceptionInterface`, which Symfony retries whatever `max_retries` says.
  In symfony mode, `retry_via: nak` (5.9.0, #113) uses the same machinery for Symfony's own retries: the copy is
  left out, its `DelayStamp` delay is remembered with the delivery token, and the worker's `ack()` or `reject()`
  NAKs the delivery with it. `get()` then sets the retry count to the count the message carries plus
  `numDelivered - 1`. A retry no NAK can carry is published instead: a copy without its delivery token, and the
  retry of the last delivery `max_deliver` allows, after which NATS redelivers nothing. A NAK with a delay holds a
  `max_ack_pending` slot, survives a server restart, and gets `backoff[n] - backoff[0]` added by the server, which is
  why the builder refuses `backoff` and a positive `nak_delay` with it (`docs/symfony_retry_via.md` has the
  measurements). NATS 2.9.25 was seen to report a redelivery as delivery 1 when the NAK's delay equals the pull's
  expiry, about 1 message in 5: the retry count is then one too low once.
- **Several handlers in nats mode (#125):** a `HandlerFailedException` is TERMed only when every exception it wraps
  directly is unrecoverable, as Symfony's retry listener decides; a mix is NAKed in either order. `reject()` sees only
  the envelope, so the bundle's `AddUnrecoverableFailureStampListener` adds an `UnrecoverableFailureStamp` (`true` or
  `false`, not sendable) at priority -101, after Symfony's retry (100) and failure-transport (-100) listeners took their
  copies: at 0 an `InMemoryTransport` without a serializer kept it on its failure copy. Without the stamp the
  `ErrorDetailsStamp`, which names the first exception only, decides, as long as Symfony requested no retry; a retry
  Symfony requested is NAKed in place of its copy whatever the first exception. The listener classifies only a delivery
  `get()` marked in nats mode with a `ReceivedInNatsModeStamp` whose token is the envelope's last
  `TransportMessageIdStamp`: other receivers' envelopes stay as they are, and so does an in-memory copy of a nats-mode
  delivery, which keeps the marker but gets an id of its own. A custom transport that stores the envelope as it is and
  returns it without an id of its own (Symfony makes the id optional) keeps both, so a failure of that copy in another
  worker gets the stamp too; harmless to NATS, which settled the delivery already, and the README says such a
  transport drops non-sendable stamps at the handoff or assigns its own id. In a test, two anonymous closures for one
  message are one handler to Symfony: `HandlersLocator` skips a handler whose name (`Closure`) it has seen, so give
  each a `HandlerDescriptor` with its own `alias`. A test of the retry path proves that Symfony's retry ran (the example
  reads `willRetry()` after the retry listener, Behat counts the transport's warning that the retry strategy is on):
  the advisories and runs come out the same when it does not.
- **A `DispatchOnFailureStamp` in nats mode (Symfony Messenger 8.2, #154):** Symfony's `DispatchOnFailureListener`
  (`WorkerMessageFailedEvent`, priority 0) dispatches the stamp's failure message whenever `willRetry()` is false,
  and reads nothing else. In nats mode with `max_retries: 0` that is every failed delivery; with retries left on,
  only an unrecoverable failure; with `retry_via: nak`, the delivery Symfony gives up on. It then adds a
  `SentToFailureTransportStamp` to the envelope the worker settles, which the transport reads only for the
  `Nats-Msg-Id` of a send (`src/NatsTransport.php:549`). A subscriber that gave nats mode one failure-transport
  copy by adding that stamp to the earlier deliveries (the README's sketch) would not hold this listener back.
- **Scheduled messages need a server that has them:** NATS before 2.12 ignores the stream's `allow_msg_schedules`
  setting without rejecting it, so up to 5.8.1 `setup()` succeeded there and every delayed message was stored on
  `<topic>.delayed.<uuid>` and never delivered (measured on 2.9.25, 2.10.29 and 2.11.17). The client's
  `UnsupportedFeatureException` only comes from a server that rejects the setting, so the transport asks the
  JetStream API level (`accountInfo()->apiLevel`, client 2.37.0, ADR-44) through its own context, once per connection
  (`schedulesUnsupportedByTheServer()`, #193), and refuses in `setup()` and in the send of a delayed message below
  level 2. Up to 5.12.2 it read `serverInfo()->version`, the leaf node's release on a leaf node; that version still
  decides when the level cannot be read (a refusal for the connection, other failures for one call), and a server
  that gives no version, or one that cannot be read, is then let through.
- **Consumer filters on a JetStream before NATS 2.10:** it ignores `filter_subjects` and leaves the consumer without a
  filter, reading the whole stream (#112; measured on 2.9.25 with client 2.30.1, while 2.32.0 and later refuse the
  request before sending it). `setup()` tells such a JetStream by the stream it returns, the create's reply or the
  stream as it exists before the update: from 2.10.0 on its config has `compression` (#212). It refuses
  `additional_subjects` there, before the update and before the consumer (a new stream is created first), and
  otherwise sends `filter_subject` with the topic, which 2.9.25 takes as a change of the filter. On 2.10 and later it
  writes the union of the configured filters and the live consumer's, with or without the option (#111, PR #100). Up
  to 5.16.0 the connected server's version decided, which on a leaf node under `jetstream_domain` is the leaf node's.
- **Keepalive:** Symfony invokes it from SIGALRM. It queues `inProgress()->ignore()` without
  awaiting, pinging, or connecting, because a signal handler cannot switch fibers (#48).
  The event loop must run for the queued write to leave. Plain blocking PHP work therefore
  still needs an `ack_wait` long enough to cover the handler. From Messenger 8.1.12 on (8.2 included), the
  Worker reads the whole pull before it handles the first message, so the alarm also covers the messages of
  that pull still waiting for their turn; before, it covers only the message being handled, which still needs
  `batching: 1` or an `ack_wait` longer than a whole pull. A stop inside a pull (`--limit`, a stop signal)
  settles only the message in hand: the Worker never registers the rest for keepalive, or clears them from its
  own bookkeeping once it stops, so none of them is ACKed, NAKed, TERMed or kept alive, on any release.
- **Deduplication:** `deduplicate` adds a sendable `DeduplicationIdStamp` before encoding.
  An application-supplied stamp works with the option off too. Wire ID is
  `<id>:<subject>:<retry count>`, plus `:failed:<original receiver>` for a failure copy. The subject is
  the resolved publish subject (topic, `NatsSubjectStamp`, or the received subject on a retry; the
  schedule target for a delayed message, never `{topic}.delayed.{uuid}`). JetStream deduplicates per
  stream; subject and original receiver prevent legitimate copies being dropped.
  Automatic stamps cannot deduplicate a newly constructed envelope after an uncertain publish;
  applications must retain a stable ID for that. The 5.4.1 ID change matters in rolling upgrades.
- **Scheduling:** enabled positive delays publish to `{topic}.delayed.{uuid}`, with `Nats-Schedule`
  and target headers. Round up to the next whole second to avoid early delivery. Setup manages
  `{topic}.delayed.>` and `allow_msg_schedules`; disabling scheduling removes that transport's
  pattern and clears the flag where it existed. Requires NATS >= 2.12.
- **Provisioning:** create first, then fetch existing configuration on a JetStream create failure
  and merge/update when it exists. Do not string-match server conflict wording. Preserve unknown
  fields and existing subjects. Storage, retention and an existing consumer's replay policy stay
  at their live values. Existing deny-delete/deny-purge cannot be undone. Preserve replicas when
  not configured. The four older retention limits are authoritative, including clearing them;
  newer `max_msg_size`/`max_consumers` are preserved unless configured. Clamp inherited duplicate
  windows to finite max age; encode empty `metadata`/`consumer_limits` as objects. Older NATS
  versions reject some updates that newer ones accept. An existing consumer's `metadata` and `description` go back as
  the lookup for its replay policy reported them (#145): nats-server replaces a durable consumer's whole configuration
  with the request, so up to 5.10.1 every `setup()` cleared both (measured 2026-11-26 on 2.10.29 and 2.15.3, on one
  server and on the test cluster with three replicas). A decoded map named `0`, `1`, ... goes as an object and an empty
  one not at all: the server refuses a JSON list there (`invalid JSON`, on both versions).
- **Serialization:** strip `NonSendableStampInterface` before encoding (#46); worker `AckStamp`
  contains a closure. A custom serializer takes precedence; otherwise choose igbinary if installed
  or `PhpSerializer` with a warning. Both defaults deserialize PHP objects and require trusted
  subjects. Keep the documented security guidance intact.
- **NKey and JWT (#89):** `nkey_seed` builds the client's `NkeySeedSigner`, and the public key sent is derived from
  it. Only null means no seed. A blank or non-string value, an invalid seed and a seed that is not a user key are refused
  at build, as are a username, password or token next to it (a server with both kinds of users ignores them without a
  word) and `jwt` or `nkey` without a signer (the client throws before the CONNECT without one, on every server, and for
  a bearer JWT too, though the server would not check the signature). So are a `jwt` without a JWT's three parts, which the
  CONNECT would carry to the server, and a credential after a second `?` or a `;` in the DSN query, which `parse_str()`
  leaves in the value of the option before it. `nkey` stays as an optional check: it must equal
  the derived key, its error prints the derived key and never the value. The seed is unset from the option map once the
  signer exists. Keep the client's exception out of `previous`: its frames hold the seed, and the client marks nothing.
  Every parameter on the build path that holds the DSN, the options, a credential or one value of them is
  `#[\SensitiveParameter]`, guarded by reflection in `SecretsInExceptionsTest`. Not fixed, in the client: `NkeySeedSigner`'s `secretKey` prints in a
  dump and its first 32 bytes are the seed; its frames and `encodeConnect`'s are unmarked; the wording of a seed on a
  server with no nonce, which `reconnect: true` retries for about 43 s. Real logins run in the functional suite and
  the examples: NKey on `nats`, `nats-tls` and `nats-mtls`, JWT on `nats-jwt`, token on `nats-token`, also across a restart
  for NKey and JWT. On every `composer test` the 128 combinations in `LoginCombinationsTest` are refused when built, or go
  through the real client as a CONNECT that carries them. Measured by hand, not in the suite: cluster failover with a seed, a JWT that expires under a worker.
  A scenario that restarts a server must wait for the worker's connection first, as `I start a messenger consumer expecting
  :count messages` does: on CI's runners the console boots after the restart begins, so without the wait nothing reconnects
  and the scenario proves nothing, while a local run looks fine. That step used to pause 300 ms after the connection, to
  stay out of the 503 of a graceful stop of NATS 2.15 before 2.15.3 (a worker whose pull ended less than `--sleep` into
  its iteration waits right into it); since #106 the transport reads that 503 as an empty batch and the pause is gone,
  so the scenarios run into that moment as a worker would, on a server released before 2.14.10 and 2.15.3 (those two
  close the client connections first and leave no such moment).
  Docker's CLI takes about 180 ms to reach the server here, through this machine's long PATH, and about 20 ms on
  CI, which hides this: to rehearse, call Docker's API directly and boot the worker at a random phase of the step's poll.
- **External signer (#105):** `nonce_signer` names a service of the application that implements the client's
  `NonceSignerInterface`, so the seed stays out of PHP. The bundle autoconfigures the interface with the tag
  `idct_nats_messenger.nonce_signer` and gives the factory a `tagged_locator` of it (`$nonceSigners`, also the 5th argument
  of the transport and the 4th of `build()`); the id is looked up when the transport is built and the client gets the
  service itself. The autoconfiguration is registered in the bundle's `build()`, not in `loadExtension()`: an extension's
  container is merged into the application's after the kernel's own `build()`, and `merge()` refuses an interface that is
  autoconfigured on both sides, so in `loadExtension()` it broke an application that autoconfigures the interface itself.
  Another bundle that does it in its extension is still refused there (`IDCTNatsMessengerBundleTest`). The interface
  has only `sign()`, so next to it `nkey` names the user's public key and is passed on as
  it is (a user's key only), or is left out next to a `jwt`. Refused at build: no `nkey` and no `jwt`, a seed, user,
  password or token next to it, an unknown id, no locator, a service that is not a signer. An application's own factory
  entry replaces the bundle's and must pass the locator itself. Measured for the README with client 2.35.0: a signer has
  the server's authorization timeout (2 s by default) to answer, and a slower one fails with a client error that does not
  name it. Not in the suite: the timings, a reconnect, a signer that throws.
- **Stats:** consumer `num_pending + num_ack_pending`, falling back to stream messages and then 0.
  Stream count can include already acknowledged messages; outage and empty queue both read as 0.
  A failed initial connection gets one dial attempt, not a second for the fallback (#54).
- **No frame that waits on a Future takes it as a parameter (#115, PR #114).** With `zend.exception_ignore_args` off,
  the default without a php.ini (the official `php:*` images load none), the trace of an exception raised in the event
  loop records the arguments of every frame waiting on it. When `awaitOnConnection()` took the Future, each empty pull
  (408) left a cycle of about 37 objects and 13 KB that only the cycle collector frees, about 0.8 MB a minute in an idle
  worker, and every failed publish, ACK, NAK, TERM, message count or setup call left one too. It now takes a closure
  that starts the call, run before its `try`, so a refused dial still arms no connection check. A closure that captures a
  Future made before the call, or a helper that takes the Future as a parameter, brings the cycle back; the row per
  operation in `testAFailedCallLeavesNoReferenceCycle` catches either. Such a test makes the exception in the event loop
  (`EventLoop::defer()`): one passed to `Future::error()` is made before the wait and passes on the broken code too.
  Known and left alone: an unanswered PING's `TimeoutCancellation` leaves one cycle (99 objects) per connection that
  stopped answering, which is then replaced. Measurements: `docs/PRs/PR-114-empty-pull-reference-cycle.md`.
- **Symfony's Worker, not this transport, decides when it closes a receiver and when it reads a whole pull before
  handling the first message of it** (#140). Run, with a stubbed `JetStreamContext` and Symfony's Worker over this
  transport: 7.4.0, 7.4.24, 8.1.11 and 8.1.12. Read from the tagged `Worker.php`: v7.4.23, v8.0.8, v8.0.15 and
  v8.2.0-RC1.

  | Symfony Messenger | closes its transports when it stops | reads the whole pull first |
  |---|---|---|
  | 7.4.0 to 7.4.23, the 8.0 line, 8.1.0 to 8.1.11 | no | no |
  | 7.4.24 | yes | no |
  | 8.1.12, 8.2.0-RC1 | yes | yes |

  `NatsTransport::close()` runs unchanged either way; what changed is only whether and when Symfony's Worker calls
  it, and whether it consumes `get()`'s generator eagerly (decoding every message of the pull before the first
  handler runs) or one message at a time. A test through the Worker that checks what the transport logs compares
  the transport's warnings (`RecordingLogger::messagesAt('warning')`), never every record, because the client logs
  an `info` line of its own when the Worker closes the transport.
- **From EventDispatcher 8.2 on, an entry of `getSubscribedEvents()` may name its keys** instead of the old
  `[method, priority]` position. Of the three `WorkerMessageFailedEvent` listeners of Messenger that
  `testRunsAfterSymfonysListenersHaveTakenTheirCopies` compares the transport's own listener with, Messenger 8.2
  names the keys of two (`AddErrorDetailsStampListener`, `SendFailedMessageForRetryListener`); the third,
  `SendFailedMessageToFailureTransportListener`, keeps the positional form. (Messenger v8.2.0-RC1 has seven
  listeners of that event in all, four of them with named keys; at -101 the transport's own listener runs after
  all seven of them.)
  A test reads a listener's priority from an `EventDispatcher` the subscribers were added to
  (`getListenerPriority()`), never from the array by hand (#149). The transport's own listener,
  `AddUnrecoverableFailureStampListener`, keeps `['onMessageFailed', self::PRIORITY]`: a named entry needs
  EventDispatcher 8.2, which `composer.json` does not require, and on an older EventDispatcher `addSubscriber()`
  throws a `TypeError`, in a dispatcher built by hand and when a container with the bundle is compiled (#153).

## Cross-library development and verification

1. Read current diffs and relevant instructions in both repositories. Confirm the installed client
   with `composer show idct/php-nats-jetstream-client`; a sibling checkout is not automatically
   the dependency in `vendor/`. Do not edit vendor files.
2. Reproduce at the transport/client boundary and assign the fix to the library owning the behavior.
   Add regression coverage there and transport integration coverage when observable behavior changes.
3. For a coordinated unpublished client fix, use an isolated Composer path-repository/test checkout
   when useful; don't accidentally commit workstation paths or development-only constraints.
4. Check both root and functional-app dependency versions. `tests/functional/composer.json` has its
   own `vendor/` and client requirement; its autoloader reads transport code directly from `../../src/`.
5. `TransportOption` defines keys; every case needs a builder default. Prefer `TypeCoercion` and
   sensitive DSN/credential parameters. Update README examples and `docs/TESTS.md` with test changes,
   `docs/CHANGELOG.md` under Unreleased, and `docs/PRs/` when a contributor's PR is merged or adapted. A change that
   alters what the operator of an existing deployment sees (behaviour, an option, a requirement, a log
   line, something to register) gets a bullet in the README's "Upgrading from" section named after the
   latest release, on the branch that makes the change, with its "Tested by" line; #134 and #146 merged
   without one (#147).

Transport checks: `composer test` (PHPStan max on `src` plus fast unit tests) after code changes.
Coverage: `composer test:unit`, then `composer coverage:check` (>= 90%). Live transport changes:
`composer test:functional:setup`, `composer nats:start`, `composer test:functional`, and relevant
`composer examples`; stop the fixtures afterwards. TLS certificates, NKeys and JWTs are generated, not committed (#9):
`tests/nats/auth/generate.sh` makes the credentials with `nsc` from `natsio/nats-box`, and the unit tests use `TestNkeys`.
Fixtures expose plain/TLS/mTLS/stale-idle NATS on 4222/4223/4224/4225, a three-server JetStream cluster
`east` for the examples on 4226-4228 (containers and server names `nats_cluster_1..3`; two servers tagged
`disk:ssd`, one `disk:hdd`), a server in operator mode on 4229 and one with a token on 4230, a leaf node without
JetStream on 4231 and its hub, whose JetStream runs under the domain `hub`, on 4232 (#173), these four on the loopback
address only. Examples that stop or restart a server with docker start it again. Measured on it
(2026-10-19, client 2.27.0): after a graceful `docker stop` of a stream's leader (nats 2.15.1 and 2.10.29) a
`reconnect: true` worker failed over with no empty pull; after `docker kill` (2.15.1) the first send timed out after
`request_timeout`, or failed with 503 "No JetStream responder" while the stream had no leader. The DSN names one
server (`servers: [$server]`), so a worker started while that server is down cannot connect. CI runs PHP 8.2 with the lowest
allowed client and PHP 8.5 with latest, verifies root/app versions match, and also tests NATS 2.10
without delayed scenarios. README advertises NATS ^2.9; the oldest CI image is actually 2.10.
The PHP 8.2 leg also lowers `symfony/messenger`: to 7.4.0 for the unit tests, the lowest the Symfony 7.4 packages
installed there accept, and to 7.4.21 in the functional app, its own floor. Both reject a message they sent for
retry, where the PHP 8.5 leg's release acknowledges it, so each leg runs one of the transport's two settle paths,
and `scripts/check-messenger-rejects-a-retry.php` fails the leg if that stops being so. Before 5.9.0 both legs
installed a release that acknowledges. The composer floors themselves (Messenger 7.3) are not run by CI: lowering
FrameworkBundle too passes the unit suite on 7.3.0, but PHPStan then reports two errors about the header types an
older `SerializerInterface` declares. To run a release by hand, copy the checkout without `vendor/` and
`composer update --with symfony/messenger:7.4.21`.
Measured on it (2026-11-01, nats 2.10.29): right after a stream update from 2 replicas to 1, consumer requests
can get err_code 10008 "JetStream system temporarily unavailable", "stream not found" or no answer for a few ms
while NATS moves the consumer; `setup()` asks again on 10008 and 10059 (up to 5 s) and once more after no answer.
The example `stream-placement.php`
hit it in CI (PR #98); a reproduction needs parallel consumer-info probes to load the 2-core test machine.

Transport unit tests use `DG\BypassFinals` for final client mocks, `Future::complete/error`,
`TestableNatsTransport`, and `RuntimeTestableNatsTransport`. `UnansweredPullTest` exercises the real
client with an in-memory scripted server. It distinguishes a client's SUB-fence PING from the
transport's connection-check PING (PR #75). Changing client wire behavior can require adapting
this harness even when transport behavior stays the same.

Unit tests that run the real client over the scripted server use real timers, and a machine short of CPU pauses the process
for longer than a short budget: `ReconnectModeTest` failed that way at load 7 and above. Reproduce such a failure with
`composer test:unit:paused` rather than with busy loops, which slow the rest of the machine as well and fail far less often
(see `docs/TESTS.md`, "Unit Tests With Pauses").

Two findings from the examples, measured on NATS 2.10.29. A plain ACK is not applied when `ack()` returns: the count read right
after it still included the message in 102 of 400 tries in a tight loop, for at most 3 ms, and in none of 400 with `ack_sync`.
Through a leaf node with `jetstream_domain`, the count still included the message in 18, 22 and 10 of 2000 tries (2.10.29,
2.12.15, 2.15.3) against 0, 1 and 1 on the hub directly, each for under 1 ms (loopback, release binaries, #182), and
`leaf-node.php` waits for that reason.
After a server rejoins a cluster and answers JetStream requests, creating a stream with three replicas can still fail for a
moment with `no suitable peers for placement, peer offline`, while the meta leader's `/jsz` shows every peer online and
current, so `waitForClusterServer()` tries a real placement. That was not seen on 2.15.

Read in the server's source (v2.10.29), not reproduced: while a stream has no leader, a member of its group answers its
info, with no `leader` field and every peer, a stopped one too, as a replica sorted by name. A probe of 5 creates and 5
stops on 2.10.29 never got such an answer (#183). Take a leader from that field only (`streamLeader()`,
`waitForStreamLeader()`, #180). A wait in an example goes through `waitUntil()`, which gives up by the runner's
`EXAMPLE_DEADLINE` with its message; a loop of its own that waits up to the runner's 60 s limit is stopped there: the
runner prints `stopped at the 60 s limit` and the last line, but not the example's own message.

Two traps when reading results. `nats:alpine` is whatever this machine last pulled (2.14.2 here on 2026-11-06), so name the
version when it matters: `NATS_IMAGE=nats:2.15.2-alpine composer nats:start`. `gh run view --log` stops at the Large Messages
feature, probably on its 131 KB lines, which hides every later feature and Behat's summary, so read a CI job's whole log with
`gh api --allow-escape-sequences repos/ideaconnect/symfony-nats-messenger/actions/jobs/<id>/logs` into a file.

A pull request's CI run is cancelled when a newer commit of the same pull request starts one (`concurrency` in
`ci.yml`, #170): a leg of a replaced head that had not finished is gone, so read and cite the run of the head.
GitHub's re-runs keep the event that started the run, so re-running a replaced head's run cancels the head's run while
it is still going. Runs started by a push to `main` or `new-client` each have a group of their own and are never
cancelled.

Mutation testing has a specific harness trap: Infection's file interceptor can displace
BypassFinals and make final-class mock failures look like killed mutants. `tests/bootstrap.php`
handles this. Run `composer test:mutation:canary` before `composer test:mutation`, and
`composer test:mutation:check-log` after; floors are MSI 90 / covered MSI 95. Older reported
100% scores were invalid; do not cite them as current evidence.

Client checks differ: PHPStan level 8 on source and tests (`composer stan`), PHPUnit unit suite
(`composer test:unit`), integration gated by `RUN_INTEGRATION=1`, and `composer test:e2e` for relevant
JetStream/wire changes. Client fixtures use 14222–14229 rather than the transport's ports. Follow
its AGENTS guidance about JWT fixture generation and the mutating fixture-validity check.

## Dated snapshot: 2026-10-09

- Transport checkout: `main`, HEAD `7019755`; changelog's last release is 5.4.1 (2026-10-05).
  Unreleased contains the unanswered-pull test adjustment for client 2.19.0's fence PING.
- Client checkout: `main`, HEAD `6d9da48`; changelog starts at 2.24.0 (2026-10-09).
  Local checkout/source, published release, and installed dependency are separate facts.
- After the initial orientation, Bartosz upgraded the root dependency and raised its requirement
  to `^2.24`. Installed and locked versions are both `v2.24.0`, source reference
  `6d9da48a6d175d626f4238a280af5edfb2052743`; the earlier root `v2.8.0` mismatch is resolved.
- The functional app is still separate: its manifest requires `^2.10.3`, and its installed client
  reports `dev-main` at `0074c1c0f8ea07410dcf6c0b29ee64fe216a0450` (June 2026). Align its
  constraint and installation with the root before using functional results to assess 2.24.0.
- `composer test` passed again after the upgrade on PHP 8.5.11 / PHPUnit 11.5.57:
  PHPStan clean; 528 tests, 1364 assertions. The initial pre-upgrade baseline passed too.
  These results do not validate functional tests, coverage, or mutation scores; those were not
  run for this documentation/upgrade verification. Session permissions now allow network and
  filesystem access without approval; the earlier PHPStan socket restriction no longer applies.
- One open transport issue was returned:
  [#76: rejected pull inbox at the subscription limit](https://github.com/ideaconnect/symfony-nats-messenger/issues/76).
  The issue reports that, with a per-connection subscription limit of 1, the shared request inbox
  occupies the slot required for a pull inbox: `get()` leaks a client `ConnectionException`, and
  a caller keeping the transport pays a needless next-operation PING although the server answered
  and the connection stays Open. It reports reproduction on transport `7019755` / client 2.24.0,
  both fetch-read and heartbeat-read shapes; at a limit of 2 it works. A clearer Symfony
  `TransportException` and no redundant health check would improve diagnostics, not make a
  one-slot worker able to consume. Read the live issue/implementation brief before fixing;
  these findings were read from the issue, not reproduced in this orientation.
- Relevant upstream issue families from the open list include
  [#196](https://github.com/ideaconnect/php-nats-jetstream-client/issues/196) (batch results and fatal
  errors with reconnect), [#204](https://github.com/ideaconnect/php-nats-jetstream-client/issues/204)
  (request-inbox rejection wake-up), and
  [#188](https://github.com/ideaconnect/php-nats-jetstream-client/issues/188) (batch subscribe deadlines
  during reconnect). Check their preconditions: reconnect is disabled here (true then; since
  5.7.0 only while `reconnect` is off, the default. All three were closed by 2026-10-19). The iterator/drain
  reports, including [#213](https://github.com/ideaconnect/php-nats-jetstream-client/issues/213),
  concern APIs the transport does not currently use. The historical client #175 fix is linked
  from transport #76 and introduced prompt rejection reporting and the SUB fence.

Refresh this snapshot with `git status`, `git log`, Composer package versions, and `gh issue list`
in both repositories. Keep lasting decisions and newly learned pitfalls here; leave detailed
reproductions, implementation briefs, and changing issue status in their GitHub issues.

## Issue #76 review: 2026-10-14

- GitHub #76 remains open, last updated 2026-10-09; remote transport main remains `7019755`.
  The working-tree root and functional manifests both require `^2.24`, unlike the committed
  `^2.10.3` used by the issue's brief. Root currently installs client `v2.26.8` (`b139ef3`);
  the functional app installs `v2.24.0` (`6d9da48`). Recheck these before further work.
- Both of the brief's scripted real-client pull tests still reproduce the exception and extra
  `rtt()` on 2.26.8. The heartbeat shape now has a previous `ConnectionException` too; it is
  not necessarily a client exception with no previous cause. No typed inbox-rejection exception
  exists in this installed version.
- A separate NATS 2.12.15 fixture confirmed the own-read failure with a shared request inbox
  at `max_subscriptions: 1`: repeated pulls fail promptly, the client remains Open, and the
  second pull performs one `rtt()`. At 2, consumption and the next empty pull succeed without
  a check. The brief's prototype maps the limit to Symfony `TransportException` and removes
  the check at 1, and still consumes at 2.
- Review concern, not a maintainer decision: the proposed substring-based suppression also
  applies when a runtime account-limit reduction sends the same error and then closes the
  connection. A focused mocked regression (pull fails while client still reports Open, then
  send on that transport) passes on current source and fails with the brief's prototype:
  the send uses the dead connection instead of checking and replacing it. The issue acknowledges
  this trade-off. Prefer retaining checks for ambiguous errors, or improving client rejection
  classification before suppressing them; add a closing-during-pull regression. The proposed
  diagnostic's unconditional "The connection stays open" is unsafe for that same case.
- `composer test` passed on the current checkout (PHPStan max; 528 tests, 1364 assertions).
  The prototype also passed the existing 528 tests and both scripted rejection tests, showing
  the existing suite does not cover that recovery regression. Review experiments were isolated
  under `/tmp/symfony-nats-issue-76-review`; no production code was changed, no GitHub comment
  was posted, and the temporary Docker fixtures were stopped and removed. Functional-suite,
  coverage, and mutation gates were not run for this review.

### Refined recommendation for #76

The recommended final design is a coordinated client/transport fix: add a public
`SubscriptionLimitException extends ConnectionException` in the client for the existing
ConnectionException-producing limit paths (raw server error and synthesized inbox/replay
errors), then translate it in the transport's `fetchBatchMessages()` with the original cause
and stream/consumer context. Keep `awaitOnConnection()`'s normal post-failure health check.
Require the first client release containing the type in both Composer manifests; the typed
API is proposed, not implemented or released.

A typed exception identifies the reason, not connection liveness or definite ownership of
an inbox rejection. NATS 2.12.15's `server/client.go` uses the same limit error for a rejected
SUB and an account-limit update; `applyAccountLimits()` schedules closure 20 ms after sending
it. Even a fence PONG is not proof that a close has not been scheduled. Remove the unconditional
no-PING acceptance criterion rather than weakening recovery to satisfy it. Keep diagnostics
neutral about connection state and avoid claiming a specific inbox was certainly rejected.

A scratch transport-only prototype using the existing text recognition but retaining the
health check passed PHPStan max, the existing 528 tests (1364 assertions), and three focused
rejection/recovery tests (14 assertions). This validates the transport behavior; it does not
validate the proposed upstream exception API. The test artifacts remain under
`/tmp/symfony-nats-issue-76-review` (`ConservativeNatsTransport.php` and related tests).

On 2026-10-14, at the maintainer's request, this recommendation and revised acceptance criteria
were added to the body of GitHub #76 as “Recommended ultimate solution (reviewed 2026-10-14)”.
The section explicitly supersedes the older text-matching/no-PING proposal and acceptance
criteria; the original report and implementation brief remain preserved. The published body
was fetched again and verified against the prepared content.

The maintainer's five caveats were reviewed and answered in
[#76 comment 6157966331](https://github.com/ideaconnect/symfony-nats-messenger/issues/76#issuecomment-6157966331)
on 2026-10-14. The reply recommends the client-first release sequence, identifies the upstream
issue/release as a prerequisite still to be linked, assigns replay tests to the client, and
calls for documenting the error-listener's new exception type. It also includes proposed
summary/title wording and a supersession banner for the old brief; those edits were suggested
in the reply, not applied. `muxDroppedException()` belongs in the typed client paths too.

Three further testing/wording points were answered in
[#76 comment 6158096906](https://github.com/ideaconnect/symfony-nats-messenger/issues/76#issuecomment-6158096906)
on 2026-10-14. The reply revises the earlier mandatory live account-JWT-update requirement:
use required scripted protocol tests with the real client for error/EOF before and after
inbox confirmation, plus actual envelope delivery/acknowledgement at limit two and both
rejection paths at limit one. Establish the real shared request inbox and enforce the cap.
A scripted EOF must be `TransportClosedException`, not an empty string; synchronize closure
explicitly rather than asserting an exact 20 ms delay. Live JWT-update integration is an
optional client follow-up, with no new transport Docker fixture required. The proposed opening
retains the no-loss/no-hang impact statement, scoped to the reproduced limit-one case.
These are posted recommendations; the tests and proposed issue-summary edits are not implemented.

## PR #78 review: 2026-10-14

- Reviewed [#78](https://github.com/ideaconnect/symfony-nats-messenger/pull/78) at `a460343`
  against remote main `7019755`. It supersedes #44 and includes the client `^2.24` requirement
  commit `bbc8238`. It was open at review time; the bundle is not yet part of remote main.
- The proposed `IDCTNatsMessengerBundle` registers the factory and igbinary serializer under
  their class names. Application definitions under those same ids override the bundle's.
  Keep the serializer under one id: Symfony 7.4/8.0 signing decorates configured ids separately,
  so an alias and its target used by different transports can produce two signing wrappers.
  The PR tests a signed round trip through the compiled container and covers legacy definitions.
- Flex discovers this bundle using its PSR-4 namespace, root-level class filename and literal
  Symfony bundle-base-class reference. The Composer `symfony-bundle` type alone is not the
  discovery mechanism. The README documents the legacy `igbinary_serializer` migration and
  the bundle/symfony.lock entries that Flex leaves behind on downgrade.
- No actionable regression found. In an isolated checkout, `composer test` passed with PHP
  8.5.11, FrameworkBundle/Messenger 8.0.15 and client 2.26.8: PHPStan max clean, 539 tests,
  1414 assertions. Verified [CI run 38576570046](https://github.com/ideaconnect/symfony-nats-messenger/actions/runs/38576570046)
  is successful for this head, including PHP 8.2/lowest client, PHP 8.5/latest client,
  functional suites, coverage, mutation checks and the NATS 2.10 job. Functional and mutation
  suites were not rerun locally for this review. No GitHub review/comment was submitted.

## Dated snapshot: 2026-10-19

- Releases since the 2026-10-09 snapshot: 5.5.0 (bundle, subscription-limit `TransportException`,
  client `^2.27`, Behat 4), 5.6.0 (stream placement), 5.7.0 (reconnect mode, logger, 409 shutdown
  and leadership statuses), and 5.7.1 (client `^2.27.1`, examples on a three-server test cluster,
  README cluster section). PR #45, adapted in #82 and #83, was closed on 2026-10-19.
- No open transport issues. Open client issues are the roadmap items #12, #14 and #15. Client
  2.27.2 is the latest release; root and functional app both require `^2.27.1`.
- `composer test` passed with client 2.27.1 (the lowest allowed) and 2.27.2 on PHP 8.5.11:
  PHPStan clean; 673 tests, 1941 assertions; coverage 99.78 % (893/895).

## Dated snapshot: 2026-11-06

- `main` has #102 (the flaky tests, `59a60cc`) and #101 (NKey and JWT logins, `3760c1c`), which also lands #89: GitHub marked it
  as merged.
- **5.8.0 ships all of it.** `[5.8.0]`, first dated 2026-11-04, was merged as #98 (`5cd9ffa`) and never tagged. The maintainer chose
  not to tag that commit on its own, so what was under `[Unreleased]` went into 5.8.0 and the upgrade notes became one. The tag
  goes on the merge of the PR that did this.
- Open transport issues: #104 (`.creds` files and rotation), #105 (external signers) and #106 (the 503 below). The one open PR is
  #100, per-message subjects, by a contributor: it conflicts with `main` in `README.md`, `docs/CHANGELOG.md` and `docs/TESTS.md`, the
  same three files as before #101 and #102, and its code has not been run on top of them.
- Known and not filed yet: the smaller findings under "Left for the maintainer" in `docs/PRs/PR-089-nkey-authentication.md`.
- Still able to fail on CI: the 503 of a graceful stop on NATS 2.15 (#106), under "Behavior to preserve". The examples and unit tests
  that failed now and then are fixed (`docs/PRs/PR-102-flaky-tests.md`), so treat a new failure of one of them as real.
- Both manifests require client `^2.28`, and 2.28.0 is the version tested. CI on the tree of `3760c1c`: PHPStan clean; 1038 tests,
  2962 assertions, also stopped at random moments; coverage 99.80 % (1016/1018); Infection killed 1158 of 1176 mutants, with the 18
  survivors `docs/TESTS.md` lists; Behat 93 of 93 on each PHP job and 89 of 89 on NATS 2.10.29; 14 of 14 examples in each job.

## #106: a pull's 503 during a graceful stop or lame duck mode (2026-11-09, 2026-11-12)

- **Where it lives: the client tells, the transport decides.** nats-server answers a pull with 503 (no responders)
  whenever nothing is subscribed to the consumer's `$JS.API.CONSUMER.MSG.NEXT.<stream>.<consumer>`: for a missing
  consumer, and for one a server going away has already stopped. The pull alone cannot tell them apart. PR #108 first
  asked CONSUMER.INFO in the transport and polled the connection every 50 ms; a review on 2026-11-12 found lame duck mode
  uncovered, and the asking moved into client 2.29.0 (`JetStreamContext::diagnoseNoResponders()`, client PR #253),
  which watches the connection itself (state, connection generation, `serverInfo()->lameDuckMode`) and returns a
  `NoRespondersCause`. `pullMetAServerGoingAway()` maps it: `ServerGoingAway` is an empty batch, `NoAnswer` keeps the
  503 and arms the check, every answer keeps the 503. The same client release reports a JetStream API call nothing
  answers as `JetStreamException(503)` (it was a bare `NatsException` from `requestJson()`).
- **Why an unanswered CONSUMER.INFO means "going away".** `Server.Shutdown()` at v2.15.2 runs `signalPullConsumers()` (the
  `409 Server Shutdown`), `stepdownRaftNodes()`, `shutdownEventing()` (`s.sys = nil`), then `shutdownJetStream()` (streams and
  consumers stop), then closes the clients. JetStream API replies go out through `sendInternalAccountMsg()`, which sends
  nothing once `s.sys` is nil during a shutdown. So the API is silent before any consumer stops: an order in the code,
  not a race. Measured (16 consumers, 12 rounds): CONSUMER.INFO last answered 61 to 66 ms after `docker restart` began,
  pulls got 503 from 75 to 105 ms until the close at 227 to 233 ms; none answered after a 503.
- **The client keeps a request across its reconnect.** With reconnect on, a CONSUMER.INFO sent during the stop waited the
  whole request timeout (3 s of 3 s) though the client had reconnected long before; with reconnect off it failed with
  `Reconnect is disabled` at the close. So the diagnosis watches the connection (every 20 ms, in the client) instead of
  only awaiting the reply.
- **Lame duck mode (SIGUSR2, `nats-server --signal ldm`) is the larger case.** `lameDuckMode()` stops JetStream at once,
  keeps the client connections for `lame_duck_grace_period` (10 s by default; tests/nats/nats.conf sets 10 s), closes them
  over the rest of `lame_duck_duration` (30 s at least) and exits. Pulls get 503 for the whole grace period, CONSUMER.INFO is
  never answered, and the connection stays open, so the 2026-11-09 transport waited out request_timeout and the 503 ended
  the worker. Measured on 2.15.2 with 48 consumers: pulls got 503 from 50 ms after the signal, CONSUMER.INFO went silent
  from 45 ms, the `ldm` INFO reached the client at about 515 ms (after JetStream's shutdown). The client's diagnosis waits
  for that INFO, then answers `ServerGoingAway` at once for every later 503 without asking.
- **Docker trap for lame duck tests:** `docker kill --signal=SIGUSR2` marks the container stopped by hand, and docker does
  not start it again under `restart: always` once nats-server exits. Signal from inside: `docker exec <c> kill -USR2 1`
  (nats-server is PID 1 in the image). The Behat step `the NATS server leaves in lame duck mode and starts again` waits for
  the container's RestartCount to move.
- **Not hidden: a missing consumer.** Any answer keeps the 503's reading; no answer on a connection that stays (a user
  without permission for consumer info: the server reports a permissions violation and never answers) keeps it too.
- **Worker loop like Symfony's** (`--sleep=1`, reconnect on, 48 consumers, restart at a random moment, 30 rounds each):
  `main` ended the worker in 7 rounds (plain) and 6 (`auto_setup`, `Failed to setup NATS stream ... Request timed out`);
  the fix in none, with 10 and 9 pulls that got 503, all read as a server going away (the client Connecting each time).
  Rehearse with `curl --unix-socket /var/run/docker.sock -X POST .../containers/<name>/restart` from a child process and
  many consumers on the file stream; Docker's CLI here is too slow to hit the moment. In such a script, register an
  autoloader for another `src/` after requiring Composer's, which puts itself first.
- **Client follow-up, not done:** `PullConsumerIterator::handle()` and `consumePipelined()` still read a 503 as transient,
  so on a consumer deleted while no pull waited an infinite run polls forever; `diagnoseNoResponders()` could end it, but
  that changes the iterator's default behaviour and is the maintainer's call.
- **Not measured:** a cluster (another server may answer CONSUMER.INFO for an R3 consumer while the local one stops, and
  the 503 then keeps its old reading).
- **nats-server 2.14.10 and 2.15.3 changed the order (both 2026-11-11; read and measured 2026-11-28, #157).**
  `Shutdown()` now closes the client connections before `shutdownEventing()` and `shutdownJetStream()`, and
  `runLameDuckMode()` no longer stops JetStream, which runs until `Shutdown()` (nats-io/nats-server@9cf1ba64d92c, also
  in 2.14.11-RC.1 and 2.15.4-RC.1). Measured with the raw protocol and 48 consumers on a file stream: after SIGTERM the
  connection closed within 0.5 ms in 11 of 12 rounds and at 50 ms in one, with no 503; after SIGUSR2 the `ldm` INFO
  came within 1 ms, and every pull and CONSUMER.INFO was answered for the 1.5 s watched. 2.10.29, 2.11.17, 2.12.15,
  2.14.9 and 2.15.0 to 2.15.2 keep the order above (read in the source). So in CI only `functional-oldest-nats`
  (2.10.29) can meet the 503 on a real server; on the PHP jobs' `nats:alpine` (2.15.3 in the run of 2026-11-27) the
  restart and lame duck scenarios check the reconnect alone, and the diagnosis rests on `GracefulStopPullTest`'s
  scripted server there. `nats:2.10-alpine` is a moving tag: a 2.10 release with the new order would take that last
  real-server 503 away without a word.

## Dated snapshot: 2026-11-17

- **5.8.1, a patch release,** ships #106 (PR #108, merged as `3e1d140`) and #115 (PR #114 by Matko Anđelinić, merged as
  `6116173` with the contributor's commits unchanged), with the client floor `^2.29` in both manifests. 2.29.0, the latest
  client release, is the version tested. The changelog cut went in through a release PR, and the tag is on its merge commit.
- Open transport issues: #104 (`.creds` files and rotation) and #105 (external signers); #109 (`willRetry()` in nats mode);
  #110, #111 and #112, the three blockers the review of PR #100 found. Open PRs, both by contributors: #100 (per-message
  subjects) and #113 (Symfony's retry delay in nats mode, #109). #100 adds changelog items under `[Unreleased]`, which the
  cut emptied: when it next merges `main`, check that git did not move them into `[5.8.1]` without a conflict marker.
- Known and not filed: an unanswered PING leaves a cycle through amphp's `TimeoutCancellation` (the #115 entry under
  "Behavior to preserve"), and the client uses `new TimeoutCancellation` in 26 places, where a timeout that fires may leave
  the same kind of cycle (not measured).
- CI on the tree of the #114 merge (run 43913469827, head `5e02bad`): PHPStan clean; 1068 tests, 3122 assertions, also
  stopped at random moments; coverage 99.80 % (1023/1025); Infection killed 1179 of 1197 mutants, with the 18 survivors
  `docs/TESTS.md` lists; Behat 94 of 94 on each PHP job and 90 of 90 on NATS 2.10.29; 14 of 14 examples in each job.

## Dated snapshot: 2026-11-18

- **5.9.0, a minor release,** ships `retry_via: nak` (PR #113 by Petar Fedorovsky, adapted and landed through #118 with the
  contributor's two commits unchanged; it closes #109), the refusal of `scheduled_messages` on a server before NATS 2.12, and
  `symfony/messenger` `^7.3`. The changelog cut is on the same branch, and the tag is on its merge commit.
  `docs/PRs/PR-113-symfony-retry-via.md` says what was changed against the proposal, and why.
- Open transport issues: #104 (`.creds` files and rotation) and #105 (external signers); #110, #111 and #112, the three
  blockers the review of PR #100 found; #117 (`nak_delay` is accepted in symfony mode, where it has no effect). The one open
  PR is #100 (per-message subjects), by a contributor. It adds changelog items under `[Unreleased]`, which this cut emptied
  again: when it next merges `main`, check that git did not move them into `[5.9.0]` without a conflict marker.
- Known and not filed: the composer floors are not run by CI (the CI notes above), and NATS 2.9's delivery count is
  documented, not worked around (`docs/symfony_retry_via.md`). As before, an unanswered PING leaves a cycle through amphp's
  `TimeoutCancellation`.
- The checks before the merge, on PHP 8.5.11 with client 2.29.0 and Symfony Messenger 8.1.11: PHPStan clean; 1143 tests,
  3341 assertions, also stopped at random moments; coverage 99.82 % (1114/1116); Infection killed
  1298 of 1317 mutants, with the 19 survivors `docs/TESTS.md` lists; Behat 97 of 97 on NATS 2.14.2 and
  93 of 93 on NATS 2.10.29 without the scheduled scenarios; 21 of 21 examples on each.
  CI on `9a7d1d4` (run 44318707618), before the docs-only commits that follow it, agrees on each count: PHP 8.2 with client
  2.29.0 and Symfony Messenger 7.4.0 (7.4.21 in the functional app), PHP 8.5 with 8.1.11, and NATS 2.10.29 with 7.4.23.

## Dated snapshot: 2026-11-21

- **5.9.1, a patch release** (#120), fixes three bugs of 5.9.0 the review of #119 found: with `retry_via: nak` the
  consumer's own `max_deliver` decides the last delivery (the option's lost a retry when they differed); `scheduled_messages`
  is refused on an interest stream nothing has interest in the delayed subjects of, before `setup()` writes the stream; nats
  mode TERMs a message that cannot be decoded. It requires client `^2.30` (2.30.0, released the same day from
  php-nats-jetstream-client#255: a request refused for lack of permission fails at once with `PermissionViolationException`).
  Only that refusal latches the transport's reads of the consumer and the stream; a failure of the connection propagates.
- **#119 (`give_up_via: nak`) is declined,** with a comment; `docs/PRs/PR-113-symfony-retry-via.md` records why under
  "Rejected alternatives". 5.10.0 follows with the rest of that review (two plain retry modes, decode failures as Symfony's own
  transports handle them, unknown options refused, new warnings).
- Open transport issues: #104, #105, #110, #111, #112, #117. Open PR by a contributor: #100. The nats-server issue about an
  interest stream deleting a message stopped at `max_deliver` is drafted and held back (Bartosz, 2026-11-21).
- The checks before the merge, on PHP 8.5 with client 2.30.0 and Symfony Messenger 8.1.11 (8.1.9 in the functional app):
  PHPStan clean; 1186 tests, also stopped at random moments; coverage 99.76 % (1248/1251); Infection killed 1466 of 1486
  mutants, with the 20 survivors `docs/TESTS.md` lists; Behat 102 of 102; 21 of 21 examples.
- **5.10.0, a minor release,** follows the same day: the two retry modes stated plainly, nats mode TERMing an
  unrecoverable failure, decode failures handled as Symfony's Doctrine, Redis and AMQP receivers handle them (Bartosz's
  rule: a logger never decides whether to throw), unknown options refused, and the two warnings. Its checks: PHPStan clean
  on Symfony Messenger 8.1.11 and 7.4.21; 1289 tests, also stopped at random moments; coverage 99.78 % (1382/1385);
  Infection killed 1706 of 1730 mutants, with the 24 survivors `docs/TESTS.md` lists; Behat 105 of 105; 22 of 22
  examples. The retry matrix, 6 modes by 4 failure scenarios on 8 kinds of stream (a standalone 2.15.2, clusters of
  2.15.2 and 2.11.17) and on Messenger 7.4.21, gave the expected outcome in all 216 cells.
- **#131, after 5.10.0:** with `reconnect: true` and a user who may pull but not ask for consumer info, client 2.30.0's
  `diagnoseNoResponders()` returned only once the reconnect was over, as its watch after the refused question awaited a
  read that ran the reconnect, or the lame duck failover, itself: `get()` stayed in it for the whole outage, deaf to
  `messenger:stop-workers` and SIGTERM. Fixed in the client first (2.30.1, php-nats-jetstream-client#257 with #256),
  then required here as `^2.30.1` in both manifests. `GracefulStopPullTest` drives it with the real client: the scripted
  server refuses the question (`$refuseConsumerInfo`) and goes away on the watch's next read (`$afterTheRefusal`), and
  the dial is held until the test has seen `get()` return while the client is `Connecting`. Hold a recovery for such a
  test, never time it, and give request_timeout far more than the scripted connection's 10 s dial limit, so that a
  diagnosis that waits for its deadline fails too. From client 2.37.1 a lame-duck notice moves nothing, so the
  scripted lame duck closes the connection at the read after it, tied to the session that sent it (#191).
- **5.10.1, a patch release,** ships #122 and #131 the same day, on client 2.30.1. Its checks, on PR #133's CI: PHPStan
  clean; 1334 tests on PHP 8.5 with client 2.30.1 and Symfony Messenger 8.1.11, also stopped at random moments, and 1333
  on PHP 8.2 with the lowest releases (client 2.30.1, Messenger 7.4.0); coverage 99.79 % (1402/1405); Infection killed
  1740 of 1765 mutants, the 25 survivors `docs/TESTS.md` lists; Behat 107 of 107 on both legs and 100 of 100 on
  nats-server 2.10.29; 22 of 22 examples. A real-server probe (nats-server 2.15.2 and 2.12.15, a user denied
  `$JS.API.CONSUMER.INFO.>`, the server killed during the watch): `get()` returned after 1.18 s, the client still
  Connecting, where client 2.30.0 took 7.21 s, until after the server was back.

## Dated snapshot: 2026-11-29

- **5.11.0, a minor release,** ships what was merged since 5.10.1: the fixes #125 (with
  `AddUnrecoverableFailureStampListener`), #145 and #150; the options `creds_file` (#104), `nonce_signer` (#105),
  `jetstream_domain` and `jetstream_api_prefix` (#173); the warning about `nak_delay` in symfony mode (#117); client
  `^2.34.0`; and the tests and docs of #123, #140, #141, #149, #154 and #157. The changelog cut is on the branch of #165
  (#157's docs), and the tag is on its merge commit.
- Its checks, on PR #165's CI: PHPStan clean; 1672 tests on PHP 8.5 with client 2.36.1 and Symfony Messenger 8.2.0,
  also stopped at random moments, and 1671, 8 of them skipped, on PHP 8.2 with the lowest releases (client 2.34.0,
  Messenger 7.4.0); coverage 99.81 % (1622/1625); Infection killed 1998 of 2026 mutants, the 28 survivors
  `docs/TESTS.md` lists; Behat 151 of 151 on both PHP jobs and 143 of 143 on nats-server 2.10.29; 28 of 28 examples
  on each.
- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.11.0]` without a conflict marker.

## Dated snapshot: 2026-11-30

- **5.11.1, a patch release,** ships what was merged since 5.11.0: the fixes #130 (a pull refused for lack of
  permission fails `get()` with a `TransportException` naming the subject to grant, on client `^2.36.1`) and #127 (with
  `retry_via: nak`, a consumer read that fails on the connection or times out decides as a JetStream error does); and
  the tests and docs of #124, #126, #129, #170 and #179. The changelog cut is on the branch of #164 (#127), and the tag
  is on its merge commit.
- Its checks, on PR #164's CI: PHPStan clean; 1692 tests on PHP 8.5 with client 2.36.2 and Symfony Messenger 8.2.0,
  also stopped at random moments, and 1691, 8 of them skipped, on PHP 8.2 with the lowest releases (client 2.36.1,
  Messenger 7.4.0); coverage 99.81 % (1630/1633); Infection killed 2008 of 2037 mutants, the 29 survivors
  `docs/TESTS.md` lists; Behat 158 of 158 on both PHP jobs and 150 of 150 on nats-server 2.10.29; 31 of 31 examples
  on each.
- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.11.1]` without a conflict marker. Their README bullets go into a new "Upgrading
  from 5.11.1" section, and their lines that say "up to 5.11.0" about a behaviour they change say 5.11.1.

## Dated snapshot: 2026-12-01

- **5.12.0, a minor release,** ships `inbox_prefix` (#195: every inbox of the transport's client under the option's
  prefix, checked when the transport is built; client `^2.39.1`, the first release whose pull inbox follows the
  prefix) and the tests and CI changes merged since 5.11.1 (#185, #188, #180, #191). The changelog cut is on the
  branch of #197 (#195), and the tag is on its merge commit.
- Its checks, on PR #197's CI (run 46629076126, head 4a62691): PHPStan clean; 1710 tests on PHP 8.5 with client
  2.42.0 and Symfony Messenger 8.2.0, and 1709, 8 of them skipped, on PHP 8.2 with the lowest releases
  (client 2.39.1, Messenger 7.4.0); coverage 99.81 % (1644/1647); Infection killed 2015 of 2045 mutants,
  the 30 survivors `docs/TESTS.md` lists; Behat 160 of 160 on both PHP jobs and 152 of 152 on nats-server 2.10.29;
  32 of 32 examples on PHP 8.2 and on 2.10.29. On PHP 8.5 the job's 40-minute cap stopped "Run examples" after 20
  had passed, `inbox-prefix.php` among them, as on `main`'s push run of 2876bdd (#178).
- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.12.0]` without a conflict marker. Their README bullets go into a new "Upgrading
  from 5.12.0" section, and their lines that say "up to 5.11.1" about a behaviour they change say 5.12.0.
- **5.12.1, a patch release,** ships #194: with `jetstream_domain` or `jetstream_api_prefix`, the warning about a
  consumer the user may not read names the subject the server refused (`$failure->getSubject()`), and the README names
  the grants under either option, on a leaf node and through an account import. The changelog cut is on the branch of
  #196 (#194), and the tag is on its merge commit.
- Its checks, on PR #196's CI (run 46666205091, head b2075f7): PHPStan clean; 1713 tests on PHP 8.5 with client
  2.42.0 and Symfony Messenger 8.2.0, also stopped at random moments, and 1712, 8 of them skipped, on PHP 8.2 with the
  lowest releases (client 2.39.1, Messenger 7.4.0); coverage 99.81 % (1644/1647); Infection killed 2015 of 2045
  mutants, the 30 survivors `docs/TESTS.md` lists; Behat 160 of 160 on both PHP jobs and 152 of 152 on nats-server
  2.10.29; 32 of 32 examples on each.
- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.12.1]` without a conflict marker. Their README bullets go into a new "Upgrading
  from 5.12.1" section, and their lines that say "up to 5.12.0" about a behaviour they change say 5.12.1.

## Dated snapshot: 2026-12-02

- **5.12.1 is tagged on the merge commit of #196 (`783bec2`).** The cut's own PHP 8.5 leg (run 46673347853) stopped at
  the job's 40-minute cap in "Run examples" twice (#178), the second time after 26 of 32 examples had passed and none
  had failed; everything before that step passed. The cut adds only docs to b2075f7, whose run 46666205091 is green on
  every job.
- **5.12.2, a patch release,** ships #201: after a pull's 503 the transport asks the client's `diagnoseNoResponders()`
  once more when the first question goes unanswered (`NoAnswer`), and reads `ConsumerFound`, from either question, as
  an empty batch (`pullMetAServerGoingAwayOrALeaderChange()`), so a change of the leader of a worker's consumer in a
  cluster no longer ends the worker. The cause and the fix were measured on loopback with three release binaries of
  nats-server 2.10.29 and of 2.15.3 (the triage of #201 and the review of #202), not in Docker or CI: a live guard was
  left out at triage, as the PHP 8.5 job runs close to its 40-minute cap. The changelog cut is on the branch of #202
  (#201), and the tag is on its merge commit.
- Its checks, on PR #202's CI (run 46807702555, head 222834e, before `main` with #196 was merged in): PHPStan clean;
  1720 tests on PHP 8.5 with client 2.42.1 and Symfony Messenger 8.2.0, also stopped at random moments, and 1719, 8 of
  them skipped, on PHP 8.2 with the lowest releases (client 2.39.1, Messenger 7.4.0); coverage 99.81 % (1646/1649);
  Infection killed 2019 of 2049 mutants, the 30 survivors `docs/TESTS.md` lists; Behat 160 of 160 on both PHP jobs and
  152 of 152 on nats-server 2.10.29; 32 of 32 examples on each, `handler-succeeding-during-failover` among them. On the
  tree with #196 merged in, locally (PHP 8.5.13, client 2.42.1): PHPStan clean, 1723 tests, also stopped at random
  moments.
- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.12.2]` without a conflict marker. Their README bullets go into a new "Upgrading
  from 5.12.2" section, and their lines that say "up to 5.12.1" about a behaviour they change say 5.12.2. #198 planned
  a section "Upgrading from 5.12.1", which is now this release's: its bullets go into "Upgrading from 5.12.2".
- **5.13.0, a minor release,** ships #193: `schedulesUnsupportedByTheServer()` reads the JetStream API level from
  `accountInfo()` through the transport's own context, so under `jetstream_domain` or `jetstream_api_prefix`, once per
  connection (`apiLevelOnThisConnection`, and `apiLevelRefusedOnThisConnection` for a refused read, both reset in
  `close()` and `dropConnection()`); level 2 or more has message schedules. A refused read leaves the decision to the
  INFO version for the rest of the connection; a JetStream error, a failure on the connection or a timeout leave it
  for that call only. The leaf-node cases were measured on loopback with release binaries (the triage of #193 and the
  review of #198), and CI runs one of them in the Behat scenario on `nats-leaf-old`, pinned to NATS 2.11. A minor, not
  a patch: the transport sends a request a restricted user must be granted. The changelog cut is on the branch of #198
  (#193), and the tag is on its merge commit.
- Its checks, on PR #198's CI (run 46823841909, head d05c472; the cut adds only docs): PHPStan clean; 1753 tests on
  PHP 8.5 with client 2.42.1 and Symfony Messenger 8.2.0, also stopped at random moments, and 1752, 8 of them skipped,
  on PHP 8.2 with the lowest releases (client 2.39.1, Messenger 7.4.0); coverage 99.82 % (1677/1680); Infection killed
  2049 of 2080 mutants: the 30 survivors `docs/TESTS.md` lists, and the removal of the `connectIfNeeded()` that
  `setup()` calls before it reads the level, which no test sees since the tests of that order stub a level (a
  follow-up issue asks for the tests); Behat 161 of 161 on both PHP jobs and 152 of 152 on nats-server 2.10.29; 32 of
  32 examples on the PHP 8.2 job and on the oldest-server job. The PHP 8.5 job stopped at its 40-minute cap in "Run
  examples" (#178) after 10 examples had passed and none had failed, as `main`'s push run on 58dd3d6 did.
- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.13.0]` without a conflict marker. Their README bullets go into a new "Upgrading
  from 5.13.0" section, and their lines that say "up to 5.12.2" about a behaviour they change say 5.13.0.
- **5.14.0, a minor release,** ships `stream_metadata` (#139, by Petar Fedorovsky: entries set in the stream's metadata,
  an entry given null removed, every other entry kept, refused before NATS 2.10) and its fix of `setup()` on a stream
  whose metadata names are `0`, `1`, ... in that order, which went back to the server as a JSON list; and the test fix
  of #199. The team's rounds on #139 ended at `904d8c5`; a merge of `main` was then refused by the automation's rule on
  workflow changes to a contributor's branch, so the maintainer had the branch brought up to date outside it (the
  merge of `main` at `fbb91b8`, the README's "Upgrading from 5.13.0", the PR record, the cut), pushed to the
  contributor's fork as a fast-forward. The changelog cut is on the branch of #139, and the tag is on its merge commit.
  #100 is still open: the maintainer had first tied this release to it, then asked for 5.14.0 without it.
- Its checks, on PR #139's CI (run 46856111331, head 189f146, the cut included): PHPStan clean; 1860 tests on PHP 8.5
  with client 2.42.1 and Symfony Messenger 8.2.0, also stopped at random moments, and 1859, 8 of them skipped, on PHP
  8.2 with the lowest releases (client 2.39.1, Messenger 7.4.0); coverage 99.83 % (1767/1770); Infection killed 2146
  of 2177 mutants, the same 31 survivors as on `main` (none on a line #139 adds); Behat 166 of 166 on both PHP jobs and
  157 of 157 on nats-server 2.10.29; 33 of 33 examples on each job. The PHP 8.5 job finished in 36 minutes.
- `stream_metadata` decides by the connected server's version, as `scheduled_messages` did up to 5.12.2: the API level
  cannot tell 2.9 from 2.10, which both report none. On a leaf node under `jetstream_domain` that is the leaf node's
  release (#204). Since #204 (after 5.15.0): a connected server before 2.10 is refused only after the JetStream API
  level was read and is not 1 or more (a hub of 2.11 or later lets a leaf node of 2.9 through), one read per
  connection shared with `scheduled_messages` (`jetStreamApiLevel()`); a hub before 2.10 behind a newer leaf node
  fails the setup after the write, by the `metadata` of the returned stream (`assertTheStreamKeptItsMetadata()`). A
  leaf node of 2.9 in front of a hub of 2.10 is still refused. Measured on release binaries (leaf node / hub, level
  read through the leaf node): 2.9.25 / 2.11.17 level 1, 2.9.25 / 2.15.3 level 5, 2.9.25 / 2.10.29 none; leaf nodes of
  2.10.29, 2.11.17 and 2.15.3 in front of a 2.9.25 hub get no `metadata` in the reply of the create.
- Running the unit suite in a container as root fails one data set of `CredsFileOptionTest` (an unreadable file is
  accepted: root reads it); run it as the user (`podman run --userns=keep-id`). No user here is in the `docker` group,
  so Behat and the examples are CI's unless the fixtures run under podman.

- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.14.0]` without a conflict marker. Their README bullets go into a new "Upgrading
  from 5.14.0" section, and their lines that say "up to 5.13.0" about a behaviour they change say 5.14.0.

## Dated snapshot: 2026-12-03

- **5.15.0, a minor release,** ships per-message subjects (#100, by Adrian Brajković): `NatsSubjectStamp`, the
  `additional_subjects` option (the stream's subjects and the one consumer's `filter_subjects`, refused before NATS
  2.10 by the connected server's release), `NatsReceivedSubjectStamp` for Symfony's retry, `Nats-Msg-Id` naming the
  delivered subject, and `setup()` keeping the filters of an existing consumer for every transport; the test fix
  (#203); and CI's time caps, raised by #178. The review's issues #110, #111 and #112 were answered on the
  contributor's branch. The team's merges of `main` into that branch waited for the automation's rule on workflow
  files, which since 2026-12-03 lets a merge of the base through when the pushed head's workflow files are exactly the
  base's; the last merges are `5745d23` (`main` at `2543ae7`) and, after the cut, the one of `main` at `d8f736a`
  (#178). The changelog cut is on the branch of #100, and the tag is on its merge commit.
- Its checks, on PR #100's CI (run 47033401387, head 61a51af; the cut adds only docs): PHPStan clean; 1956 tests on
  PHP 8.5 with client 2.42.1 and Symfony Messenger 8.2.0, also stopped at random moments, and 1955, 8 of them skipped,
  on PHP 8.2 with the lowest releases (client 2.39.1, Messenger 7.4.0); coverage 99.84 % (1891/1894); Infection killed
  2331 of 2361 mutants, the same 30 survivors as `main`'s push run of 2543ae7 (none on a line #100 adds); Behat 173 of
  173 on PHP 8.2 and 163 of 163 on nats-server 2.10.29; 34 of 34 examples on both. The PHP 8.5 job stopped at its
  40-minute cap inside Behat, in `nats_term.feature`, after `nats_subjects.feature` had passed and with nothing
  failed; #178 then raised that cap to 50 minutes, and `main` with that change was merged into the branch before the
  release.
- `additional_subjects` decided by the connected server's version up to 5.16.0, as `stream_metadata` did up to 5.15.0:
  on a leaf node under `jetstream_domain` that is the leaf node's release. #212 (after #204) made it decide by the
  stream the JetStream returns (`compression` in its config from 2.10 on), which tells 2.9 from 2.10 where the API
  level cannot; `stream_metadata` still refuses a leaf node of 2.9 in front of a hub of 2.10.
- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.15.0]` without a conflict marker. Their README bullets go into a new "Upgrading
  from 5.15.0" section, and their lines that say "up to 5.14.0" about a behaviour they change say 5.15.0.
- **5.16.0, a minor release,** ships #204 (PR #210): before it refuses `stream_metadata` on a connected server before
  2.10, `metadataUnsupportedByTheServer()` asks for the JetStream API level (`jetStreamApiLevel()`, the one read per
  connection it shares with `scheduled_messages`), and `assertTheStreamKeptItsMetadata()` fails `setup()` when the
  stream the create or the update returns lacks an entry the option sets. A minor, not a patch, as 5.13.0 was: on a
  connected server before 2.10 the transport sends a request a restricted user must be granted, and a setup that
  succeeded behind a leaf node of 2.10 or later in front of a hub before 2.10 now fails. It also ships what was merged
  after 5.15.0 without a release: #129's typed reads, #182's example fix and the docs of #128 and #186. The changelog
  cut is on the branch of #210, and the tag is on its merge commit.
- Its checks, on PR #210's CI (run 47193150730, head 897a1f9; the cut adds only docs): PHPStan clean; 1976 tests on
  PHP 8.5 with client 2.42.1 and Symfony Messenger 8.2.0, also stopped at random moments, and 1975, 8 of them skipped,
  on PHP 8.2 with the lowest releases (client 2.39.1, Messenger 7.4.0); coverage 99.84 % (1919/1922); Infection killed
  2339 of 2374 mutants: the 29 survivors of `main`'s push run of 26ef662, and 6 on lines #210 adds, which change
  nothing today (the `(string)` cast of a missing entry's name, which `implode()` makes anyway, and 5 in the fallback
  text for a `metadata` refusal the transport did not make, which no client release makes yet; a follow-up issue asks
  for the cast's removal and a test of that text); Behat 173 of 173 on both PHP jobs and 163 of 163 on nats-server
  2.10.29; 34 of 34 examples on each job. The PHP 8.5 job finished in 38 minutes.
- The leaf node and hub pairs, measured at the review on release binaries (leaf node / hub, two setups each): 2.9.25 /
  2.11.17 and 2.9.25 / 2.15.3 set the stream up with its entry; 2.9.25 / 2.10.29 and 2.9.25 / 2.9.25 are refused before
  the write, saying that no API level was reported; leaf nodes of 2.10.29, 2.11.17 and 2.15.3 in front of 2.9.25 fail
  after the create, and 2.11.17 / 2.9.25 after the update of a stream that existed; a user who may not publish to
  `$JS.hub.API.INFO` is refused with the client's reason. A leaf node of 2.9.25 got one `$JS.hub.API.INFO` request per
  connection, and a leaf node of 2.10 or later none.
- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.16.0]` without a conflict marker. Their README bullets go into a new "Upgrading
  from 5.16.0" section, and their lines that say "up to 5.15.0" about a behaviour they change say 5.16.0.

## Dated snapshot: 2026-12-04

- **5.17.0, a minor release,** ships #212 (PR #215): `setup()` tells a JetStream before NATS 2.10 by the stream it
  returns (`jetStreamPredatesFilterSubjects()`: `compression` in the config of the create's reply, or of the stream as
  it exists before the update), not by the connected server's version; with `additional_subjects` it refuses there,
  and the same answer decides the filter union of every transport. A minor, as 5.16.0 was: a setup refused behind a
  leaf node of 2.9 in front of a newer hub now succeeds, one behind a leaf node of 2.10 or later in front of a hub
  before 2.10 is refused before the consumer, and on a plain server before 2.10 a new stream is now created before
  the refusal. It also ships what was merged after 5.16.0 without a release: #211's test and #209's docs. The
  changelog cut is on the branch of #215, and the tag is on its merge commit.
- Its checks, on PR #215's CI (run 47249537355, head 3b1e568; the cut adds only docs): PHPStan clean; 1986 tests on
  PHP 8.5 with client 2.42.1 and Symfony Messenger 8.2.0, also stopped at random moments, and 1985, 8 of them skipped,
  on PHP 8.2 with the lowest releases (client 2.39.1, Messenger 7.4.0); coverage 99.84 % (1927/1930); Infection killed
  2345 of 2374 mutants, the same 29 survivors as `main`'s push run of 61be39f (none on a line #215 adds); Behat 173 of
  173 on both PHP jobs and 163 of 163 on nats-server 2.10.29; 34 of 34 examples on each job. The PHP 8.5 job finished
  in 40 minutes.
- The leaf node and hub pairs, measured at the review on release binaries with the PR's code (leaf node / hub, two
  setups each, a new stream and one a second transport shares): a leaf node of 2.9.25 in front of 2.10.29, 2.11.17 and
  2.15.3 sets up with `filter_subjects` [topic, pattern]; leaf nodes of 2.10.29 and 2.15.3 in front of 2.9.25 are
  refused, before the update with the stream and the consumer untouched, or after the create with no consumer, and
  2.9.25 / 2.9.25 the same. Without the option a consumer with two filters keeps both behind a leaf node of 2.9.25 in
  front of 2.10.29, 2.11.17 and 2.15.3, and a topic renamed through a leaf node of 2.10.29 or 2.15.3 in front of 2.9.25
  sets up with the topic alone. These 28 rows equal those of the stand-in the triage of #212 measured, apart from the
  message. `per-message-subjects.php` on a plain 2.9.25 server, which CI does not run: the stream with the topic and
  the pattern, no consumer, and the refusal; the example of 5.17.0 fails against 5.16.0's `src/`.
- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.17.0]` without a conflict marker. Their README bullets go into a new "Upgrading
  from 5.17.0" section, and their lines that say "up to 5.16.0" about a behaviour they change say 5.17.0.

## Dated snapshot: 2026-12-10

- **5.18.0, a minor release,** ships #217 (PR #220): the transport implements Symfony Messenger's
  `ListableReceiverInterface`. `all()` reads the consumer info once (the ack floor and the live filters), walks each
  filter from floor + 1 with the leader's `STREAM.MSG.GET` and merges the walks in stream order, lazily, up to the
  limit; `find()` reads one message by its stream sequence. A listed envelope carries the new `ListedFromStreamStamp`:
  its `ack()` and `reject()` delete it by sequence in every mode, and Symfony's retry of it is always published as a
  copy. A minor: a new interface and a new public stamp, no option, and the client floor stays `^2.39.1`. The
  changelog cut is on the branch of #220, and the tag is on its merge commit.
- Its checks, on PR #220's CI (run 48456910160, head a099bde; the cut adds only docs): PHPStan clean; 2076 tests on
  PHP 8.5 with client 2.43.0 and Symfony Messenger 8.2.0, also stopped at random moments, and 2075, 9 of them skipped,
  on PHP 8.2 with the lowest releases (client 2.39.1, Messenger 7.4.0); coverage 99.85 % (2067/2070); Infection killed
  2485 of 2514 mutants, the same 29 survivors as `main`'s push run of fd02acd (none on a line #220 adds); Behat 177 of
  177 on both PHP jobs and 167 of 167 on nats-server 2.10.29; 35 of 35 examples on each job. The PHP 8.5 job finished
  in 42 minutes.
- Symfony's own commands, Worker and listeners through `CommandTester`, measured at the review on release binaries with
  the PR's `src/` (unchanged from 2bd9fd7 to a099bde): nats-server 2.10.29 and 2.15.3 with Messenger 8.2.0, 2.14.10
  with Messenger 7.4.0 and client 2.39.1. `messenger:failed:show`, show by id and `messenger:show` list by sequence;
  retry by id and remove delete; the retry without ids ends, each handler run once; the `copy`, `nak` and nats-mode
  retry of a listed message leaves 1 message stored; `stream_deny_delete: true` fails the delete with the
  `TransportException` that names the option. `all(50)` took 0.01 s, `all()` over 1000 messages 0.17 s. Not run: a
  cluster, permission refusals on a real server, Messenger 8.0 and 8.1.
- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.18.0]` without a conflict marker. Their README bullets go into a new "Upgrading
  from 5.18.0" section, and their lines that say "up to 5.17.0" about a behaviour they change say 5.18.0.
- **5.18.1, a patch release,** ships #216 (PR #223): pulls in a row whose 503 is followed by a question that finds the
  consumer (`ConsumerFound`) are one run, counted from its first pull in monotonic seconds; any pull of a `get()` that
  ends another way ends the run, and the pull after provisioning again counts toward it. Its first pull logs one
  warning; a pull that finds the run three times the client's `request_timeout` old or older throws a
  `TransportException` naming the context's `CONSUMER.MSG.NEXT` subject, with the 503 as its previous exception. The
  run is kept after the throw. A patch: no option, and the client floor stays `^2.39.1`. A new test server,
  `nats-import` (port 4234), runs the Behat scenario. The changelog cut is on the branch of #223, and the tag is on its
  merge commit.
- Its checks, on PR #223's CI (run 48486935567, head d004316; the cut adds only docs): PHPStan clean; 2086 tests on
  PHP 8.5 with client 2.44.0 and Symfony Messenger 8.2.0, also stopped at random moments, and 2085, 9 of them skipped,
  on PHP 8.2 with the lowest releases (client 2.39.1, Messenger 7.4.0); coverage 99.85 % (2097/2100); Infection killed
  2520 of 2550 mutants: the 29 survivors of `main`'s push run of be93e44, and one on a line #223 adds, `<=` for `<` in
  the bound check, which no test can tell apart, since the run's length is real time plus the test's offset and does
  not land on the bound exactly (`docs/TESTS.md` still lists 29); Behat 178 of 178 on both PHP jobs and 168 of 168 on
  nats-server 2.10.29; 35 of 35 examples on each job. The PHP 8.5 job finished in 39 minutes.
- Measured at the review on release binaries with the PR's `src/` (d004316, client 2.44.0), the issue's two accounts
  (`TARGET` imports INFO, STREAM.INFO and CONSUMER.INFO under `JS.origin.API`, not CONSUMER.MSG.NEXT) with
  `request_timeout: 1`: on nats-server 2.10.29, 2.11.17, 2.12.15, 2.14.10 and 2.15.3 one warning at the first pull,
  six empty `get()`s half a second apart, and the seventh, at 3.03 s, threw the `TransportException` naming
  `JS.origin.API.CONSUMER.MSG.NEXT.<stream>.worker`, the 503 as its previous exception; with the pull subject imported
  as well, 2.10.29 and 2.15.3 delivered all three messages.
- **5.18.2, a patch release,** ships #218 (PR #225): with `scheduled_messages` and a `stream_max_age` of N seconds,
  `send()` passes a positive delay through `delayTheStreamKeeps()` right after it reads the `DelayStamp`. A delay
  above N - 1 seconds is refused with a `TransportException` before anything is published for an application's own
  message, and cut to N - 1 seconds for Symfony's retry copy (`isSymfonyRetry()`), with one warning per transport
  object (`retry-delay-cut-to-max-age`); with N = 1 the copy goes out at once. The comparison takes the delay itself,
  with no clock. A patch, as 5.11.1 and 5.18.1 were: a silent loss becomes an exception, no option is added, and the
  client floor stays `^2.39.1`. The changelog cut is on the branch of #225, and the tag is on its merge commit.
- Its checks, on PR #225's CI (run 48518568194, head bd9432d; the cut adds only docs): PHPStan clean; 2101 tests on
  PHP 8.5 with client 2.44.2 and Symfony Messenger 8.2.0, also stopped at random moments, and 2100, 9 of them skipped,
  on PHP 8.2 with the lowest releases (client 2.39.1, Messenger 7.4.0); coverage 99.85 % (2131/2134); Infection killed
  2557 of 2587 mutants: the 30 survivors of `main`'s push run of 33e8239, none on a line #225 adds; Behat 181 of 181
  on both PHP jobs and 168 of 168 on nats-server 2.10.29; 35 of 35 examples on each job. The PHP 8.5 job finished in
  43 minutes.
- Measured at the review, unit suite only (no NATS server): the head's 2101 tests and `main`'s 2086 on one install
  (client 2.44.2, Messenger 8.2.0); the 15 new tests on `main`'s `src/`, 8 red and 7 green, as the pull request
  says; and both messages naming the topic instead of the resolved target subject pass all 2101 tests, as no test
  sends a delayed message to a subject other than the topic.
- Open pull requests with entries under `[Unreleased]`, which this cut emptied: when each next merges `main`, check that
  git did not move its entries into `[5.18.2]` without a conflict marker. Their README bullets go into a new "Upgrading
  from 5.18.2" section, and their lines that say "up to 5.18.1" about a behaviour they change say 5.18.2.
- **5.18.3, a patch release,** ships #219 (PR #226): `AbstractEnveloperSerializer::decode()` throws a
  `MessageDecodingFailedException` for an envelope whose message is a `__PHP_Incomplete_Class` (the worker lacks the
  class, or the body names `__PHP_Incomplete_Class` itself), naming the class read with `get_object_vars()`:
  `->__PHP_Incomplete_Class_Name` and `isset()` on it raise a warning and give null, an `ErrorException` under
  Symfony's debug handler. An object with no name gets the text without the parenthesis. A patch: a silent loss (an
  ACK on a bus with `allow_no_handlers`) becomes a decoding failure, settled by the rule `CLAUDE.md` records for every
  message that cannot be decoded, which TERMs in nats mode what a bus without `allow_no_handlers` NAKed; no option is
  added, and the client floor stays `^2.39.1`. The changelog cut is on the branch of #226, and the tag is on its merge
  commit.
- Its checks, on PR #226's CI (run 48552690353, head 4243088; the cut adds only docs): PHPStan clean; 2113 tests on
  PHP 8.5 with client 2.45.0 and Symfony Messenger 8.2.1, also stopped at random moments, and 2112, 12 of them skipped,
  on PHP 8.2 with the lowest releases (client 2.39.1, Messenger 7.4.0); coverage 99.85 % (2137/2140); Infection killed
  2560 of 2590 mutants: the 30 survivors of `main`'s push run of 2610650, none on a line #226 adds; Behat 181 of 181
  on both PHP jobs and 168 of 168 on nats-server 2.10.29; 35 of 35 examples on each job. The PHP 8.5 job finished in
  43 minutes.
- Measured at the review, unit suite only (no NATS server): the head's 2113 tests on Messenger 8.2.1 and on CI's
  lowest set (7.4.0, client 2.39.1; 11 skipped on PHP 8.5); the 12 new test rows on `main`'s `src/`, all red on 8.2.1
  (9 red and 3 skipped on 7.4.0); the triage's wrong shapes against them: the class read with `->` leaves 3 rows green
  (the igbinary body without a name and both Worker rows), upstream's text without the class 1 (the nats-mode Worker
  row), an `InvalidArgumentException` none, the check in `IgbinarySerializer` alone 8 (all but the README serializer's
  4); no other test of the suite turned red under any of them. Without the igbinary extension the three new
  `NatsTransportTest` tests error (4 rows) where their igbinary neighbours skip: a follow-up issue tracks it.
- As at 5.18.2, for open pull requests: when each next merges `main`, check that git did not move its entries into
  `[5.18.3]`; its README bullets go into a new "Upgrading from 5.18.3" section, and its lines that say "up to 5.18.2"
  about a behaviour it changes say 5.18.3.
