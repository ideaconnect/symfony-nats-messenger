# Symfony NATS Messenger Bridge

[![PHP Version](https://img.shields.io/badge/PHP-^8.2-787CB5?logo=php&logoColor=white)](https://php.net)
[![Symfony Version](https://img.shields.io/badge/Symfony-^7.3%20%7C%20^8.0-000000?logo=symfony&logoColor=white)](https://symfony.com)
[![Unit Tests Coverage](https://img.shields.io/badge/Coverage-99.85%25-brightgreen)](https://github.com/ideaconnect/symfony-nats-messenger/actions)
[![Mutation MSI](https://img.shields.io/badge/Mutation%20MSI-98.6%25-brightgreen)](https://infection.github.io/)
[![Functional Tests](https://img.shields.io/badge/Functional%20Tests-Behat-blue)](tests/functional)
[![License](https://img.shields.io/badge/License-MIT-green)](LICENSE)
[![CI](https://github.com/ideaconnect/symfony-nats-messenger/actions/workflows/ci.yml/badge.svg)](https://github.com/ideaconnect/symfony-nats-messenger/actions/workflows/ci.yml)
![Made in the EU](https://raw.githubusercontent.com/ideaconnect/made-in-the-eu/main/software-badge/made-in-the-eu.svg)

A Symfony Messenger transport integration for [NATS JetStream](https://docs.nats.io/nats-concepts/jetstream), enabling reliable asynchronous messaging with persistent message streaming.

## Features

- 🚀 **High-Performance Messaging** - Leverage NATS JetStream for fast, reliable message delivery
- 📦 **Symfony Integration** - Implements Messenger's `TransportInterface`, `MessageCountAwareInterface`, `SetupableTransportInterface`, `KeepaliveReceiverInterface`, `CloseableTransportInterface` and `ListableReceiverInterface`, so `messenger:show` and the `messenger:failed:*` commands work on it (see [Inspecting, Retrying and Removing Messages](#inspecting-retrying-and-removing-messages))
- ⚙️ **Configurable Consumers** - Support for multiple consumer strategies
- 🔄 **Flexible Batching** - Adjustable message batch sizes and timeouts
- 🔐 **Authentication Support** - User and password, token, NKey and JWT logins (see [NKey Authentication](#nkey-authentication)),
  also with a signer that keeps the seed out of PHP (see [External Signer](#external-signer-nonce_signer))
- 📊 **Stream Configuration** - Configurable retention policies and replication
- 📍 **Stream Placement** - Pin a stream to a JetStream cluster and to tagged servers; an option you set
  changes only its own half of an existing placement (see [Stream Placement](#stream-placement))
- 🏷️ **Stream Metadata** - Set or remove entries in a stream's metadata; the entries other tools wrote there stay
  (see [Stream Metadata](#stream-metadata))
- 🔁 **Automatic Reconnect** - Optional mode in which the NATS client recovers a lost connection and a worker
  polls through an outage instead of exiting (see [Automatic Reconnect](#automatic-reconnect))
- 🌐 **NATS Clusters** - One server in the DSN, the others learned from the cluster; failover, replicated streams
  and TLS on a cluster (see [Using a NATS Cluster](#using-a-nats-cluster))
- 🍃 **Leaf Nodes and Account Imports** - The JetStream of a hub through a leaf node, or of another account through
  an import (see [JetStream Domains and Leaf Nodes](#jetstream-domains-and-leaf-nodes))
- ↩️ **Retries by Symfony or by NATS** - Symfony's retry strategy carried out as a new message or as a NAK with
  Symfony's delay (`retry_via`), or NATS's own redelivery (see [Retry Handler Behavior](#retry-handler-behavior))
- 🧪 **Thoroughly Tested** - 2101 unit tests, ~99.9% coverage, mutation-tested (98.6% MSI)

## 🚀 This project looks for funding. Love my work? Support it! 💖

* ☕ **Buy me a coffee**: https://buymeacoffee.com/idct

* 💝 **Sponsor**: https://github.com/sponsors/ideaconnect

## Requirements

### System Requirements
- **PHP**: ^8.2
- **Symfony**: ^7.3 || ^8
- **NATS Server**: ^2.9 with JetStream enabled, ^2.10 for `additional_subjects` and `stream_metadata`, ^2.12 for
  scheduled messages support and for `!` exclusion tags in `stream_placement_tags`.

## Installation

```bash
composer require idct/symfony-nats-messenger
```

The package ships `IDCTNatsMessengerBundle`, which registers the transport factory,
the igbinary serializer, and the listener nats mode reads the failures of several handlers by (see
[Retry Handler Behavior](#retry-handler-behavior)) for you - no per-project `services.yaml` entries are required.
With Symfony Flex the bundle is enabled automatically when the package is installed or updated. Without
Flex, enable it manually:

```php
// config/bundles.php
return [
    // ...
    IDCT\NatsMessenger\IDCTNatsMessengerBundle::class => ['all' => true],
];
```

If you leave the bundle out, register the transport factory yourself. Messenger finds it by its tag, and
nothing else registers it, so without it every `nats-jetstream://` DSN fails with "No transport supports the
given Messenger DSN" (before Symfony Messenger 7.4.23 and 8.1.11 the message names the DSN instead):

```yaml
# config/services.yaml (only without the bundle)
services:
    IDCT\NatsMessenger\NatsTransportFactory:
        tags: [messenger.transport_factory]
```

A transport that names a signer in `nonce_signer` needs the factory's second argument as well, and an entry of your own
replaces the bundle's, so it needs it next to the bundle too: see [External Signer](#external-signer-nonce_signer).

> **Tested by:** `transportFactoryIsRegisteredAndTaggedForMessengerDiscovery`, `withoutTheBundleNoTransportFactorySupportsANatsDsn`, `theReadmesIgbinaryExampleGivesTheTransportTheIgbinarySerializer`, `theReadmesSetupWithoutTheBundleGivesAWorkingTransport` - the functional Behat suite also runs entirely on the bundle's service registration.

### Upgrading from 5.4 or earlier

- With Symfony Flex, updating the package adds the bundle to `config/bundles.php`, as installing it does.
  Commit that change with the update.
- The `services.yaml` entries you added for the transport keep working next to the bundle, and you can
  delete them, with one exception: the bundle does not register the `igbinary_serializer` id earlier
  versions of this README suggested. If a transport has `serializer: 'igbinary_serializer'`, change it to
  `serializer: 'IDCT\NatsMessenger\Serializer\IgbinarySerializer'` before you delete that entry, or keep
  the entry. Otherwise the container cannot be built, because the service the transport names is gone.
- Going back to 5.4 or earlier does not take the bundle out of `config/bundles.php`. The application then
  stops with `Class "IDCT\NatsMessenger\IDCTNatsMessengerBundle" not found`, and so does every
  `composer install` or `composer update` that clears the cache. Delete the line when you downgrade, and
  add it back yourself if you update again later: Flex configures a package once, and the package's entry
  in `symfony.lock` stays after the downgrade.

> **Tested by:** `theServiceEntriesUsedBeforeTheBundleKeepWorking`, `theReadmesIgbinaryExampleGivesTheTransportTheIgbinarySerializer`

### Upgrading from 5.6

Nothing to change. The [`reconnect`](#automatic-reconnect) option is off by default, and with it off the
transport recovers a lost connection as before. Two differences apply in either mode:

- A pull the server ended for its own shutdown (`409 Server Shutdown`) or for a leadership change
  (`409 Leadership Change`) is an empty batch now, not a missing consumer. With `auto_setup` the transport no
  longer runs `setup()` against a server that is going away, which failed every graceful stop of the server
  with "Failed to setup NATS stream" and ended the worker. Every other 409 keeps its meaning.
- If the application has a `logger` service, the bundle hands it to the NATS client, which writes its
  connection lifecycle at info level and its errors at error level, under Monolog's `messenger` channel (see
  [Logging](#logging)). Those lines went nowhere before.

> **Tested by:** `testAPullTheServerEndedForItsShutdownIsEmptyAndTheNextOperationChecksTheConnection`, `testA409ReportingAConfigurationErrorStaysVisible`, `theBundleHandsTheApplicationsLoggerToTheFactory`, the example `reconnect.php`

### Upgrading from 5.7.0

Nothing to change. 5.7.1 requires `idct/php-nats-jetstream-client` 2.27.1 or later, which `composer update`
installs. With `reconnect: true`, an `ack()` or `reject()` whose write is the first to notice a lost connection
now returns at once, its frame buffered for the connection the client's recovery makes, where with client 2.27.0
it waited for that recovery (see [Automatic Reconnect](#automatic-reconnect)). With the option off nothing
changes.

> **Tested by:** `testAnAcknowledgementWhoseWriteFindsTheConnectionLostReturnsAtOnceAndTheRecoverySendsIt`

### Upgrading from 5.7.1

Nothing to change in the configuration unless a transport has `nkey` or `jwt` set and no `nkey_seed`, but look at your logs and your retry settings:

- **`nkey` or `jwt` with no `nkey_seed`.** Such a transport could never connect, as the client needs the seed to sign the
  server's nonce, but it could be built. It now fails when it is built, with an `InvalidArgumentException` naming `nkey_seed`.
  Add the seed or remove the option (see [NKey Authentication](#nkey-authentication)). Until you do, the earlier error is
  visible even where nothing uses that transport:
  - `messenger:stats` showed 0 for it and exited 0. A plain `messenger:stats` now exits 1 and shows no transport; naming the
    other transports still works.
  - A worker consuming from it and from other transports stopped with the client's `requires a nonce signer` once it reached
    this one: at once if it comes first, otherwise when the transports before it had nothing to do. Under a supervisor it
    still handled their messages between restarts. It now stops when it starts and handles none.
  - A `catch (\RuntimeException)` around a dispatch to it caught the connection error, and does not catch this one.
  - A service or smoke test that builds the transport fails.
  - A subclass of `NatsTransport` that replaces the protected `$client` with its own signed client must stop passing
    `nkey` or `jwt` here, as its client has them.
- **Two other values are refused now, in the same way:** a `max_reconnect_attempts` float past the range of an int, such as
  `1e20`, `1e300` or `.inf`, or a numeric string past the largest float, such as `'1e400'`, which became an unrelated huge
  number, 0, or a negative number that the client refused, and a credential option after a second `?` or a `;` in the DSN
  query, which was a part of the option before it. So a huge number of attempts is now written as an int or a numeric string
  up to the largest float, and a value that really holds such text goes in the options, where nothing splits it.
- **Client 2.28.0 or later.** 5.8.0 requires `idct/php-nats-jetstream-client` `^2.28`, which `composer update`
  installs. The client now notices, before it writes, that the server has closed the connection while nothing read
  it, as a server that stops while a handler runs does. With `reconnect: true` the ACK of a message handled at that
  moment, and Symfony's retry copy of one that failed, go out on the connection the client recovers on another
  server, where the ACK used to be lost (the message was handled again after `ack_wait`) and the retry copy timed out
  and stopped the worker. With `reconnect: false` that write now fails at once instead of vanishing. See
  [A Handler Failing During the Loss](#a-handler-failing-during-the-loss).
- **`retry_handler: nats` with Symfony's retries on.** Up to 5.7.1, on Symfony Messenger 7.4.22 / 8.1.10 or
  later, a message whose handler failed was lost after its first failure in this setup (#90); 5.8.0 NAKs it, so
  NATS delivers it again. A transport in nats mode whose retry strategy still retries (FrameworkBundle's default
  `max_retries: 3`) now logs a warning once, through your `logger`. Set `max_retries: 0` on it (see
  [Retry Handler Behavior](#retry-handler-behavior)).
- **A failed message costs one round trip more.** The NAK or TERM of a message whose handler failed checks the
  connection with a PING first, so that it is not lost when the server went away during the handler (see
  [Losing the Connection](#losing-the-connection)). `ping_after_idle: 0` turns it off.
- **`setup()` waits for a consumer NATS is moving** after a change of `stream_replicas`, for up to 5 seconds and
  one more `request_timeout`, instead of failing (see [High Availability](#high-availability)).
- **New option `resend_on_reconnect`** (off by default): with `reconnect: true`, a send with a message id whose server
  went away before it answered is sent again on the recovered connection (see
  [Automatic Reconnect](#automatic-reconnect)).

> **Tested by:** `testNatsModeWarnsOnceThatSymfonysRetryStrategyIsOn`, `testAckNaksADeliveryWhoseRetryCopyNatsModeLeftOut`, `testSettlingAFailedDeliveryChecksTheConnectionFirst`, `testSetupAsksForTheConsumerAgainWhileTheClusterIsTemporarilyUnavailable`, `testTheAckOfAHandledMessageReachesTheServerOnTheRecoveredConnectionWithNoCheckFirst`, `testSymfonysRetryCopyAfterTheServerClosedTheConnectionDuringTheHandlerGoesOutOnTheRecoveredConnection`, `testBuildWithResendOnReconnectPropagatesToNatsOptions`, the examples `nats-retry.php`, `handler-failing-during-failover.php` and `handler-succeeding-during-failover.php`, `testBuildRejectsAnNkeyWithoutASigner`, `testBuildRejectsAJwtWithoutASigner`, `testBuildRejectsAMaxReconnectAttemptsThatDoesNotSurviveTheCastToAnInt`, `testBuildRejectsAMaxReconnectAttemptsInTheDsnThatDoesNotSurviveTheCastToAnInt`, `testBuildPassesALargeMaxReconnectAttemptsToTheClient`, `testACredentialTypedAfterASecondQuestionMarkOrASemicolonIsRefusedWithoutRepeatingIt`, `testAValueThatOnlyLooksLikeACredentialInAQueryIsAccepted`, Behat scenario `Credentials that need or exclude a signer are refused when the transport is built, on every command` (`messenger:setup-transports`, `messenger:stats` and a worker on that transport alone). `messenger:stats` naming a transport, and a worker on several transports, were measured by hand.

### Upgrading from 5.8.0

- **Client 2.29.0 or later.** The transport requires `idct/php-nats-jetstream-client` `^2.29`, which `composer update`
  installs. Its `diagnoseNoResponders()` tells a pull's 503 from a server that is going away apart from a missing
  consumer, and its JetStream API calls report a request nothing answers as `JetStreamException` code 503.
- **A pull that gets 503 costs one round trip more:** the client asks for the consumer
  (`$JS.API.CONSUMER.INFO.<stream>.<consumer>`), so that a pull in the last moments of a graceful stop of a server
  released before nats-server 2.14.10 and 2.15.3, or during lame duck mode on such a server, which gets that 503 for a
  consumer the server has already stopped, is an empty batch instead of the end of the worker (#106, see
  [Note on a server that stops](#provisioning-the-stream--consumer)). Those two releases close the client connections
  first and give no 503 from a stop. A
  missing consumer still ends a worker without `auto_setup`, as before. For a user allowed to pull but not to ask for
  consumer info, it ends it only after `request_timeout`, as the server leaves the question unanswered; allow that
  subject to have it at once.

> **Tested by:** `testA503KeepsItsReadingWhenTheServerAnswers`, `testA503KeepsItsReadingWhenNothingAnswersTwiceOnAConnectionThatStays`, `testWithTheRealClientA503FromAServerThatAnswersTheQuestionPropagates`, `testWithTheRealClientA503WhoseQuestionGoesUnansweredOnAConnectionThatStaysPropagates`

### Upgrading from 5.8.1

- **`scheduled_messages` on a NATS server before 2.12 is refused.** It never worked there: the setup succeeded, and
  every delayed message, Symfony's retry copies among them, was stored and never delivered.
  `messenger:setup-transports`, and with `auto_setup` the first send or get, now fail with `The
  'scheduled_messages' option requires NATS Server >= 2.12, ...`. Remove the option or upgrade the server. For
  Symfony's retry delays on such a server, use [`retry_via: nak`](#retrying-through-a-nak-retry_via-nak).
- **Symfony Messenger 7.3 or later.** `composer.json` allowed 7.2, on which the transport could not load since
  5.0.0.
- **The warning that Symfony's retry strategy is on in nats mode has a new text,** which names `retry_via: nak`
  (see [Retry Handler Behavior](#retry-handler-behavior)). A log filter that matches the whole line needs the new
  one.

> **Tested by:** `testSetupRefusesScheduledMessagesOnAServerWithoutSchedules`, `testSendRefusesToScheduleOnAServerWithoutSchedules`, `testNatsModeWarnsOnceThatSymfonysRetryStrategyIsOn`, the example `delayed-messages.php` (on the oldest supported server in CI). The unit suite was run by hand on Symfony Messenger 7.3.0, and on 7.2.0 the transport fails to load.

### Upgrading from 5.9.0

- **Client 2.30.0 or later.** The transport requires `idct/php-nats-jetstream-client` `^2.30`, which
  `composer update` installs. A request the server refuses for lack of permission fails at once there.
- **`scheduled_messages` on an interest stream nothing has interest in the delayed subjects of is refused,** by
  `messenger:setup-transports`, before it creates or changes the stream, and by a worker's first pull. Every delayed
  message was lost there. Remove the option, use a stream with limits or work-queue retention, or create the stream
  and a consumer on `{topic}.delayed.>` by hand first (see [Delayed / Scheduled Messages](#delayed--scheduled-messages)).
- **With `retry_via: nak`, the consumer's own `max_deliver` decides the last delivery,** which the transport reads with
  a consumer info request. Let the transport's user ask for it (`$JS.API.CONSUMER.INFO.<stream>.<consumer>`), or the
  option decides, as before, with one warning.

> **Tested by:** `testSetupRefusesScheduledMessagesOnAnInterestStreamItWouldCreateWithoutCreatingIt`, `testNakRetryPublishesTheCopyOfTheConsumersLastDeliveryWhateverTheOptionSays`, `testAConsumerThatCannotBeReadLeavesTheOptionAndIsNotAskedAgainOnThatConnection`, the Behat scenarios of `nats_delayed.feature` on an interest stream and `nats_retry_via.feature`.

### Upgrading from 5.9.1

- **An option the transport does not know is refused** when the transport is built, with the closest option named:
  `Unknown option 'max_delivers' in the DSN query of the NATS transport. Did you mean 'max_deliver'?`. Up to 5.9.x such
  an option was ignored. Correct or remove the name (see [Configuration Options](#configuration-options)).
- **A message that cannot be decoded goes to the worker on Symfony Messenger 8.1 and later,** as the decoding failure,
  as Symfony's own transports hand it on. In symfony mode Symfony's retry strategy and failure transport now see it, so
  a failure transport receives a copy of it; in nats mode it is TERMed. Before 8.1 nothing changes.
- **Only a `MessageDecodingFailedException` of the serializer is a decode failure.** Any other exception propagates
  and leaves the message for redelivery, where 5.9.x TERMed it; through FrameworkBundle, Messenger 8.1 and later
  turn that exception into one too, whenever a message type requires a signature (see
  ["What `decode()` must throw"](#creating-custom-serializers) under Creating Custom Serializers). A custom
  serializer should throw a `MessageDecodingFailedException` for a payload it cannot decode;
  `AbstractEnveloperSerializer` does so for every failure of its decoder.
- **Nats mode TERMs a failure Symfony marks as unrecoverable,** which ran on every delivery `max_deliver` allowed.
- **New warnings,** through the transport's logger: a retry published without its delay, and at setup a nats-mode
  stream from which NATS deletes a message stopped at `max_deliver` (see [Logging](#logging)). A log alert on warnings
  may fire once per worker where it did not.

> **Tested by:** `testBuildRefusesAnUnknownOption`, `testFromMessenger81AMessageThatCannotBeDecodedGoesOnAsTheDecodingFailure`, `testAnErrorOfTheSerializerOtherThanADecodingFailurePropagatesWithTheMessageUnsettled`, `testNatsModeTermsAnUnrecoverableFailureAndNaksTheRest`, `testARetryPublishedWithoutItsDelayIsLoggedOnce`, `testSetupInNatsModeWarnsAboutAStreamWhereNatsDeletesWhatMaxDeliverStops`.

### Upgrading from 5.10.0

- **A warning or notice of the application's own code while a message is unserialized is the application's again**
  (#122). A message whose `__wakeup()`, `__unserialize()` or autoloader raises one, suppressed with `@` or not, decodes
  as up to 5.9.x, and the error goes to the application's error handler. 5.10.0 made such a message one that cannot be
  decoded, and it was TERMed without its handler running. A warning of the decoder itself is still a decode failure
  (see [Creating Custom Serializers](#creating-custom-serializers)).
- **An exception the application's error handler throws for such an error propagates from the transport,** with the
  message left for redelivery after `ack_wait`, as for any exception of a serializer other than a decode failure
  (see ["What `decode()` must throw"](#creating-custom-serializers) under Creating Custom Serializers for what that
  costs, and how Messenger 8.1 and later narrow it through FrameworkBundle). Symfony's error handler throws a
  warning or notice that is not suppressed as an `ErrorException` in debug mode.
- **Client 2.30.1 or later.** The transport requires `idct/php-nats-jetstream-client` `^2.30.1`, which
  `composer update` installs (#131). With `reconnect: true` and a user allowed to pull but not to ask for consumer
  info, a pull's 503 from a server going away was an empty batch only once the client's reconnect was over: client
  2.30.0 held `get()` for the whole reconnect, and a worker inside it did not react to `messenger:stop-workers` or a
  SIGTERM until then. `get()` now returns the empty batch within `request_timeout`, while the client goes on
  reconnecting.

> **Tested by:** `decode_OfAMessageWhoseRestoreRaisesAnError_DecodesAndPassesTheErrorOn`, `testAMessageWhoseWakeupRaisesASuppressedWarningIsHandledAndAcknowledgedOnce`, `testAnExceptionOfTheApplicationsErrorHandlerPropagatesFromGetWithTheMessageUnsettled`, the Behat scenarios `A message whose __wakeup raises a suppressed warning is handled and acknowledged in nats mode` and `A message whose __wakeup raises a suppressed warning is handled and acknowledged in symfony mode`; `testWithTheRealClientAndReconnectARefusedQuestionOnAServerGoingAwayIsAnEmptyBatchWhileTheNextDialIsHeld`, `testWithTheRealClientARefusedQuestionOnAConnectionThatStaysReachesItsDeadlineAndThe503Propagates`.

### Upgrading from 5.10.1

- **Nats mode with several handlers goes by every handler's failure, in either order** (#125): a mix of an
  unrecoverable failure and an ordinary one is NAKed, whichever handler ran first, and the delivery is TERMed only
  once every handler that failed has failed for good. An application without the bundle, or a worker built by
  hand, registers `AddUnrecoverableFailureStampListener` itself (see
  [Retry Handler Behavior](#retry-handler-behavior)). With the bundle there is nothing to do.
- **`setup()` keeps the metadata and the description of a durable consumer that exists** (#145): up to 5.10.1
  every `setup()` cleared both fields; there is nothing to do (see
  [Note on the consumer's metadata and description](#provisioning-the-stream--consumer)).
- **`get()` declares Messenger's fetch size** (#150): a parameter in a comment, as `ReceiverInterface` declares
  it until Symfony 9, so Symfony's `DebugClassLoader` (the dev environment) no longer reports that `get()` will
  require it. The fetch size (`--fetch-size`, and `--concurrency` on Messenger 8.2) was never read and still is
  not: `batching` decides a pull's size (see [Batching Explained](#batching-explained)); there is nothing to do.
- **`nonce_signer` is new** (#105): an NKey or JWT login can take its signature from a service of the application, so
  the seed stays out of PHP (see [External Signer](#external-signer-nonce_signer)). Without the option nothing
  changes; an entry of your own for `NatsTransportFactory` needs its new argument `$nonceSigners` only for it.
- **`jwt` or `nkey` without a signer is refused in other words:** "The jwt option needs a signer, from nkey_seed or
  nonce_signer" and "The nkey option needs a signer, from nkey_seed or nonce_signer", where they said "needs nkey_seed".
  A log alert or a test that matches the old words needs the new ones.
- **The bundle autoconfigures the client's `IDCT\NATS\Auth\NonceSignerInterface`** with the tag
  `idct_nats_messenger.nonce_signer`. An application that autoconfigures the interface itself, in its kernel's
  `build()`, keeps its own tag, and its signers get the bundle's as well. Another bundle that autoconfigures the
  interface in its extension makes the container fail to build, as Symfony refuses to merge the autoconfiguration of
  one interface twice: `"IDCT\NATS\Auth\NonceSignerInterface" has already been autoconfigured and merge() does not
  support merging autoconfiguration for the same class/interface.` Until that bundle does it in its `build()`, leave
  this bundle out and register the factory yourself (see [Installation](#installation)).
- **`composer.json` requires `psr/container`** (`^1.1 || ^2.0`), which an application with Symfony's
  DependencyInjection has installed already.
- **A positive `nak_delay` with `retry_handler: symfony` now logs a warning once per worker and at
  `messenger:setup-transports`** (#117): the option only applies to nats mode's NAKs, and in symfony mode the
  transport TERMs a failed message while Symfony's own retry strategy times the retry, so it had no effect there.
  Nothing else changes: remove `nak_delay`, or use `retry_handler: nats`.
- **`jetstream_domain` and `jetstream_api_prefix` are new** (#173): a transport on a leaf node without JetStream of its
  own uses the JetStream of its hub, and one in an account that imports another account's JetStream API uses that one
  (see [JetStream Domains and Leaf Nodes](#jetstream-domains-and-leaf-nodes)). Without them nothing changes.
- **Client 2.34.0 or later.** The transport requires `idct/php-nats-jetstream-client` `^2.34.0`, which
  `composer update` installs: 2.34.0 is the first release whose JetStream context takes a domain or an API prefix.

> **Tested by:** `testNatsModeSettlesAFailureOfTwoHandlersByEveryExceptionThroughTheWorker`, `theListenerOfHandlerFailuresIsRegisteredOnceAfterSymfonysCopies`, the Behat scenario `With two handlers, a mix of an unrecoverable failure and an ordinary one is NAKed in either order, and TERMed once the unrecoverable one is left` (`nats_nak.feature`), the example `nats-retry-several-handlers.php`, `testSetupSendsTheLiveConsumerMetadataBackWithTheServersEntries`, `testSetupSendsTheLiveConsumerDescriptionBack`, the Behat scenario `Setup again keeps the consumer metadata and the consumer description another client wrote` (`nats_consumer.feature`), `testGetsFetchSizeParameterSilencesSymfonysDebugClassLoaderDeprecation`, `testGetDeclaresNoRealParameterSoASubclassThatOverridesItStillLoads`; `testBuildPassesTheNonceSignerServiceAndTheConfiguredNkeyToTheClient`, `anAutoconfiguredNonceSignerServiceReachesTheClient`, `theServiceEntriesUsedBeforeTheBundleKeepWorking`, `anApplicationsOwnFactoryEntryWithoutTheNonceSignersRefusesATransportThatNamesOne`, `theReadmesFactoryEntryWithNonceSignersGivesTheClientTheService`, `testBuildRejectsAnNkeyWithoutASigner`, `testBuildRejectsAJwtWithoutASigner`, `anApplicationThatAutoconfiguresTheNonceSignerInterfaceItselfKeepsItsTagAndGetsTheBundles`, `anotherBundlesExtensionThatAutoconfiguresTheNonceSignerInterfaceIsRefusedWhenTheContainerIsBuilt`; `testGetWarnsOnceAboutANakDelayThatHasNoEffect`, `testSetupAloneWarnsOnceAboutANakDelayThatHasNoEffect`, `testSendNeverWarnsAboutANakDelayThatHasNoEffect`, `testNoNakDelayWarningFromGetSetupOrSend`, `testNakDelayWarningGoesNowhereWithoutALoggerAndGetSetupAndSendStillRun`; `testBuildAcceptsAJetStreamDomainOrApiPrefixFromTheOptionsAndTheDsnQuery`, `testBuildRefusesAJetStreamDomainOrApiPrefixTheClientWouldRefuse`, `testTheContextOfARealConnectHasTheApiPrefixOfTheDomainOrThePrefix`, `testSetupGetAndTheMessageCountSendTheirRequestsUnderTheDomainOrThePrefix`, the Behat feature `nats_leaf_node.feature`, the example `leaf-node.php`.

### Upgrading from 5.11.0

- **A worker whose user may not pull now stops with an error naming the subject to grant** (#130). `get()` throws
  Symfony's `TransportException`, `Cannot pull from NATS stream "<stream>", consumer "<consumer>". Grant the worker
  permission to publish to "$JS.API.CONSUMER.MSG.NEXT.<stream>.<consumer>".`, so `messenger:consume` exits nonzero,
  where up to 5.11.0 each refused pull ended as an empty one: the worker idled without an error, a time limit ended
  it with 0, and the messages waited. A worker that may pull sees no change; one that may not needs that grant (see
  [Permissions a Worker Needs](#permissions-a-worker-needs), which also names the refusals the client does not see).
- **With `retry_via: nak`, a read of the consumer that fails on the connection or gets no answer within
  `request_timeout` no longer stops the worker** (#127): the value read before, or the `max_deliver` option, decides
  that retry with one warning, as for a JetStream error, and the next retry asks again. Up to 5.11.0 the read's
  exception left the send of the retry and stopped `messenger:consume`, which lost the last delivery `max_deliver`
  allows. An alert that watches for a stopped worker sees that warning instead; there is nothing else to do (see
  [Retrying through a NAK](#retrying-through-a-nak-retry_via-nak)).
- **Client 2.36.1 or later.** The transport requires `idct/php-nats-jetstream-client` `^2.36.1`, which
  `composer update` installs: 2.36.1 is the first release that fails a pull refused for lack of permission instead of
  ending it as an empty one.

> **Tested by:** `testPullRefusedForLackOfPermissionFailsWithATransportExceptionAndLeavesTheUsualIdleCheck`, `testAutoSetupPullRefusedForLackOfPermissionFailsWithATransportException`, the Behat scenario `A worker whose user may not pull stops with the permission it needs` (`nats_pull_permission.feature`), the example `refused-pull.php`; `testAConsumerReadThatFailsOnTheConnectionOrTimesOutLeavesTheOptionForThisRetryAndIsAskedAgain`, `testAConsumerReadThatFailsOnTheConnectionOrTimesOutLaterLeavesTheValueReadBefore`, `testAConsumerReadThatFailsOtherwisePropagatesFromTheSendOfTheRetry`, the Behat feature `nats_retry_via_consumer_info.feature`, the example `retry-via-nak-consumer-info.php`.

### Upgrading from 5.11.1

- **`inbox_prefix` is new** (#195): the prefix of every inbox the transport's client subscribes to, so that a worker's
  user can be granted `<prefix>.>` instead of `_INBOX.>` (see
  [A User Limited to Its Own Inbox Prefix](#a-user-limited-to-its-own-inbox-prefix)). Without it nothing changes.
- **Client 2.39.1 or later.** The transport requires `idct/php-nats-jetstream-client` `^2.39.1`, which
  `composer update` installs: 2.39.1 is the first release whose pull inbox follows the inbox prefix.

> **Tested by:** `testTheBuilderHandsThePrefixToTheClient`, `testTheBuilderRefusesAPrefixThatIsNotASubjectOfNonEmptyTokens`, `testEveryInboxOfTheTransportIsUnderThePrefix`, the Behat feature `nats_inbox_prefix.feature`, the example `inbox-prefix.php`.

### Upgrading from 5.12.0

- **With `jetstream_domain` or `jetstream_api_prefix`, the warning about a consumer the user may not read names the
  subject to grant** (#194). With `retry_via: nak`, a worker whose user may not ask for consumer info logs a warning
  that ends with `Let this user ask for consumer info (<subject>).` The subject is now the one the server refused:
  `$JS.<domain>.API.CONSUMER.INFO.<stream>.<consumer>` with `jetstream_domain`, and
  `<prefix>.CONSUMER.INFO.<stream>.<consumer>` with `jetstream_api_prefix`. Up to 5.12.0 it was
  `$JS.API.CONSUMER.INFO.<stream>.<consumer>` with either option, a subject the transport does not use then. Without
  either option the warning is unchanged. A log alert that matches the old subject needs the new one; the grants are
  in [Permissions a Worker Needs](#permissions-a-worker-needs).

> **Tested by:** `testTheUnreadableConsumerWarningNamesTheSubjectJetstreamDomainOrApiPrefixQualifies`, the Behat feature `nats_retry_via_consumer_info.feature` and the example `retry-via-nak-consumer-info.php` (the warning without either option).

### Upgrading from 5.12.1

- **A change of the leader of a worker's consumer no longer ends the worker** (#201). In a cluster a pull gets 503
  while its consumer's leader changes, after a crash of the server that led it or a stop of it on nats-server 2.15.3,
  and the question the transport then asks about the consumer goes unanswered. Up to 5.12.1 the 503 propagated after
  `request_timeout` and `messenger:consume` stopped, with `reconnect: true` too. Now the transport asks once more, and
  a consumer that question finds makes that `get()` an empty one, of up to `request_timeout`. Nothing to change in
  the configuration; a supervisor that restarted such workers restarts fewer. Such empty `get()`s in a row now last at
  most three times `request_timeout`, after which the worker stops (see
  [Upgrading from 5.18.0](#upgrading-from-5180)).
- **A worker whose user may pull but not ask for consumer info stops on a missing consumer after twice
  `request_timeout`** (#201, #131), where it stopped after `request_timeout`: the server refuses the question at once,
  the client watches the connection until `request_timeout`, and the transport now asks once more. With the grant of
  `$JS.API.CONSUMER.INFO.<stream>.<consumer>` the server answers at once (see
  [Permissions a Worker Needs](#permissions-a-worker-needs)).

> **Tested by:** `testA503WhoseQuestionFindsTheConsumerIsAnEmptyBatch`, `testA503OfThePullAfterProvisioningAgainWhoseQuestionFindsTheConsumerIsAnEmptyBatch`, `testA503KeepsItsReadingWhenTheQuestionAskedAgainIsAnsweredWithoutTheConsumer`, `testA503KeepsItsReadingWhenNothingAnswersTwiceOnAConnectionThatStays`, `testWithTheRealClientA503WhoseQuestionAskedAgainFindsTheConsumerIsAnEmptyBatch`, `testWithTheRealClientARefusedQuestionOnAConnectionThatStaysReachesItsDeadlineAndThe503Propagates`.

### Upgrading from 5.12.2

- **`scheduled_messages` follows the JetStream the transport uses** (#193). `setup()` and the send of a delayed
  message ask that JetStream for its API level, once per connection and under `jetstream_domain` or
  `jetstream_api_prefix` when one is set, where up to 5.12.2 they read the release of the server they are connected
  to. On a leaf node before 2.12 in front of a hub of 2.12 or later, `messenger:setup-transports` and delayed
  messages now work, where they were refused. On a leaf node of 2.12 or later in front of an older hub, both are now
  refused before the setup writes anything: up to 5.12.2 the setup failed only after it had written the stream
  without message schedules, and every delayed message sent afterwards was stored on the hub and never delivered.
  Without a leaf node nothing changes (see [Delayed / Scheduled Messages](#delayed--scheduled-messages)).
- **With `scheduled_messages`, the transport's user publishes to `$JS.API.INFO`**, or to `$JS.<domain>.API.INFO`
  with `jetstream_domain` (see [Permissions a Worker Needs](#permissions-a-worker-needs)). A user without that
  permission gets the version check of 5.12.2, and the client logs one error line for the refused request on each
  connection.
- **The refusals say what decided after their first words.** `The 'scheduled_messages' option requires NATS Server
  >= 2.12, but the JetStream of this account reports API level 1, and message schedules need API level 2.`, or
  `reports no API level` for a server before 2.11, and for a level that could not be read the connected server's
  version and the client's reason. The refusal of a delayed send ends with `The delayed message was not sent: a
  JetStream without message schedules would store it and never deliver it.`, where it said "this server would store
  it". A log alert that matches `The 'scheduled_messages' option requires NATS Server >= 2.12` or `The delayed
  message was not sent` still matches.

> **Tested by:** `testSetupAndADelayedSendGoOnWhenTheJetStreamHasSchedulesThoughTheConnectedServerIsOlder`, `testSetupAndADelayedSendAreRefusedWhenTheJetStreamHasNoSchedules`, `testTheApiLevelIsReadOncePerConnection`, `testARefusedReadOfTheLevelIsForgottenWithItsConnection`, `testARefusedReadOfTheLevelLeavesItToTheVersionOfAnOlderServer`, `testARefusedReadOfTheLevelLeavesItToTheVersionOfANewerServer`, `testALevelReadThatGetsNoAnswerLeavesThisCallToTheVersionAndIsAskedAgain`, `testALevelReadThatFailsOtherwisePropagates`, `testScheduledMessagesAskForTheApiLevelUnderTheDomainOrThePrefix`, the Behat scenario `A transport with scheduled messages on a leaf node older than 2.12 sets up and its delayed messages arrive through the hub` (`nats_leaf_node.feature`), the example `delayed-messages.php`.

### Upgrading from 5.13.0

- **`stream_metadata` is new** (#139): `setup()` sets the entries it names in the stream's metadata and removes an
  entry given null, and every entry it does not name stays (see [Stream Metadata](#stream-metadata)). Without the
  option nothing changes. With it, `setup()` needs NATS 2.10 or later and is refused on an older server before it
  creates or updates the stream.
- **`setup()` no longer fails on a stream whose metadata names are `0`, `1`, ... in that order** (#139), as another
  tool can write them: up to 5.13.0 such a map went back to the server as a JSON list, which it refuses with
  `invalid JSON` (measured on nats-server 2.10.29; from 2.11 on, the server's own `_nats.` entries keep the map a
  map). There is nothing to do.

> **Tested by:** `testSetupPassesStreamMetadataOnCreate`, `testSetupUpdateSetsTheConfiguredEntriesInTheLiveMetadata`, `testSetupRefusesStreamMetadataOnAServerWithoutIt`, `testSetupGoesOnWhenTheServerMayHoldStreamMetadataOrNoneIsSet`, the Behat scenarios of `nats_stream_metadata.feature`, the example `stream-metadata.php`; the data set `not set: live names that are decimal integers go back as an object` of `testSetupUpdateSetsTheConfiguredEntriesInTheLiveMetadata`.

### Upgrading from 5.14.0

- **`additional_subjects` is rolled out in two steps,** as a process of 5.14.0 or older that runs `setup()` narrows
  the consumer to the topic: see "Rolling it out and back" under [Per-Message Subjects](#per-message-subjects).
- **`setup()` keeps the filters of a durable consumer that exists, with `additional_subjects` or without:** a topic
  renamed in the DSN, with the stream and the consumer name kept, is added beside the old one on NATS 2.10 and
  later, where 5.14.0 replaced it. The old one stays on the consumer until you remove it with `nats consumer edit`
  (see "Removing a pattern" under [Per-Message Subjects](#per-message-subjects)). A server before 2.10 gets the
  topic, as before.

> **Tested by:** `testSetupAddsARenamedTopicBesideTheOldOneOnAnExistingConsumer`, `testSetupSendsTheTopicAloneToAJetStreamBeforeNats210`.

### Upgrading from 5.15.0

- **`stream_metadata` on a leaf node under `jetstream_domain` follows the hub's JetStream where it can** (#204). A
  leaf node before 2.10 in front of a hub of 2.11 or later now sets the stream up, where 5.15.0 refused it: before it
  refuses a connected server before 2.10, the setup asks for the JetStream API level (`$JS.<domain>.API.INFO`, once
  per connection). A connected server of 2.10 or later gets no such request. A hub before 2.10 behind a leaf node of
  2.10 or later, where 5.15.0 set the stream up without its entries, now fails `setup()` after the write (`... but
  after the create the stream '<stream>' lacks the entries it sets (...)`), and so does every setup after it: remove
  `stream_metadata` or upgrade the hub. A leaf node of 2.9 in front of a hub of 2.10 is still refused. On a server
  before 2.10 without a leaf node the setup is still refused, after that one request, and the message now says what
  the level read gave (`... which would drop it, and the JetStream of this account reports no API level ...`); a log
  alert that matches its first words, `The 'stream_metadata' option requires NATS Server >= 2.10`, still matches.

> **Tested by:** `testSetupGoesOnWithStreamMetadataWhenTheJetStreamReportsALevelThoughTheConnectedServerIsOlder`, `testSetupRefusesStreamMetadataOnAServerWithoutIt`, `testSetupRefusesStreamMetadataOnAnOlderServerWhenTheLevelCannotBeRead`, `testStreamMetadataAndScheduledMessagesReadTheApiLevelOncePerConnection`, `testARefusedReadOfTheLevelIsSharedByStreamMetadataAndScheduledMessages`, `testSetupGoesOnWhenTheServerMayHoldStreamMetadataOrNoneIsSet`, `testSetupFailsWhenTheWrittenStreamLacksTheEntriesStreamMetadataSets`, `testSetupGoesOnWhenTheWrittenStreamHasTheEntriesStreamMetadataSets`.

### Upgrading from 5.16.0

- **`additional_subjects` follows the JetStream that holds the stream, not the connected server** (#212). `setup()`
  no longer reads the connected server's release for it. It reads the stream the JetStream returns, the create's
  reply or, for a stream that exists, the stream before the update: from NATS 2.10 on its config has a `compression`
  setting, before 2.10 it has none. No request is added. What changes:
  - A leaf node before 2.10 under `jetstream_domain` in front of a hub of 2.10 or later now sets up, where 5.16.0
    refused it.
  - A leaf node of 2.10 or later in front of a hub before 2.10 is now refused before the consumer is touched. 5.16.0
    added the patterns to the stream, rewrote the consumer without any filter, so that it read the whole stream and
    other transports' messages with it, and then failed. If you ran that pair, check the consumer's filters with
    `nats consumer info` and put them back.
  - Without `additional_subjects` too, a leaf node before 2.10 in front of a hub of 2.10 or later no longer narrows a
    consumer's filters to the topic: the consumer keeps the filters it has, as on any server of 2.10 or later. A
    topic renamed through a leaf node of 2.10 or later in front of a hub before 2.10 now gets the topic alone, as on
    a plain server before 2.10, where 5.16.0 failed the setup and left the consumer without a filter.
  - On a plain server before 2.10 the setup is still refused. A new stream is now created, with the patterns, before
    the refusal, and no consumer; 5.16.0 created nothing. A stream that exists is not changed.
  - The message keeps its first words, `The 'additional_subjects' option requires NATS Server >= 2.10`, so a log alert
    that matches them still matches. What follows names the stream and what was written (`... but the stream
    '<stream>' as it exists has no 'compression' setting, ... Nothing was written.`), no longer the connected server's
    release.

> **Tested by:** `testSetupRefusesAdditionalSubjectsWhenTheCreatedStreamShowsAJetStreamBeforeNats210`, `testSetupRefusesAdditionalSubjectsBeforeItUpdatesTheExistingStreamOfAJetStreamBeforeNats210`, `testTheFirstSetupOfATransportThatHasNotConnectedRefusesAdditionalSubjectsOnAJetStreamBeforeNats210`, `testSetupGoesOnWithAdditionalSubjectsWhenTheStreamShowsNats210ThoughTheConnectedServerIsOlder`, `testSetupKeepsTheFiltersOfAnExistingConsumerWhenTheStreamShowsNats210ThoughTheConnectedServerIsOlder`, `testSetupSendsTheTopicAloneToAJetStreamBeforeNats210`, `testSetupLetsAStreamReplyThatCannotTellThroughWithAdditionalSubjects`, `testSetupDescribesAFilterSubjectsRefusalOfTheClientWithoutBlamingTheConnectedServer`; on a plain server before 2.10, the example `per-message-subjects.php` (a branch CI does not reach: its oldest server is 2.10). The leaf-node pairs were measured by hand in the triage of #212, with a stand-in of this rule, on nats-server 2.9.25, 2.10.29, 2.11.17 and 2.15.3: the test stack has no NATS 2.9.

### Upgrading from 5.17.0

- **The transport implements Symfony Messenger's `ListableReceiverInterface`** (#217): `messenger:failed:show`,
  `messenger:failed:retry <id>` and `messenger:failed:remove` work on a NATS failure transport, `messenger:show`
  (Symfony Messenger 8.2) on any NATS transport, and so do 8.2's `FailedMessageRepository` and the filters
  `--class-filter`, `--failed-after` and `--failed-before`. Where they refused a NATS transport, they now list its
  messages, whose id is the stream sequence (see
  [Inspecting, Retrying and Removing Messages](#inspecting-retrying-and-removing-messages), which also names the
  subjects to grant). What changes for a NATS failure transport:
  - `messenger:failed:retry` without ids lists the waiting messages instead of pulling them, as Symfony does for every
    listable transport: it goes through all of them and ends, where it took one message per run and then waited for
    the next. With `-n` it still needs ids, or on Symfony Messenger 8.2 a filter, as on every transport.
  - A message these commands retried, removed or redispatched is deleted from the stream. It used to stay there until
    the stream's limits removed it. On a stream with `stream_deny_delete: true` the delete is refused, with a
    `TransportException` that names the option, and the message stays.
  - The process that runs them reads the stream and its consumer and deletes from the stream, with the transport's
    credentials, which need the three subjects named there.

> **Tested by:** `testTheTransportIsListable`, `testRetryingEveryFailedMessageHandlesEachOnceAndEnds`, `testSettlingAListedEnvelopeDeletesItBySequenceOnly`, `testTheRetryOfAListedEnvelopeIsPublishedAndTheOriginalDeleted`, `testADeleteTheStreamDeniesNamesTheOption`, `testARefusedReadNamesTheSubjectToGrant`, `testARefusedDeleteNamesTheSubjectToGrant` (`ListableReceiverTest`), the Behat feature `nats_failed_messages.feature`, the example `failed-messages.php`.

### Upgrading from 5.18.0

- **A worker whose pulls keep getting 503 while its consumer exists stops after three times `request_timeout`**
  (#216). Since 5.13.0 a pull whose 503 is followed by a question that finds the consumer is an empty `get()`, as
  while the consumer's leader changes in a cluster (#201), and nothing bounded that. A worker in an account that
  imports another account's JetStream API (`jetstream_api_prefix`) with consumer info but without
  `$JS.API.CONSUMER.MSG.NEXT.>` got such a 503 at every pull, and polled for ever without an error or a log line while
  `messenger:stats` showed the messages waiting. Now the first such pull logs a warning, any pull that ends another way
  (messages, an empty pull, another status, an error) starts the count again, and once such pulls in a row have
  lasted three times `request_timeout` (30 s at the default 10 s) `get()` throws a `TransportException`, and
  `messenger:consume` stops, as up to 5.12.1 it stopped at the first pull with the 503:
  `Cannot pull from NATS stream "<stream>", consumer "<consumer>": for <N> s every pull got no responders (503), though
  consumer info finds the consumer, so nothing serves "<pull subject>". Check the account's import or export of that
  subject, or a subject mapping.` If a worker stops with it, let the account reach the subject it names (see
  [JetStream Domains and Leaf Nodes](#jetstream-domains-and-leaf-nodes)). The leader changes measured for #201 and
  again for #216 kept one `get()` empty, well within the bound.

> **Tested by:** `testPullsWhoseQuestionFindsTheConsumerStopTheWorkerOnceTheyLastThreeTimesTheRequestTimeout`, `testAPullThatEndsOtherwiseEndsTheRunOfPullsWhoseQuestionFindsTheConsumer`, `testThePullAfterProvisioningAgainCountsTowardTheRunOfPullsWhoseQuestionFindsTheConsumer`, `testTheRunOfPullsWhoseQuestionFindsTheConsumerNamesThePullSubjectOfTheContext`, `testWithoutALoggerTheRunOfPullsWhoseQuestionFindsTheConsumerStillStopsTheWorker` (`GracefulStopPullTest`), the Behat scenario `A worker whose account imports the JetStream API without the pull subject stops naming that subject` (`nats_account_import.feature`).

### Upgrading from 5.18.1

- **With `scheduled_messages` and `stream_max_age`, a delayed message that the stream would not keep until it is due
  is refused, and Symfony's retry copy waits at most `stream_max_age` less a second** (#218). A waiting delayed message
  is a message of the stream, so the stream's max age removed it before it was due: the publish was acknowledged, and
  the message was lost without an exception or a log line. A delay must now stay at least a second below
  `stream_max_age` (the delivery time is rounded up to a whole second):
  - A delayed `dispatch()` of the application's own that does not fit now throws a `TransportException`, where it used
    to vanish, and nothing is published. Shorten the delay or set a longer `stream_max_age`.
  - Symfony's retry copy whose delay does not fit waits `stream_max_age` less a second instead, as a `max_delay` of
    that value would make it, and the first such retry of a worker logs a warning. Give the retry strategy that
    `max_delay` to keep the warning away. With `stream_max_age: 1` no delay fits, and the copy is published at once.
  - Without `stream_max_age` (0), or without `scheduled_messages`, nothing changes.

  See [Delayed / Scheduled Messages](#delayed--scheduled-messages).

> **Tested by:** `testAnApplicationsDelayedMessageTheStreamWouldNotKeepIsRefused`, `testRetriesTheStreamWouldNotKeepAreCutToTheLongestDelayThatFitsWithOneWarning` (`NatsTransportTest`), the Behat scenarios `A delayed message longer than the stream keeps it is refused, and nothing is stored` (`nats_delayed.feature`) and `With scheduled_messages a retry copy longer than stream_max_age waits stream_max_age less a second` (`nats_retry_copy.feature`), the example `delayed-messages.php`.

### Upgrading from 5.18.2

- **The copy of a skipped or redispatched message that carries a deduplication id gets a `Nats-Msg-Id` of its own**
  (#230, #232). With `deduplicate: true` on the transport a message failed on or on its failure transport, or with a
  `DeduplicationIdStamp` of the application's, the skip of `messenger:failed:retry` and a redispatch
  (`messenger:failed:retry --redispatch`, `FailedMessageRepository::redispatch()` of Symfony Messenger 8.2) lost the
  message within the stream's duplicate window (2 minutes unless `stream_duplicate_window` says otherwise): the copy
  had the id of the failure copy it replaces or of the message's first send, JetStream acknowledged it as a duplicate
  and stored nothing, and the command deleted the original and ended with exit code 0. A redispatch lost a message a
  worker could not decode (its class not deployed there yet), which Symfony Messenger 8.1 and later keep in the
  failure transport as the decoding failure, the same way: its copy had the id of the first send, which was inside
  the failure's payload (#232). Now:
  - An envelope that `all()` or `find()` reads from a stream gets a new, sendable stamp,
    `IDCT\NatsMessenger\Stamp\CopiedFromStreamStamp` (the stream and the sequence), when it carries a
    `DeduplicationIdStamp`, and when it is a decoding failure, whatever its payload carries: a deduplication id inside
    the payload is one the transport cannot read. Any other envelope gets no new stamp. The stamp travels with the
    copy, whose `Nats-Msg-Id`, when it has one, ends with `:copy-of:<stream>:<sequence>`, and with the retries and the
    failure copy of a redispatched message. The ids of a first send, of Symfony's retries and of the failure copy of a
    message never read so stay as they were.
  - Upgrade the workers before you skip or redispatch such a message, which includes every decoding failure you
    redispatch, with a deduplication id or without one. A worker on 5.18.2 or earlier has no class for
    the stamp: with Symfony's `PhpSerializer` (`messenger.transport.native_php_serializer`) it cannot decode a copy
    that carries it, and handles it as a message that cannot be decoded; with the transport's default
    `IgbinarySerializer` the stamp decodes as an incomplete object and the message is handled. Check a serializer of
    your own the same way.
  - Nothing changes in the configuration.

  See [Duplicate Protection](#duplicate-protection) and
  [Inspecting, Retrying and Removing Messages](#inspecting-retrying-and-removing-messages).
- **The refusal of the transport's consumer on a work-queue stream whose subjects another consumer reads now names
  that consumer and the ways out** (#237). NATS refuses such a consumer with err_code 10100 (`filtered consumer not
  unique on workqueue stream`). The `RuntimeException` of `setup()` keeps its first words and the server's, and goes
  on after them to name the consumers whose filters take this transport's and to give three ways out. Every caller
  gets it: a send's and a get's `auto_setup`, and `messenger:setup-transports`. A log alert that matches
  `Failed to setup NATS stream '<stream>': filtered consumer not unique on workqueue stream` still matches. Every
  other refusal keeps its text.
  - On this refusal only, `setup()` reads the stream's consumer list (`$JS.API.CONSUMER.LIST.<stream>`), which the
    consumer management API that `auto_setup` and `messenger:setup-transports` need already covers (see
    [Permissions a Worker Needs](#permissions-a-worker-needs)). A user who may not read the list gets "another
    consumer of the stream" in place of the names, and the client logs one error line for the refused request at
    each such refusal (measured on NATS 2.10.29 and 2.15.4).
  - Nothing changes in the configuration, and what a send's setup creates is unchanged. For an application that only
    sends, see [An Application That Only Sends](#an-application-that-only-sends).
- **`decode()` is now given `extra`: `['subject' => $subject]`, the subject the message was stored under** (#243).
  Symfony's own serializers (`PhpSerializer`, `Serializer`) and this bridge's `AbstractEnveloperSerializer` read
  only `body` and `headers`, so they are unaffected. A serializer of your own that requires the encoded envelope to
  have exactly `body` and `headers`, or that stores the whole array as it is given, now sees the extra key. A
  decoding failure (`MessageDecodingFailedException::wrap()`, Symfony Messenger 8.1 and later) carries `extra`,
  since it is built from the same array. A failure transport keeps that `extra` when its serializer stores the PHP
  object (`PhpSerializer`, FrameworkBundle's default, and `IgbinarySerializer`). Symfony's `Serializer` stores only
  the original body and headers, so the subject is lost there. See
  [Creating Custom Serializers](#creating-custom-serializers).
  - Nothing changes in the configuration.
- **`setup()` (and so `messenger:setup-transports` and a send's or get's `auto_setup`) no longer fails with err_code
  10052 (`subject "orders.>" overlaps with "orders.created"`) on an existing stream whose wildcard already covers the
  topic, an `additional_subjects` entry or `{topic}.delayed.>`, and it leaves the stream's subjects as they are**
  (#241).
  - Because setup now goes through, it writes the transport's stream options over that stream, as it does on any
    existing stream (see [Multi-Subject Streams](#multi-subject-streams)). If `stream_max_age`, `stream_max_bytes`,
    `stream_max_messages` and `stream_max_messages_per_subject` are left unset, those limits become unlimited: on a
    stream made with `orders.>`, max age 3600 s, 1000 messages, 1 MiB and 100 per subject, a transport on
    `orders.created` without stream options turned `max_age` to 0 and the other three to -1 (measured on nats-server
    2.10.29 and 2.15.3). Set those options to the stream's values before you run `messenger:setup-transports` or
    turn `auto_setup` on against such a stream.
  - A transport whose own pattern covers a subject already on the stream is still refused, as before (see
    [Multi-Subject Streams](#multi-subject-streams)).
  - Nothing changes in the configuration.
- **A message with an empty body is given to `decode()` instead of being dropped** (#245). `get()` TERMed every message
  with an empty body and logged nothing, and `all()` and `find()` left it out, so a message that a serializer encoded
  to an empty body (Protobuf does, with every field at its default value) was published and then dropped by the worker.
  Only a marker of the server, an empty body with a `Nats-Marker-Reason` header, is still dropped.
  - From Symfony Messenger 8.1 on, an empty body the serializer refuses goes through the retry strategy and to the
    failure transport (nats mode TERMs it). That includes an empty message another application published: the
    transport's serializers and Symfony's refuse it.
  - Before 8.1 it stops the worker, and `all()` and `find()` delete it and throw, as for any body that cannot be
    decoded.
  - A serializer of your own now gets `''`. One that throws something other than a `MessageDecodingFailedException`
    for it, as `json_decode('', flags: JSON_THROW_ON_ERROR)` does, can leave the message unsettled: the worker stops,
    and the message comes back after `ack_wait`, for ever without `max_deliver` (see
    ["What `decode()` must throw"](#creating-custom-serializers)).
  - Nothing changes in the configuration.
- **A failed `get()` throws Symfony's `TransportException`, with the exception it failed with as the previous one**
  (#249). `get()` let the client's `ConnectionException` out when the connection was refused or lost, its
  `JetStreamException` when the pull failed (503 for a missing consumer without `auto_setup`), and a plain
  `\RuntimeException` when `auto_setup` failed. `ReceiverInterface::get()` declares a `TransportException`, and from
  Symfony Messenger 8.2 on a transport's `cooldown_strategy` takes only that type, so the option had no effect on an
  outage of NATS: the worker ended, and its other transports with it. The message is the same as before.
  - Code of your own that calls `get()` and catches one of those types, or reads the exception's code, now catches
    `Symfony\Component\Messenger\Exception\TransportException` and reads `getPrevious()`. When `auto_setup` failed, that
    is the `\RuntimeException` of `setup()`, with the client's exception as its previous one in turn. A
    `catch (\RuntimeException)` still catches all of them. An alert that matches the class needs the same change, one
    that matches the message does not.
  - A worker whose transport has a `cooldown_strategy` no longer ends at such a failure, a lasting one such as a missing
    consumer included. See
    [Keeping a Worker's Other Transports Running](#keeping-a-workers-other-transports-running-cooldown_strategy) for
    the values to start with and for what the option does not cover.
  - Without the option a worker ends as before, and the console prints both exceptions.
  - `send()`, `ack()`, `reject()` and `setup()` throw what they threw, and an exception of the serializer still leaves
    `get()` as it was thrown.
  - Nothing changes in the configuration.
- **With the PHP extension `event` loaded, a worker run with `--keepalive` now keeps a message whose handler is in one
  long asynchronous wait**, such as a slow HTTP response through amphp (#251). Up to 5.18.2 no keepalive went out before
  the wait was over, so NATS gave the message to another worker each time `ack_wait` ran out: with `ack_wait` 3, at 3
  and 6 s of a wait of 8 s.
  - A handler whose wait never ends therefore keeps its message too, where NATS used to give it to another worker.
    Without the extension this has always been so. Give such a wait a timeout of its own.
  - Nothing changes in the configuration.

  See [Long-Running Handlers](#long-running-handlers---keepalive).

> **Tested by:** `testSendNamesTheStreamMessageACopyWasReadFromLastInItsMessageId` (`NatsTransportTest`), `testAListedEnvelopeNamesTheMessageItWasReadFromOnlyWhenItCarriesADeduplicationId`, `testAListedDecodingFailureNamesTheMessageItWasReadFromWhateverItCarries`, `testASkippedMessageWithADeduplicationIdStaysInTheFailureTransport`, `testARedispatchedMessageWithADeduplicationIdIsStoredOnItsTransport`, `testARedispatchedMessageThatAWorkerCouldNotDecodeIsStoredOnItsTransport`, `testARedispatchedMessageThatFailsAgainGetsARetryAndAFailureCopyOfItsOwn`, `testASkipWhoseCopyIsStoredAlreadyDeletesTheOriginalAndKeepsOneCopy`, `testARedispatchWhoseCopyIsStoredAlreadyDeletesTheOriginalAndKeepsOneCopy` (`ListableReceiverTest`), `testTheSerializersKeepIt`, `testARedispatchKeepsIt` (`CopiedFromStreamStampTest`), the Behat scenarios `With deduplicate a failed message skipped by messenger:failed:retry stays in the failure transport`, `With deduplicate a failed message redispatched by messenger:failed:retry is stored on its transport` and `With deduplicate a message the worker could not decode, redispatched by messenger:failed:retry, is stored on its transport` (`nats_failed_messages.feature`), the example `failed-messages.php`; `testSetupNamesTheConsumerThatReadsTheWorkQueueSubjects`, `testSendWithAutoSetupNamesTheConsumerThatReadsTheWorkQueueSubjects`, `testGetWithAutoSetupNamesTheConsumerThatReadsTheWorkQueueSubjects`, `testTheWorkQueueRefusalNamesAConsumerThatReadsAnAdditionalSubject`, `testTheWorkQueueRefusalNamesAConsumerWithoutAFilterOnce`, `testTheWorkQueueRefusalNamesNeitherTheOwnConsumerNorOneOnAnotherSubject`, `testAWorkQueueRefusalWhoseConsumerListFailsNamesNoConsumer`, `testAnotherConsumerRefusalThanTheWorkQueueOneReadsNoConsumerList`, `testAMoveAndScaleRejectionReadsNoConsumerListUnlikeTheWorkQueueRefusal` (`NatsTransportTest`), the Behat scenario `A send with auto setup next to the worker's consumer on a work-queue stream fails naming it` (`nats_auto_setup.feature`); `testSetupLeavesOutADesiredSubjectAWildcardOnTheStreamAlreadyCovers`, `testSetupStillRefusesWhenADesiredPatternCoversAnExistingSubject` (`SubjectRoutingTest`), the Behat scenario `Setup leaves the topic out of a stream whose wildcard subject already covers it, and still sets up and consumes` (`nats_setup.feature`); `testSetupUpdateResetsUnsetStreamLimitsToUnlimited` (`NatsTransportTest`); `testGetGivesDecodeTheArrivalSubjectOfEachMessageAsExtra`, `testGetGivesDecodeTheTopicAsExtraWithoutAdditionalSubjects`, `testFromMessenger81TheDecodingFailureCarriesTheArrivalSubjectAsExtra` (`SubjectRoutingTest`), `testAllAndFindGiveDecodeTheStoredSubjectAsExtra`, `testFromMessenger81AllGivesTheDecodingFailureTheStoredSubjectAsExtra` (`ListableReceiverTest`); `testAFailureStoredByPhpSerializerKeepsTheSubjectTheMessageArrivedOn` (`SubjectTypeSerializerTest`); `testAFailedGetThrowsATransportExceptionOverTheFailure`, `testAnExceptionOfTheSerializerLeavesGetAsItWasThrown`, `testAWorkerWithACooldownStrategyGoesOnWithItsOtherTransportAndPullsAgainAfterTheCooldown` (`FailedGetTest`); `testTheFirstMessageStartsOneUnreferencedTimerAndAnEmptyPullNone`, `testCloseEndsTheTimerAndTheNextMessageStartsAnother`, `testCloseEndsTheTimerOfATransportThatLostItsConnection`, `testATransportOutOfScopeLeavesNoTimer`, `testATransportThatOnlySendsHasNoTimer`, `testWithTheEventExtensionAnAlarmDuringOneLongWaitReachesKeepalive` (`KeepaliveTimerTest`), the Behat scenario `A message handled for longer than ack_wait is not redelivered while keepalive runs` (`nats_keepalive.feature`).

### Logging

The NATS client reports what it does with the connection through a PSR-3 logger: the connection's lifecycle
(connected, reconnected, closed) at info level, a reconnect attempt that failed at warning level, and its
errors at error level. Among the errors is the only trace of acknowledgements lost to an outage with
[`reconnect: true`](#automatic-reconnect): `Reconnect exhausted: N bytes of buffered publishes were discarded`.
There is no debug-level chatter, so a wired logger costs a few lines per connection.

The transport writes lines of its own to the same logger, each warning once per transport object:

- a warning when a transport in nats mode leaves out a retry Symfony's retry strategy sent, i.e. when
  `max_retries` is above 0 with `retry_handler: nats` (see [Retry Handler Behavior](#retry-handler-behavior));
- a warning when a retry of Symfony's goes out without its delay, naming why (no `scheduled_messages`, the last
  delivery `max_deliver` allows, a retry that lost its delivery token, or the retry of a message
  `messenger:failed:retry` read by its id, which no NAK can carry), and with `retry_via: nak` when the
  consumer's `max_deliver` differs from the option or cannot be read
  (see [Retrying through a NAK](#retrying-through-a-nak-retry_via-nak));
- a warning when a retry of Symfony's waits less than its delay with `scheduled_messages`, as the delay is longer than
  `stream_max_age` less a second (see [Delayed / Scheduled Messages](#delayed--scheduled-messages));
- a warning from `setup()` in nats mode on a stream from which NATS deletes a message that reached
  `max_deliver`, though not from the setup `auto_setup` runs for a send, which a PHP-FPM process runs once per
  request; and with `scheduled_messages` a warning when the stream and its consumers could not be read;
- a warning when a positive `nak_delay` has no effect, with `retry_handler: symfony`, where the transport TERMs a
  failed message and Symfony's own retry strategy times the retry (#117); from `get()` and from `setup()` run
  directly (`messenger:setup-transports`), not from the setup a send's `auto_setup` runs, for the same reason as
  above (see [Retry Handler Behavior](#retry-handler-behavior));
- a warning from `get()` when a pull gets no responders (503) though consumer info finds the consumer, once for each
  run of such pulls rather than once per transport object: normal for a moment while the consumer's leader changes, and
  the worker stops if it lasts three times `request_timeout` (see [Upgrading from 5.18.0](#upgrading-from-5180));

With the bundle, the application's `logger` service is handed to the factory, tagged for Monolog's
`messenger` channel, so the client's lines land next to the worker's. Without that service, or without the
bundle, the client gets no logger, as before 5.7.0. To wire one yourself, give it to the factory, which hands
it to every transport it creates, or to a transport constructed directly, as the fourth constructor
argument: `new NatsTransport($dsn, $options, $serializer, $logger)`. The fifth is the services `nonce_signer` can
name (see [External Signer](#external-signer-nonce_signer)).

```yaml
# config/services.yaml (without the bundle, with a logger)
services:
    IDCT\NatsMessenger\NatsTransportFactory:
        arguments: ['@?logger']
        tags: [messenger.transport_factory]
```

With signers as well, name the arguments, as the entry in [External Signer](#external-signer-nonce_signer) does.

> **Tested by:** `testBuildPassesTheLoggerToTheClientAndNoneByDefault`, `createTransport_HandsTheFactorysLoggerToTheClient`, `theBundleHandsTheApplicationsLoggerToTheFactory`, `theFactoryIsTaggedForMonologsMessengerChannel`, `testAReconnectThatGivesUpWithABufferedAcknowledgementIsReportedToTheLoggerAndTheNextOperationFails`, `testNatsModeWarnsOnceThatSymfonysRetryStrategyIsOn`, `testGetWarnsOnceAboutANakDelayThatHasNoEffect`, `testSetupAloneWarnsOnceAboutANakDelayThatHasNoEffect`, `testSendNeverWarnsAboutANakDelayThatHasNoEffect`, `testNoNakDelayWarningFromGetSetupOrSend`, `testNakDelayWarningGoesNowhereWithoutALoggerAndGetSetupAndSendStillRun`, `testASendThatIsNoRetryLeavesTheDelayWarningForTheFirstRetry`, `testRetriesTheStreamWouldNotKeepAreCutToTheLongestDelayThatFitsWithOneWarning`, `testAConsumerUnreadableForTwoReasonsIsLoggedOnce`, `testAConsumersLimitThatChangesIsLoggedOnce`, `testPullsWhoseQuestionFindsTheConsumerStopTheWorkerOnceTheyLastThreeTimesTheRequestTimeout`, `testAPullThatEndsOtherwiseEndsTheRunOfPullsWhoseQuestionFindsTheConsumer`, the examples `reconnect.php` and `cluster-failover.php`

### Development Setup

For contributors and development:

```bash
# Install dependencies
composer install

# Run static analysis and the default unit test suite after every modification
composer test

# Start NATS server for testing
composer nats:start

# Run unit tests with coverage
composer test:unit

# Set up functional tests
composer test:functional:setup

# Run functional tests
composer test:functional

# Stop NATS server
composer nats:stop
```

## Quick Start

### 1. Configure NATS Server

Ensure your NATS server has JetStream enabled:

```bash
nats-server -js
```

### 2. Set Up Transport in Symfony

Add the NATS transport to your Symfony Messenger configuration:

```yaml
# config/packages/messenger.yaml
framework:
  messenger:
    transports:
      nats_transport:
        dsn: 'nats-jetstream://localhost:4222/my-stream/my-topic'
        options:
          consumer: 'my-consumer'
          batching: 5
          max_batch_timeout: 1.0

    routing:
      'App\Message\MyAsyncMessage': nats_transport
```

> **Tested by:** `testReadmeDsnExamplesParseSuccessfully[README: quick-start transport]`, `testReadmeConfigurationOptionsAreAccepted`, `testReadmeBatchingExamplesAreAccepted`, `testReadmeTimeoutExamplesAreAccepted`

### 3. Configure Custom Serializers (Optional)

This transport ships with a high-performance `IgbinarySerializer`, but under the Symfony framework it is **not** selected automatically. Symfony Messenger always resolves a serializer and passes it to the transport factory - its framework default is the native `PhpSerializer` - so to use igbinary you must set the transport's `serializer:` key explicitly (shown below). The transport's *own* igbinary auto-selection (and the `PhpSerializer` fallback, with an `E_USER_WARNING`, when `ext-igbinary` is unavailable) only applies when you construct `NatsTransport` directly without passing a serializer, e.g. outside the framework.

#### Using IgbinarySerializer (recommended)

```yaml
# config/packages/messenger.yaml
framework:
  messenger:
    transports:
      nats_transport:
        dsn: 'nats-jetstream://localhost:4222/my-stream/my-topic'
        serializer: 'IDCT\NatsMessenger\Serializer\IgbinarySerializer'
        options:
          consumer: 'my-consumer'
```

The `IDCT\NatsMessenger\Serializer\IgbinarySerializer` service the `serializer:` key refers to is
registered by `IDCTNatsMessengerBundle` (see [Installation](#installation)), so the configuration
above works as-is. Only when the bundle is not enabled do you need to register it yourself, next to the
transport factory:

```yaml
# config/services.yaml (only without the bundle)
services:
    IDCT\NatsMessenger\Serializer\IgbinarySerializer: ~
```

Like Symfony's own serializers, it leaves out the stamps Symfony marks as not to be sent
(`NonSendableStampInterface`), such as the `AckStamp` a worker adds to the message it handles, so a message
Symfony re-sends for a retry or to the failure transport is serialized without them. Any serializer extending
`AbstractEnveloperSerializer` does the same.

> **Tested by:** `createTransport_UsesProvidedSerializer`, `serialize_WithValidEnvelope_ReturnsSerializedString`, `decode_WithValidEncodedEnvelope_ReturnsEnvelope`, `testConstructorWithoutIgbinaryDoesNotCrash`, `theReadmesIgbinaryExampleGivesTheTransportTheIgbinarySerializer`, `theReadmesSetupWithoutTheBundleGivesAWorkingTransport`, `aSignedMessageSurvivesTheSerializerUnderEveryIdTheBundleGivesIt`, `encode_EnvelopeAWorkerIsHandling_EncodesWithoutItsNonSendableStamps`, `encode_WithNonSendableStamps_LeavesThemOutAndKeepsTheRest`, Behat scenario `Failed message routed to Symfony failure transport via TERM with the igbinary serializer`

#### Creating Custom Serializers

You can create your own serializer by extending `AbstractEnveloperSerializer`:

```php
use IDCT\NatsMessenger\Serializer\AbstractEnveloperSerializer;
use Symfony\Component\Messenger\Envelope;

class MyCustomSerializer extends AbstractEnveloperSerializer
{
    protected function serialize(Envelope $envelope): string
    {
        // Your custom serialization logic
        return serialize($envelope);
    }

    protected function deserialize(string $data): mixed
    {
        // Your custom deserialization logic
        return unserialize($data);
    }
}
```

> **Tested by:** `readmeCustomSerializerExample_EncodeDecode_RoundTrips`, `readmeCustomSerializerExample_DecodeInvalidBody_ThrowsException` - the exact code above is compiled and exercised via `ReadmeExampleSerializer` in the unit tests.

**What `decode()` receives.** Besides `body` and `headers`, `decode()` is given `extra`: `['subject' => $subject]`,
the subject the message was stored under - the topic without `additional_subjects`, whichever subject it arrived on
with them, and, for a delayed message, the subject it was scheduled for (never the `{topic}.delayed.<uuid>` subject
it waited under). `extra` is given on every delivery `get()` yields and every message `all()` and `find()` list, on
every Symfony Messenger release this bridge supports, from this release on. It is metadata the receiving transport
adds, not part of what `encode()` produced, so a serializer must not need it for a message it can decode otherwise:
the one below reads it only for a message without a `type` header, and one without either is a decoding failure.

The `body` can be the empty string: a serializer may encode a message to it, as Protobuf does for a message whose fields
all have their default value, with the class in a header or taken from `extra['subject']`. `get()`, `all()` and
`find()` give such a body to `decode()` as any other. A serializer that cannot read it throws a
`MessageDecodingFailedException`. `AbstractEnveloperSerializer` does so before `deserialize()` runs, so a serializer
whose messages can be empty implements `SerializerInterface` itself. A marker of the server never reaches `decode()`:
an empty body with a `Nats-Marker-Reason` header, which NATS 2.11 and later can store where the max age of a stream
with `subject_delete_marker_ttl` removed the last message of a subject. `get()` TERMs it, and `all()` and `find()`
leave it out.

> **Tested by:** `testGetGivesAnEmptyBodyToDecode`, `testGetTermsAMarkerOfTheServerWithoutDecodingIt`, `testGetDecodesAMessageWithABodyAndAMarkerHeader`, `testFromMessenger81AnEmptyBodyTheSerializerRefusesGoesOnAsTheDecodingFailure`, `testBeforeMessenger81AnEmptyBodyTheSerializerRefusesIsTermedAndItsErrorThrown` (`NatsTransportTest`), `testAllAndFindGiveDecodeAnEmptyBody`, `testAllLeavesOutAMarkerOfTheServer`, `testFindOfAMarkerOfTheServerIsNull`, `testAListingKeepsAMessageWithABodyAndAMarkerHeader` (`ListableReceiverTest`), the example `empty-body.php`.

A serializer that has several message classes on one transport, one per subject, can pick the class from
`extra['subject']` instead of guessing from the body:

```php
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

final class SubjectTypeSerializer implements SerializerInterface
{
    private const TYPES = ['orders.created' => OrderCreated::class, 'orders.cancelled' => OrderCancelled::class];

    public function __construct(private SerializerInterface $inner)
    {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        if (!isset($encodedEnvelope['headers']['type'])) {
            $type = self::TYPES[$encodedEnvelope['extra']['subject'] ?? ''] ?? null;
            if ($type === null) {
                throw new MessageDecodingFailedException('No type header, and no message class for the subject.');
            }
            $encodedEnvelope['headers']['type'] = $type;
        }

        return $this->inner->decode($encodedEnvelope);
    }

    public function encode(Envelope $envelope): array
    {
        return $this->inner->encode($envelope);
    }
}
```

The `type` header is checked first because a retry goes back to the subject the message arrived on
(`testSendPublishesARetryToTheSubjectTheMessageArrivedOn`), not necessarily the class's own mapped subject, and a
retry and a failure-transport copy are Symfony-encoded, with `type` and the stamps that count retries in their
headers: a serializer that ignored an existing `type` header would misread those. Wire it as a service that
decorates Symfony's own serializer, `messenger.transport.symfony_serializer`:

```yaml
# config/services.yaml
services:
    App\Serializer\SubjectTypeSerializer:
        decorates: messenger.transport.symfony_serializer
        arguments: ['@.inner']
```

The transport has to name that serializer in its `serializer:` key: by default FrameworkBundle gives a transport
without one `PhpSerializer`, and the class is never called. The failure transport names `PhpSerializer`:

```yaml
# config/packages/messenger.yaml
framework:
  messenger:
    failure_transport: failed
    transports:
      orders:
        dsn: 'nats-jetstream://localhost:4222/my-orders-stream/orders.created'
        serializer: messenger.transport.symfony_serializer
        options:
          additional_subjects: ['orders.cancelled']
      failed:
        dsn: 'nats-jetstream://localhost:4222/my-failed-stream/my-failed-topic'
        serializer: messenger.transport.native_php_serializer
```

**Retrying from the failure transport.** From Symfony Messenger 8.1 on, a message without a `type` header on a subject
the map does not name goes to the failure transport as the decoding failure. `PhpSerializer` keeps its `extra`, so a
retry finds the class once the map names the subject. With Symfony's `Serializer` on the failure transport,
`extra['subject']` is by then the failure transport's own subject, and the retry fails with the same error. Deploy the
new map before the retry: from 8.1.11 on, `messenger:failed:retry` deletes a message that cannot be decoded again
(with `--redispatch`, Messenger 8.2 and later, the message stays in the failure transport). `PhpSerializer`
unserializes what it reads, so allow only the application's own workers to publish to the failure transport's topic
(see [Security Considerations](#security-considerations)).

**Trust.** A `SigningSerializer`'s signature covers the body and the headers, never `extra` (symfony/messenger
v8.2.2, `SigningSerializer::getSignedPayload()`), so a message class picked from the subject is not covered by one.
Symfony's `InteropSerializer`, made for messages another application publishes, leaves `extra` out of what its
`message_type` closure gets, which is why the example above is a serializer of its own rather than a
`message_type` closure. A serializer that trusts the subject to name the message class is trusting it as much as
the right to publish there: anyone who can publish to a mapped subject can make the serializer pick that class.

> **Tested by:** `tests/unit/Serializer/SubjectTypeSerializerTest.php` (the exact code above, with a recording inner serializer so `symfony/serializer` stays out of `require-dev`): `testDecodeAddsTheTypeHeaderFromTheSubjectWhenThereIsNone`, `testDecodeLeavesAMessageWithATypeHeaderUnchanged`, `testDecodeWithoutExtraIsADecodingFailure`, `testDecodeOfASubjectOutsideTheMapIsADecodingFailure`, `testAFailureStoredByPhpSerializerKeepsTheSubjectTheMessageArrivedOn`.

**What `decode()` must throw.** What decides is the serializer the transport gets, not only what `decode()` throws.
Through FrameworkBundle, Symfony Messenger 8.1 and later put a `SigningSerializer` around every transport
serializer whenever a message type requires a signature, as Symfony's own handlers of `RedispatchMessage`,
`RunCommandMessage` and `RunProcessMessage` do
([wiring in `MessengerBundle`](https://github.com/symfony/messenger/blob/v8.2.0/MessengerBundle.php#L677-L682),
removed only when no message type requires one
([`MessengerPass`](https://github.com/symfony/messenger/blob/v8.2.0/DependencyInjection/MessengerPass.php#L263-L271));
on 8.1.12 [`MessengerPass`](https://github.com/symfony/messenger/blob/v8.1.12/DependencyInjection/MessengerPass.php#L200-L211)
decorates every transport serializer). That wrapper turns any exception of `decode()` into a
`MessageDecodingFailedException`
([thrown from 8.1.11 on](https://github.com/symfony/messenger/blob/v8.1.11/Transport/Serialization/SigningSerializer.php#L129-L131),
[returned as the decoding failure before that, by reading](https://github.com/symfony/messenger/blob/v8.1.9/Transport/Serialization/SigningSerializer.php#L127-L128),
for 8.1.0 to 8.1.10, neither measured here), so the serializer it wraps never meets any other exception: the
message is one that cannot be decoded (see
[what makes a message one that cannot be decoded](#retry-handler-behavior) below), and the worker runs on. A fault
that passes (a schema registry or a key service that is away) costs the message unless a failure transport keeps
it, measured without one on Messenger 8.1.12 and 8.2.0.

Before Symfony Messenger 8.1
([which only catches a signature failure](https://github.com/symfony/messenger/blob/v7.4.24/Transport/Serialization/SigningSerializer.php#L109-L111)),
and for a transport built without the bundle, as `serializer-exception.php` builds it, what `decode()` throws
decides: a `MessageDecodingFailedException` makes it one that cannot be decoded; any other exception leaves `get()`
as it is thrown. With any other exception, nothing settles the message: `messenger:consume` stops with the
exception, NATS delivers the message again after `ack_wait` to whichever worker pulls next, and that worker stops
too, for ever without `max_deliver`. From Symfony Messenger 8.1.12 on, with `batching` above 1 and no bundle
wrapper in the way, the other messages of that pull are not handled either and come back too. Messenger 8.2's
`cooldown_strategy` does not catch it either way, since it takes only a `TransportException` of `get()`.

On every release, throw a `MessageDecodingFailedException` for a payload the serializer cannot read: this is what
Symfony's Doctrine, Redis and AMQP transports do with their own decoders, and it lets a fault that passes leave a
good message for later. A serializer that extends `AbstractEnveloperSerializer` gets a `MessageDecodingFailedException`
for every exception `deserialize()` throws, with that exception as its previous one, so a fault that passes is a decode
failure there too, as it is in Symfony's own serializers. A serializer that has to tell the two apart implements
Symfony's `SerializerInterface` itself: it throws a `MessageDecodingFailedException` for a payload it cannot read,
and lets an exception about its own services through. `max_deliver` bounds the redeliveries: after that many
deliveries NATS stops delivering the message and publishes
`$JS.EVENT.ADVISORY.CONSUMER.MAX_DELIVERIES.<stream>.<consumer>`, whose payload names the stream sequence
(`stream_seq`) and the deliveries. Whether the message stays in the stream depends on the stream (see
[what the stream keeps after `max_deliver`](#retry-handler-behavior) below). With `retry_via: nak`, keep
`max_deliver` above `max_retries + 1` (see [`retry_via: nak`'s own `max_deliver`](#retry-handler-behavior) below).

> **Tested by:** `testAnErrorOfTheSerializerOtherThanADecodingFailurePropagatesWithTheMessageUnsettled`, `testTheWorkerReadingTheWholePullFirstLeavesNoMessageHandledWhenTheSecondsDecodeFails`, `decode_WhoseDeserializeThrows_ThrowsMessageDecodingFailedWithTheCause`, the Behat scenarios `An exception of the serializer other than a decoding failure is handled as this Symfony Messenger release handles it` and `An exception of the serializer other than a decoding failure is handled as this Symfony Messenger release handles it, with max_deliver: 1` (`nats_term.feature`), the example `serializer-exception.php`.

**Which warnings make a message one that cannot be decoded.** `decode()` turns into a `MessageDecodingFailedException`
an exception `deserialize()` throws, and a warning or notice the decoder raises itself, whatever the application's
error handler does with warnings: one the outermost `igbinary_unserialize()` or `unserialize()` call raises (igbinary
warns about a payload that is not igbinary, cut short or with bytes after its data; PHP's `unserialize()`, from PHP 8.3,
about bytes after the end of a payload, whose value it still returns), and one raised by code running on the serializer
object: `deserialize()`, inherited or not, and the methods it calls on it. Unserializing a message also runs the
application's code: the `__wakeup()` or `__unserialize()` of the message and of each object in it, and the autoloader
that loads their classes. A warning or notice that code raises, suppressed with `@` or not, goes to the error handler
there was, as every deprecation does, or to PHP's own when there was none or it returns false, and the message decodes.
5.10.0 made such a message one that cannot be decoded, and it was TERMed without its handler running (#122). A codec
that is an object of its own, which `deserialize()` calls, counts as the application's code: have it throw a
`MessageDecodingFailedException` for a payload it cannot decode, rather than go on with what it could read.

PHP gives the error handler there was back without the error levels it was set for, so it is called for every level: a
handler set with `set_error_handler($handler, E_WARNING)` is called for an `E_USER_NOTICE` too, and should check the
type it gets. An exception it throws propagates from `decode()` as it is, not as a decode failure, so the transport
leaves the message for redelivery after `ack_wait`, as for any other exception of a serializer, and the worker stops
(see ["What `decode()` must throw"](#creating-custom-serializers) above for what that costs, and how Messenger 8.1
and later narrow it through FrameworkBundle). Symfony's error handler throws a warning or notice that is not
suppressed as an `ErrorException` in debug mode.

> **Tested by:** `readmeCustomSerializerExample_OfAMessageWhoseRestoreRaisesAnError_DecodesAndPassesTheErrorOn`, `readmeCustomSerializerExample_OfAMessageWhoseClassAnAutoloaderLoadsWithAWarning_DecodesAndPassesTheWarningOn`, `decode_OfAPayloadWithATrailingByte_ThrowsMessageDecodingFailedWhereverUnserializeIsCalled`, `decode_OfAPayloadCutShort_ThrowsMessageDecodingFailedWhereverUnserializeIsCalled`, `decode_OfAMessageWhoseClassAClosureOfDeserializeLoads_DecodesAndPassesTheWarningOn`, `decode_WhoseInheritedDeserializeRaisesANotice_ThrowsMessageDecodingFailed`, `decode_WhoseCodecHelperRaisesAWarningItself_PassesItOnAndDecodes`, `decode_WhoseErrorHandlerThereWasThrows_PropagatesItsExceptionAsItIs`, `decode_WhoseErrorHandlerThereWasLeavesTheErrorToPhp_DecodesAndPhpRecordsIt`, `decode_OfAPayloadIgbinaryCannotRead_ThrowsMessageDecodingFailedWithItsWarning`, `testAMessageWhoseWakeupRaisesASuppressedWarningIsHandledAndAcknowledgedOnce`, `testAnExceptionOfTheApplicationsErrorHandlerPropagatesFromGetWithTheMessageUnsettled`, the Behat scenarios `A message whose __wakeup raises a suppressed warning is handled and acknowledged in nats mode` and `A message whose __wakeup raises a suppressed warning is handled and acknowledged in symfony mode`.

For reference implementations, see:
- `src/Serializer/IgbinarySerializer.php` - Binary serialization
- `src/Serializer/AbstractEnveloperSerializer.php` - Base class

### 4. Send Messages

```php
use App\Message\MyAsyncMessage;
use Symfony\Component\Messenger\MessageBusInterface;

class MyController
{
    public function __construct(private MessageBusInterface $bus) {}

    public function send(): void
    {
        $this->bus->dispatch(new MyAsyncMessage('Hello NATS!'));
    }
}
```

> **Tested by:** `testSendPublishesEncodedBodyWithoutHeaders`, `testSendUsesPublishWithHeadersWhenHeadersArePresent`, Behat scenario `Complete message flow - send, check stats, consume, verify`

### 5. Handle Messages

```php
use App\Message\MyAsyncMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class MyAsyncMessageHandler
{
    public function __invoke(MyAsyncMessage $message): void
    {
        echo "Processing: " . $message->getText();
    }
}
```

> **Tested by:** Behat scenarios `Complete message flow - send, check stats, consume, verify`, `Send and consume messages with a custom consumer name`, and `High-volume message processing with file output verification` - handlers are exercised through real `messenger:consume` runs.

### 6. Consume Messages

```bash
symfony console messenger:consume nats_transport
```

> **Tested by:** Behat scenarios `Complete message flow - send, check stats, consume, verify`, `Send and consume messages with a custom consumer name`, and `Partial message consumption with multiple consumers` - the Behat context runs `messenger:consume` as a Symfony CLI process.

## Examples

[`examples/`](examples/) holds runnable scripts, one per behaviour, that use the transport directly against
the test server and print `OK` when what they show held:

| Example | Shows |
|---|---|
| `send-and-consume.php` | `setup()`, sending, the queue depth, receiving and acknowledging |
| `duplicate-protection.php` | `DeduplicationIdStamp` and `deduplicate: true`: a message sent again is stored once |
| `per-message-subjects.php` | `additional_subjects` and `NatsSubjectStamp`: a message to the topic and a stamped one go through the one consumer in the order sent, and Symfony's retry of the stamped message is a copy on its subject, handled on the second run |
| `nats-retry.php` | `retry_handler: nats` with Symfony's default retry strategy: NATS redelivers a message whose handler failed, and the transport warns that the strategy is on; a message that cannot be decoded is TERMed, and stops a worker only before Symfony Messenger 8.1; an unrecoverable failure runs once |
| `nats-retry-several-handlers.php` | `retry_handler: nats` with two handlers of one message, one failing for good and the other once: the first delivery is NAKed in either order of the handlers, with `max_retries` 0 and 3, and the second is TERMed once the unrecoverable failure is left alone; two handlers failing for good are TERMed at once |
| `serializer-exception.php` | a serializer whose `decode()` throws something other than a `MessageDecodingFailedException`: without `max_deliver`, two `get()` calls an `ack_wait` apart both throw it, with the delivery still pending acknowledgement; with `max_deliver: 2`, `get()` throws it twice and then returns nothing, with `MAX_DELIVERIES` published for the delivery and nothing pending |
| `empty-body.php` | a serializer that leaves out default values, so that two of three messages have an empty body: `all()` lists all three and `get()` receives them; from NATS 2.11 on, the marker of an expired message is TERMed without being decoded |
| `retry-via-nak.php` | `retry_via: nak`: Symfony's retry strategy decides, and NATS redelivers the failed message after a NAK with Symfony's delay; a message Symfony gives up on is TERMed, with one copy in the failure transport |
| `retry-via-nak-edge-cases.php` | `retry_via: nak` at its edges: a delivery nobody settled, a message that cannot be decoded, the `reject()` of older Symfony Messenger releases, a message published with a retry count, what the builder refuses, and a consumer whose `max_deliver` the option does not say |
| `retry-via-nak-past-max-deliver.php` | `retry_via: nak` with a low `max_deliver`: the retry of the last delivery it allows goes out as a copy, so Symfony's strategy runs to its end |
| `retry-via-nak-consumer-info.php` | `retry_via: nak` with a consumer that cannot be read: a read of its `max_deliver` that gets no answer, or that the server refuses, leaves the option to decide with one warning, and the worker carries on, a batch included |
| `retry-via-nak-server-behaviour.php` | what the server does with a NAK retry it holds: a delay too long for it, a retry longer than `stream_max_age`, and a consumer with a `backoff` |
| `retry-via-nak-across-a-restart.php` | a NAK retry that waits while the server restarts is still redelivered, once |
| `retry-via-copy-or-nak.php` | the same failure under `retry_via: copy` and `nak`: a second consumer on the subject, `max_ack_pending: 1`, and a 0.3 s retry |
| `retry-via-copy.php` | `retry_via: copy`, the default: a message that keeps failing is retried through copies that run at once, then TERMed with one failure copy; one given up on without a failure transport stays on a limits stream and leaves a work-queue or interest one; an unrecoverable failure runs once; a recoverable one is retried past `max_retries`; a message that cannot be decoded |
| `failed-messages.php` | Symfony's `messenger:failed:show`, `messenger:failed:retry` and `messenger:failed:remove` on a NATS failure transport with `retry_via: nak`: the messages are listed by their stream sequence without consuming them, a retried or removed one is deleted, the retry of one that fails again is kept as a copy, and a retry without ids ends; `messenger:show` on Symfony Messenger 8.2; with `deduplicate: true` on the transport the messages failed on, a skipped message stays and, on 8.2, a redispatched one is stored on its transport |
| `nats-retry-backoff.php` | `retry_handler: nats` with a `backoff`: it spaces out the NAKs that carry `nak_delay` and the deliveries nobody settled, and not a plain NAK |
| `delayed-messages.php` | `scheduled_messages`: a delayed message arrives when its time has come, on NATS 2.12 and later; an older server is refused, at `setup()` and at the send, and so is an interest stream nothing has interest in the delayed subjects of |
| `request-timeout.php` | `request_timeout`, and sending again, with the same deduplication id, a message whose send timed out |
| `keepalive.php` | `keepalive()` from a SIGALRM handler, as `messenger:consume --keepalive` calls it |
| `connection-checks.php` | `ping_after_idle`, and a new dial once the connection is gone |
| `jwt-login.php` | `jwt` with `nkey_seed`: a user of a server in operator mode logs in; its JWT with another user's seed and an expired JWT are refused by the server, and the JWT alone when the transport is built |
| `creds-login.php` | `creds_file`: a user logs in from its `.creds` file, then as another user once that user's file replaced it, and is refused by the server once an expired user's file is in its place; `creds_file` next to a `jwt` and a missing file are refused when the transport is built |
| `nkey-login.php` | `nkey_seed`: a user the server knows by its public key logs in; a seed it does not know is refused by the server, and the public key alone or a seed next to a password when the transport is built |
| `external-signer.php` | `nonce_signer` with `nkey`: a signer that asks another process, which holds the seed, logs in; a signing process with another user's seed is refused by the server, and a signer with neither `nkey` nor `jwt` or next to a seed when the transport is built |
| `token-login.php` | `token`: a client logs in with the server's token, and a wrong one is refused |
| `refused-pull.php` | a worker whose user may not pull: `get()` fails at once with the `TransportException` naming the subject to grant, and a worker that may pull then receives the waiting message |
| `inbox-prefix.php` | `inbox_prefix`: a user who may subscribe only under its own prefix counts, receives and acknowledges with the option; without it `send()` and `setup()` fail naming `_INBOX.>`, a pull fails on `_INBOX.JS.FETCH.<id>`, and the count reads 0 |
| `leaf-node.php` | `jetstream_domain`: a transport on a leaf node without JetStream sets up, sends, counts, receives and acknowledges through the hub's JetStream, and without the option `setup()` meets no JetStream responder |
| `reconnect.php` | `reconnect: true`: a worker polls through a restart of its server, and `auto_setup` recreates the memory stream the restart lost |
| `cluster-failover.php` | `reconnect: true` on a cluster: a worker carries on through another server when the one it is connected to stops |
| `handler-failing-during-failover.php` | both retry modes on a cluster: a handler fails while the worker's server stops, and the worker carries on through another server; the message comes back at once as Symfony's retry copy, or `nak_delay` later in nats mode |
| `handler-succeeding-during-failover.php` | both retry modes on a cluster: a handler succeeds while the worker's server stops, and its ACK reaches the cluster through another server, so the message is not handled again |
| `nats-retry-on-a-cluster.php` | `retry_handler: nats` with `max_deliver` on a cluster: NATS deletes a message stopped at `max_deliver` from an interest stream, and `setup()` warns about it; a work-queue stream keeps it |
| `stream-placement.php` | `stream_placement_tags` and `stream_placement_cluster` on a cluster, and staging a move with a replica change |
| `stream-metadata.php` | `stream_metadata`: entries set in a stream's metadata next to the ones another tool wrote, and one removed, on the test server and on a cluster |

`composer nats:start` runs a three-server JetStream cluster, next to the single test servers, for the examples
whose row says "on a cluster";
[`examples/README.md`](examples/README.md#the-test-cluster) describes it, and
[Using a NATS Cluster](#using-a-nats-cluster) what they mean for an application.

```bash
composer nats:start
composer examples                   # or one at a time: php examples/keepalive.php
```

> **Tested by:** CI runs `composer examples` after the functional suite, on the latest and the oldest supported NATS.

## Configuration Guide

### DSN Format

```
nats-jetstream://[user:password@]host:port/stream-name/topic-name
```

> **Tested by:** `testBuildWithValidDsnReturnsConfiguration`, `testBuildWithoutPathThrowsException`, `testBuildWithoutTopicThrowsException`, `createTransport_WithValidDsn_ReturnsNatsTransportInstance`

**Examples:**

```yaml
# Default port (4222)
nats-jetstream://localhost/my-stream/my-topic

# Custom port
nats-jetstream://localhost:5000/my-stream/my-topic

# With authentication
nats-jetstream://user:password@localhost:4222/my-stream/my-topic

# With query parameters
nats-jetstream://localhost/my-stream/my-topic?consumer=worker&batching=10

# TLS transport scheme
nats-jetstream+tls://localhost:4222/my-stream/my-topic
```

> **Tested by:** `testReadmeDsnExamplesParseSuccessfully` - each DSN above is parsed through the configuration builder via a dedicated data provider case.

### Configuration Options

```yaml
framework:
  messenger:
    transports:
      nats_transport:
        dsn: 'nats-jetstream://localhost:4222/my-stream/my-topic'
        options:
          # Consumer Configuration
          consumer: 'my-consumer'           # Consumer group name (default: 'client')
          additional_subjects: null         # Subject patterns the stream and this consumer cover next to
                                            # the topic, so a message stamped with NatsSubjectStamp reaches
                                            # the same consumer (list, or comma-separated in the DSN).
                                            # See "Per-Message Subjects". Needs NATS >= 2.10.

          # Performance Tuning
          batching: 5                       # Messages per batch (default: 1)
          max_batch_timeout: 1.0            # Timeout in seconds for batch fetching (default: 1)
          connection_timeout: 1.0           # Connection (dial) timeout in seconds (default: 1)
          ping_after_idle: 30               # Seconds the connection may go unused before the next
                                            # operation checks it with a PING and dials again if the
                                            # server does not answer (default: 30; 0 turns it off).
                                            # See "Losing the Connection".
          request_timeout: 10               # Seconds to wait for the server's reply to a publish,
                                            # an ack_sync ACK, setup() or a message count (default: 10)

          # Connection Resilience
          reconnect: false                  # Who recovers a lost connection (default: false)
                                            # false => the operation in flight fails and the transport dials
                                            #          again on the next one; a worker exits and is restarted
                                            #          (unless its transport has a cooldown_strategy)
                                            # true  => the NATS client re-dials in the background and the
                                            #          operations wait for it (see Automatic Reconnect)
          max_reconnect_attempts: null      # Attempts per recovery before the client gives up
                                            # (null = the client's own default of 10). Positive integer.
          resend_on_reconnect: false        # With reconnect: true, a send with a message id (deduplicate or
                                            # a DeduplicationIdStamp) whose server went away before it
                                            # answered goes out again on the recovered connection
                                            # (default: false; see Automatic Reconnect)
          jetstream_domain: null            # The hub's JetStream domain, for a transport on a leaf node
                                            # without JetStream of its own (null = this account's JetStream)
          jetstream_api_prefix: null        # The prefix of another account's imported JetStream API, such as
                                            # 'JS.from-a.API'; not with jetstream_domain (see "JetStream
                                            # Domains and Leaf Nodes")
          inbox_prefix: null                # The prefix of the client's inboxes, for a user who may subscribe
                                            # only under its own, such as 'worker-a' (null = _INBOX; see
                                            # "Permissions a Worker Needs")

          # Consumer Flow Control & Lifecycle
          max_ack_pending: 1000             # Max delivered-but-unacked messages outstanding
                                            # (null = server default). Primary flow-control lever.
          inactive_threshold: 300           # Seconds of no pull activity before NATS removes the
                                            # durable consumer (null = server default).
          replay_policy: 'instant'          # instant|original (default: null = server default 'instant')
                                            # ⚠️ Immutable once the durable consumer exists: NATS rejects
                                            # the change, so the transport skips it and the option only
                                            # takes effect on a freshly created consumer.

          # Stream Retention Policies
          stream_max_age: 86400             # Max message age in seconds (0 = unlimited, default: 0)
                                            # With scheduled_messages, a delay must stay at least a second below it.
          stream_max_bytes: 1073741824      # Max storage size in bytes (null = unlimited)
          stream_max_messages: 1000000      # Max number of messages in the stream (null = unlimited)
          stream_max_messages_per_subject: 1000 # Max number of messages retained per subject (null = unlimited)
          stream_max_message_size: 1048576  # Max size of a single message in bytes.
                                            # Must be a positive integer, at most 2147483647.
                                            # Unset means "leave it to the server": a new stream gets
                                            # JetStream's unlimited default, and an existing stream
                                            # keeps whatever limit it already has. To lift a limit on
                                            # an existing stream, change it in NATS directly.
          stream_max_consumers: 10          # Max consumers allowed on the stream (null = unlimited)
                                            # ⚠️ NATS up to 2.11 refuses to change this on an existing
                                            # stream. When left unset the transport keeps whatever the
                                            # stream already has, so it never breaks an existing setup.

          # Stream Retention & De-duplication Behavior
          stream_retention: 'limits'        # limits|interest|workqueue (default: null = server default 'limits').
                                            # ⚠️ Immutable once the stream exists: NATS rejects changing it,
                                            # so a changed value is ignored on an existing stream - recreate
                                            # the stream to change retention (see note below).
          stream_discard: 'old'             # old|new - what to drop when a limit is hit (default: null = 'old')
          stream_duplicate_window: 120      # De-duplication window in seconds (null = server default).
                                            # Must be a positive integer; 0 is rejected because NATS
                                            # would substitute its own 2-minute default.
                                            # ⚠️ NATS forbids a window larger than a finite max age, so
                                            # lowering stream_max_age below the stream's current window
                                            # rewrites the window down to match (the server does the
                                            # same at creation time). Raising stream_max_age again does
                                            # not restore it - set this option explicitly to do that.
                                            # Must not exceed stream_max_age when that is set.

          # Storage Backend
          stream_storage: 'file'            # Storage type: 'file' or 'memory' (default: 'file')
                                            # ⚠️ Immutable once the stream exists (like stream_retention).
          stream_compression: 'none'        # none|s2 (default: null = server default 'none')
          stream_description: 'my stream'   # Human-readable stream description (null = unset).
                                            # At most 4096 characters.

          # Stream Access Policy (null = leave the server default untouched)
          stream_deny_delete: false         # Deny message deletion from the stream.
                                            # ⚠️ One-way: NATS can turn this on but never off, so once
                                            # a stream denies deletes, setting false here is ignored.
          stream_deny_purge: false          # Deny stream purge (one-way, exactly like deny_delete)
          stream_allow_direct: false        # Allow direct get access
          stream_allow_rollup_headers: false # Allow Nats-Rollup headers

          # High Availability
          stream_replicas: 1                # Number of replicas of a new stream (default: 1). Unset,
                                            # an existing stream keeps its count. More than 1 needs a
                                            # JetStream cluster (see "Using a NATS Cluster").
          stream_placement_cluster: null    # Pin the stream to a named JetStream cluster
                                            # (null = leave the stream's placement untouched)
          stream_placement_tags: null       # Only place the stream on servers carrying ALL of these
                                            # tags, e.g. ['ssd', 'eu-west'] (or 'ssd,eu-west' in a DSN)
                                            # (null = leave the stream's placement untouched)
          stream_metadata: null             # Entries to set in the stream's metadata, e.g.
                                            # { group: 'odds', team: 'core' } (or
                                            # stream_metadata[group]=odds in a DSN). An entry given
                                            # null (~) is removed; entries it does not name stay.
                                            # Needs NATS 2.10.
                                            # (null = leave the stream's metadata untouched)

          # Failure Handling Strategy
          retry_handler: 'symfony'          # symfony|nats (default: symfony)
                                            # symfony => TERM on failed/rejected message
                                            # nats    => NAK on failed/rejected message
          retry_via: null                   # copy|nak, only with retry_handler: symfony (default: null = copy)
                                            # copy => publish Symfony's retry copy as a new message
                                            # nak  => NAK the failed delivery with Symfony's delay; NATS
                                            #         redelivers it (see "Retrying through a NAK")

          # NATS-native Redelivery Tuning (mainly relevant with retry_handler: nats)
          nak_delay: 0                      # Seconds to wait before NATS redelivers a NAK'd
                                            # message (default: 0 = immediate). Use to back off
                                            # instead of hot-looping a failing message. Only with
                                            # retry_handler: nats; with retry_handler: symfony it
                                            # has no effect, and a positive value logs a warning.
          ack_wait: null                    # Seconds JetStream waits for an ACK before redelivering
                                            # (default: null = server default, ~30s). Raise it for
                                            # slow handlers to avoid premature redelivery.
          max_deliver: null                 # Max redelivery attempts before NATS gives up
                                            # (default: null = unlimited). Set it to stop a poison
                                            # message redelivering forever under retry_handler: nats.
          backoff: null                     # Redelivery schedule, in seconds, for a delivery nobody
                                            # settled, e.g. [1, 5, 30]. A plain NAK ignores it. Pairs
                                            # with max_deliver. (default: null)

          # Duplicate Protection
          deduplicate: false                # Give every message an id JetStream deduplicates it by
                                            # within stream_duplicate_window (default: false)

          # Acknowledgement Mode
          ack_sync: false                   # Wait for server confirmation of each ACK (default: false)
                                            # false => fire-and-forget ACK (lower latency)
                                            # true  => JetStream double-ack; a dropped ACK cannot
                                            #          silently cause redelivery, at a latency cost

          # Scheduled / Delayed Messages (requires NATS >= 2.12)
          scheduled_messages: false         # Enable scheduled message support (default: false)
                                            # When enabled, Symfony DelayStamp triggers NATS
                                            # scheduled message delivery via Nats-Schedule headers

          # Provisioning
          auto_setup: false                 # Provision the stream/consumer on first send/get (default: false).
                                            # When false (the default), run `messenger:setup-transports`
                                            # explicitly. When true, setup() runs once, lazily, on first use.

          # TLS Configuration
          tls_required: false               # Force TLS for NATS connection (default: false)
          tls_handshake_first: false        # Use TLS-first handshake mode (default: false)
          tls_ca_file: null                 # Path to CA certificate file
          tls_cert_file: null               # Path to client certificate file
          tls_key_file: null                # Path to client private key
          tls_key_passphrase: null          # Passphrase for encrypted private key
          tls_peer_name: null               # Override TLS peer name for certificate validation
          tls_verify_peer: true             # Verify TLS peer certificate (default: true). Only
                                            # false, 0, no or off turns it off; any other value,
                                            # an empty one included, keeps it on

          # Additional Authentication
          token: null                       # NATS token authentication
          username: null                    # Overrides DSN username if provided
          password: null                    # Overrides DSN password if provided
          jwt: null                         # User JWT; needs a signer: nkey_seed or nonce_signer
          nkey: null                        # Leave unset next to nkey_seed: the public key is derived from it.
                                            # Next to nonce_signer, the user's public key (U...)
          nkey_seed: null                   # NKey seed (SU...) that signs the server's nonce; see NKey Authentication
          creds_file: null                  # Path of a user's .creds file, read on every connect; see JWT Users
          nonce_signer: null                # Id of a service that signs the nonce, the seed kept elsewhere;
                                            # see External Signer
```

**An option the transport does not know is refused** (5.10.0), in the `options` and in the DSN query, with the
closest option when one is near. Up to 5.9.x it was ignored without a word, so a mistyped name left the default in
place:

```text
Unknown option 'max_delivers' in the DSN query of the NATS transport. Did you mean 'max_deliver'?
```

Option names are lowercase. `transport_name`, which FrameworkBundle adds to every transport's options, is accepted.
The name is not repeated when it is not plain, and never when it follows a credential in the DSN query: an `&` in a
credential that was not encoded as `%26` makes the rest of it such a name, and the error says so instead.

> **Tested by:** `testBuildRefusesAnUnknownOption`, `testBuildAcceptsWhatNamesNoUnknownOption`, `testTheRestOfACredentialCutByAnAmpersandIsRefusedWithoutRepeatingIt`, `testAnUnknownNameThatIsNotPlainIsNotRepeated`, `testReadmeConfigurationOptionsAreAccepted` (everything above but the redelivery tuning, TLS and authentication options, which the tests after it and the sections below cover), `testReadmeBatchingExamplesAreAccepted`, `testReadmeTimeoutExamplesAreAccepted`, `testReadmeStreamRetentionExamplesAreAccepted`, `testBuildAcceptsAndNormalizesNewStreamAndConsumerOptions`, `testSetupPassesNewStreamPolicyOptions`, `testSetupPassesNewConsumerOptions`, `testBuildWithTlsAndAuthOptionsPropagatesToNatsOptions`, `testTlsVerifyPeerStaysOnUnlessExplicitlyDisabled`, `testTlsVerifyPeerInTheDsnStaysOnUnlessExplicitlyDisabled`, `testBuildAcceptsStreamPlacementOptions`, `testBuildWithReconnectOptionsPropagatesToNatsOptions`

### NKey Authentication

A NATS user can authenticate with an NKey instead of a password. The server keeps only the user's public key
(`U...`), and the client proves it holds the matching seed (`SU...`) by signing a nonce the server sends in its
`INFO`.

Give the transport the seed in `nkey_seed`, with no user, password or token in the DSN or the options:

```yaml
framework:
    messenger:
        transports:
            orders:
                dsn: 'nats-jetstream://nats.example.com:4222/orders/orders.created'
                options:
                    nkey_seed: '%env(NATS_NKEY_SEED)%'
                    # a seed kept in a file (e.g. a mounted secret), its path in NATS_NKEY_SEED_FILE:
                    # nkey_seed: '%env(trim:file:NATS_NKEY_SEED_FILE)%'
                    # a seed that is optional, none for an unset or empty variable:
                    # nkey_seed: '%env(default::NATS_NKEY_SEED)%'
```

On the server, the user is the public key of a pair you generate yourself. `nsc generate nkey --user` prints one, as does
`nk -gen user -pubout` from [nkeys](https://github.com/nats-io/nkeys): the first line is the seed, the second the public key.

```
jetstream {}

authorization {
    users = [ { nkey: U...your public key... } ]
}
```

- Only null, or leaving the option out, means no seed. Any other value that is not a user seed is refused when the
  transport is built, without repeating it: an empty string, a list, a boolean, a mistyped seed, or the seed of an account,
  operator, server, cluster or curve key. Read as no seed, an empty variable would connect with the other credentials
  there are, as the server's `no_auth_user`, or anonymously.
- A username, password or token next to the seed, from the DSN or the options, is refused when the transport is built. A
  server with both kinds of users would log the connection in with the NKey and ignore them, even a wrong password,
  so the DSN could name one user while the connection is another. On a server that sends no nonce the client would refuse
  the login, as there is nothing to sign, though the password alone would have worked.
- For a user the server knows by its NKey, the seed is all the transport needs: the public key it sends is derived from
  it, so leave the `nkey` option unset. It may repeat the derived key, but a different one is refused when the transport
  is built, not on its first connect. So is `nkey` without a signer, which could never log in: the client needs one
  for the nonce, and the transport gets it from the seed or from `nonce_signer` (see
  [External Signer](#external-signer-nonce_signer)).
- A seed needs a server that has NKey users or runs in operator mode, and in a cluster every server must list the user,
  as the client can fail over to any of them. A server with NKey users refuses a seed it does not list with a bare
  `Authorization Violation`. Any other server, a password, token or open one, sends no nonce, so the client refuses the
  login with `NKey authentication requires server nonce from INFO`, or the same words starting with `JWT` next to a `jwt`.
  The reference CLI refuses it too.
  So set up the user on the server before you deploy the seed. With `reconnect: true` the client retries that failure,
  and the call takes about 43 seconds at the default attempts to report `Reconnect attempts exhausted`.
- Signing needs the `sodium` extension, bundled with PHP since 7.2 and included in most builds. Without it the
  transport fails when it is built. The polyfill `paragonie/sodium_compat` does not replace it: the build then fails with
  `Failed to derive Ed25519 key pair from NKey seed`.
- The transport's own parameters that can hold the seed are marked `#[\SensitiveParameter]`, so a failed build leaves it
  out of their stack frames. Symfony Messenger's factory marks its options only from 7.4.23 and 8.1.11, and the client
  marks nothing yet, so with `zend.exception_ignore_args=0`, PHP's default without a php.ini, frames of those two can
  still hold it. Keep that setting at 1 where stack traces are collected, as `php.ini-production` does.
- The seed works in the DSN query too (`?nkey_seed=SU...`), but prefer the option with an environment variable, as the
  [recommendations](#general-recommendations) say for every credential. A literal seed, in a DSN or in an option, ends
  up in `debug:config` and in a file of the compiled container, where a DSN or option that reads a variable does not.
  Keep the variable out of a committed `.env`, and do not log the full DSN. As `token: null` hides `?token=`, an explicit
  `nkey_seed: null` in the options hides a seed in the DSN query, so leave it out rather than copy it from the block above.
  A credential typed after a second `?` or a `;` in the query is refused when the transport is built, without repeating
  it, as it would be read as a part of the option before it: separate the options with `&`.

> **Tested by:** `testBuildWithNkeySeedPassesASignerAndTheSeedsPublicKey`, `testBuildReadsTheNkeySeedFromTheDsnQuery`, `testWithoutTheSodiumExtensionASeedIsRefusedWhenTheTransportIsBuilt`, `testADisabledSodiumFunctionIsRefusedWhenTheTransportIsBuiltWithoutChainingTheError`, `testAFailureInsideSodiumIsRefusedWithoutSayingWhatASeedLooksLike`, `testBuildAcceptsAnNkeyThatIsTheSeedsPublicKey`, `testBuildRejectsAnNkeyThatIsNotTheSeedsPublicKey`, `testBuildRejectsAnNkeyWithoutASigner`, `testBuildRejectsASeedNextToAUsernamePasswordOrToken`, `testTheNkeyOptionIsNotDeprecated`, `testBuildRejectsAnInvalidNkeySeedWithoutRepeatingIt`, `testBuildSaysWhatASeedLooksLikeForAValueThatIsNotOne`, `testAMistypedSeedStaysOutOfTheFailure`, `testAContradictingNkeyLeavesTheSeedAndTheSignerOutOfTheFailure`, `testNoFrameOfAFailedBuildHoldsASecret`, `testNoFrameOfAFailedTransportCreationHoldsASecret`, `testEveryParameterThatCanHoldASecretIsMarkedSensitive`, `testASeedTypedIntoTheDsnPathStaysOutOfTheError`, `testTheConfigurationDoesNotKeepTheTextOfTheSeed`, `testBuildRejectsASeedThatIsNotAUserSeed`, `testBuildRejectsAnNkeySeedThatIsNotANonEmptyString`, `testBuildRejectsANkeySeedInTheDsnQueryThatIsNotANonEmptyString`, `testBuildWithANullNkeySeedHasNoSigner`, `testAnExplicitNullNkeySeedOptionHidesASeedInTheDsnQuery`, `theReadmesOptionalSeedFormMeansNoSeedForAnUnsetOrEmptyVariable`, `theReadmesOptionalSeedFormGivesASignerWhenTheVariableHasASeed`, `theReadmesRequiredSeedFormGivesASignerWhenTheVariableHasASeed`, `theReadmesSeedFileFormGivesASignerWhenTheFileHasASeed`, `theReadmesRequiredSeedFormIsRefusedForAnEmptyVariable`, `theReadmesSeedFileFormIsRefusedForAnEmptyFile`, `testASeedTypedIntoAnOptionsValueStaysOutOfTheError`, `testACredentialTypedAfterASecondQuestionMarkOrASemicolonIsRefusedWithoutRepeatingIt`, `testAValueThatOnlyLooksLikeACredentialInAQueryIsAccepted`, `testTheReadmeNamesNoUsableNkey`, `testCredentialsAreRefusedWhenBuiltOrReachTheServerInTheConnect`, `testASeedOnAServerThatSendsNoNonceCannotLogIn`, the Behat scenarios of `nats_nkey.feature` (real logins, in each form of the configuration above, also over TLS and mTLS and across a server restart, and the refusals through the console), the example `nkey-login.php`. Not in the suite: a cluster failover with a seed, and the 43 seconds on a server that sends no nonce, which were measured by hand.

#### JWT Users (Operator Mode)

On a server in operator mode a user has a JWT as well as an NKey, and `nsc generate creds` writes both into the user's
`.creds` file. Give the transport the path of that file in `creds_file`, with no other credential:

```yaml
framework:
    messenger:
        transports:
            orders:
                dsn: 'nats-jetstream://nats.example.com:4222/orders/orders.created'
                options:
                    creds_file: '%env(NATS_CREDS_FILE)%'
                    reconnect: true             # for a worker that keeps running through a rotation, see below
                    # Optional: %env(default::NATS_CREDS_FILE)% is null, so no file, when the variable is unset
                    # creds_file: '%env(default::NATS_CREDS_FILE)%'
```

- The transport reads the file on every connect, the first one and every one after a lost connection, with or without
  `reconnect`, not when it is built. To rotate a short-lived JWT, write the new file next to the old one and rename it
  over the old one (`mv user.creds.new user.creds`), so that a connect never reads half a file: the next connection
  logs in with the new JWT, without a restart or a redeploy.
- Each connect takes the JWT and the seed that signs the server's nonce from one read of the file, so a file replaced in
  between cannot pair one user's JWT with another user's seed. The transport holds on to that seed only until that
  signature, or, when the connect fails before it signs (a server that sends no nonce), until a later connect reads the
  file. It does not fall back on an earlier read: a file that is missing or cannot be used at a connect fails that
  connection, with an error that names `creds_file` and the path, never the file's text. This says what the transport
  keeps, not what PHP's memory holds: the process can read the file, so treat it as holding the seed.
- At the JWT's expiry the server sends `User Authentication Expired` and closes the connection. A running worker then
  goes on while the file holds a JWT that has not expired (no `exp` claim, or one later than now): the pull the expiry
  ended reads as an empty batch, the next operation checks the connection first, and the next connection logs in with
  the JWT in the file. While the file still holds the expired JWT, the worker stops with the server's
  `User Authentication Expired`, which names the cause, rather than one pull later with a bare `Authorization Violation`.
  Use `reconnect: true` for a worker that keeps running through a rotation: with reconnect off the expiry can also reach
  the worker as a lost connection with no mention of it (the next write failed before the server's error was read),
  and a lost connection ends a worker in that mode, as it always has. From `get()`, neither failure ends a worker
  whose transport has a [`cooldown_strategy`](#keeping-a-workers-other-transports-running-cooldown_strategy):
  the worker logs a warning and tries again. `Account Authentication Expired` is not read this way, as a new user
  JWT cannot cure it.
- The file is checked when the transport is built: a path that is not a readable file, a file without both blocks,
  a JWT block without a JWT and a seed that is not a user's are refused then, and nothing of the file is kept. Only
  `null` means no file: an empty or blank value is refused, as for `nkey_seed`. A path is no secret, so it also works in
  the DSN query (`?creds_file=/run/secrets/orders.creds`).
- `creds_file` is refused next to `jwt`, `nkey`, `nkey_seed`, `nonce_signer`, a username, a password or a token, from
  the DSN or the options: the file holds the whole login.
- It needs the `sodium` extension, as for `nkey_seed`: the signature is made in the process.

The transport also takes the two values themselves: `jwt` is the user's JWT, and `nkey_seed` is that user's seed, from
the file's `BEGIN NATS USER JWT` and `BEGIN USER NKEY SEED` lines:

```bash
export NATS_USER_JWT=$(awk '/BEGIN NATS USER JWT/ { getline; print }' user.creds)
export NATS_NKEY_SEED=$(awk '/BEGIN USER NKEY SEED/ { getline; print }' user.creds)
```

```yaml
framework:
    messenger:
        transports:
            orders:
                dsn: 'nats-jetstream://nats.example.com:4222/orders/orders.created'
                options:
                    jwt: '%env(NATS_USER_JWT)%'
                    nkey_seed: '%env(NATS_NKEY_SEED)%'
```

- `jwt` without a signer is refused when the transport is built: the client needs one for the server's nonce and
  cannot connect without it, and the transport gets it from the seed or from `nonce_signer`. For a bearer JWT (`nsc add user --bearer`) the server does not check that
  signature, so there the seed is only what the client asks for, but it is required all the same.
- `jwt` must be the JWT alone, which has three parts separated by dots. A seed or the whole text of a `.creds` file there
  is refused when the transport is built, without repeating it, as the CONNECT would carry it to the server, in clear
  on a connection without TLS, and a server that traces logs it.
- The seed must be the one of the JWT's user, unless the JWT is a bearer token. The server checks that when the transport
  connects: a seed without its JWT, or another user's seed, gets a bare `Authorization Violation`.
- In operator mode JetStream is enabled per account, for example with
  `nsc edit account --name ACCOUNT --js-mem-storage 256M --js-disk-storage 1G`, and the server needs the account's new JWT
  afterwards, for example from a new `nsc generate config --mem-resolver`. Without it `messenger:setup-transports` fails with
  `JetStream not enabled for account`, and `messenger:stats` shows 0. That file has no `jetstream` block, and a server
  needs one as well, so add `jetstream {}` next to it, as `tests/nats/nats-jwt.conf` does: without it setup fails with
  `No responders for subject $JS.API.STREAM.CREATE.orders`. `tests/nats/auth/generate.sh` has the `nsc` commands for a whole
  test setup.
- With `jwt` the transport keeps the JWT it was built with and never fetches a new one. At the JWT's expiry the server
  sends `User Authentication Expired` and closes the connection, which ends a running worker with that message. After that
  each new connection with the same JWT is refused with `Authorization Violation`, which does not mention the expiry.
  A new JWT needs a new transport, so restart the workers with the new value, or use `creds_file`, above, which reads
  the new JWT at the next connection.

> **Tested by:** `testBuildPassesAJwtWithItsSeedToTheClient`, `theReadmesJwtFormGivesTheClientTheJwtAndASigner`, `testBuildRejectsAJwtWithoutASigner`, `testBuildRejectsAJwtOptionThatIsNotAJwtWithoutRepeatingIt`, `testBuildAcceptsAJwtWithSpaceAroundItAndBase64UrlCharacters`, `testCredentialsAreRefusedWhenBuiltOrReachTheServerInTheConnect`, the Behat scenarios of `nats_jwt.feature` (real logins on a server in operator mode, with a user's JWT and seed as in the configuration above and with a bearer JWT, across a server restart, and what is refused: a value that is not a JWT when the transport is built, and by the server another user's seed, a seed with no JWT, an expired JWT, an account without JetStream), the example `jwt-login.php`. For `creds_file`: `theReadmesCredsFileFormGivesTheClientAProviderAndASignerAndNoStaticJwt`, `testTheClientGetsAProviderAndASignerFromTheFileAndNoStaticJwt`, `testTheDsnQueryTakesThePath`, `testNullMeansNoFile`, `testTheConfigurationKeepsNoSeed`, `testAValueThatIsNoPathIsRefused`, `testAnotherCredentialNextToTheFileIsRefused`, `testAnUnusableFileIsRefusedWhenBuiltWithoutItsSeed`, `testADisabledSodiumFunctionIsRefusedWhenBuiltWithoutChainingTheError`, `testTheSignatureIsMadeWithTheSeedOfTheReadThatGaveTheJwt`, `testTheNextConnectReadsTheReplacedFile`, `testNoSeedIsKeptAfterTheSignatureOrTheCheck`, `testAFileDeletedAfterTheBuildFailsTheConnectNamingTheOptionAndThePath`, `testAFileThatIsNoLongerACredsFileFailsTheConnectWithoutItsText`, `testAMistypedSeedFailsTheSignatureWithoutTheSeed`, the expiry tests of `CredentialsFileTest`, `testTheConnectionAfterALostOneLogsInWithTheReplacedFile`, `testAWorkerKeepsPullingThroughTheExpiryOfItsJwtWhenTheFileWasRenewed`, `testAWorkerStopsWithTheServersReasonWhenTheFileStillHoldsTheExpiredJwt`, `testAnExpiryIsAnEmptyBatchWhileTheFileHoldsAJwtThatHasNotExpired`, `testOtherConnectionFailuresAndAnExpiryNoFileCuresStillEndTheWorker`, the `creds_file` cases of `testCredentialsAreRefusedWhenBuiltOrReachTheServerInTheConnect`, the `@creds` scenarios of `nats_jwt.feature` (a login from nsc's own file, a worker across a server restart that logs in again with another user's file and stops with an expired user's, and the refusals through the console), the example `creds-login.php`. The expiry under a running worker is held by the unit tests over a scripted server, with the server's `-ERR 'User Authentication Expired'`; a live run through an expiry needs a key that can sign users, which `generate.sh` keeps out of the repository (#9), so it is not in the suite: it was measured by hand on NATS 2.10.29 to 2.15.3.

#### External Signer (`nonce_signer`)

An NKey or JWT login needs a signature of the server's nonce. With `nkey_seed` the transport makes it itself, so the
seed sits in the PHP process, in its environment and usually in a file. To keep the seed in a KMS, an HSM, Vault or a
sidecar, give the transport a signer instead: a service of your application that implements the client's
`IDCT\NATS\Auth\NonceSignerInterface`, named by its service id in `nonce_signer`, next to `nkey`, the user's public key,
or `jwt`, the user's JWT:

```yaml
framework:
    messenger:
        transports:
            orders:
                dsn: 'nats-jetstream://nats.example.com:4222/orders/orders.created'
                options:
                    nonce_signer: App\Nats\KeyServiceNonceSigner
                    nkey: '%env(NATS_NKEY)%'   # the user's public key, U...
                    # on a server in operator mode, the user's JWT, with or without nkey:
                    # jwt: '%env(NATS_USER_JWT)%'
```

```php
namespace App\Nats;

use IDCT\NATS\Auth\NonceSignerInterface;

final class KeyServiceNonceSigner implements NonceSignerInterface
{
    public function __construct(private readonly KeyService $keys)
    {
    }

    public function sign(string $nonce): string
    {
        // The Ed25519 signature of the nonce, made where the user's key is kept, as base64url text.
        return rtrim(strtr(base64_encode($this->keys->sign('nats-orders-user', $nonce)), '+/', '-_'), '=');
    }
}
```

- With the bundle, a service that implements the interface gets the tag `idct_nats_messenger.nonce_signer` when it is
  autoconfigured, as the services of `config/services.yaml` are by default, and the transport finds it by its id: for a
  service registered from `src/`, its class name. Give a service that is not autoconfigured the tag yourself. An
  application that autoconfigures the interface itself, with a tag of its own, keeps it, and the service gets both. The name
  can come from the DSN query (`?nonce_signer=...`) or from `%env()%` too, so each transport can name a signer of its
  own and log in as a user of its own. One signer for a whole factory could not: the second user's key would get
  `Authorization Violation`.
- The name is looked up when the transport is built, and the client gets the service itself. A name no tagged service
  has, a service that does not implement the interface, and a transport built without the services (an entry of your
  own for the factory without its second argument, below) are refused then, with the id and the tag or the interface
  in the message. A value that may be more than an id, such as a seed put there by mistake, is not repeated.
- `nkey` is the public key of the user whose key signs (`U...`). The signer cannot tell the transport which key it
  holds, so the CONNECT carries `nkey` as it is: any other value, a seed or the key of an account included, is refused
  when the transport is built, without repeating it. On a server in operator mode the `jwt` is what counts, and `nkey`
  may be left out.
- A signer with neither `nkey` nor `jwt` is refused when the transport is built: the client signs only for one of those
  two logins, so it would send no credentials, and the connection would log in as the server's `no_auth_user` or
  anonymously.
- A signer next to `nkey_seed`, `creds_file`, a username, a password or a token, from the DSN or the options, is refused
  when the transport is built, as a seed next to them is; next to `creds_file` with `creds_file`'s own message, as the file
  holds the whole login. Only null, or leaving the option out, means no signer: an empty value is refused, so for an
  optional one use `%env(default::NATS_NONCE_SIGNER)%`.
- An entry of your own for the factory replaces the bundle's, next to the bundle as without it, so give it the signers
  too. Without the bundle nothing gives a signer the tag, so tag it by hand:

```yaml
# config/services.yaml (your own factory entry, with nonce signers)
services:
    IDCT\NatsMessenger\NatsTransportFactory:
        arguments:
            $logger: '@?logger'
            $nonceSigners: !tagged_locator idct_nats_messenger.nonce_signer
        tags: [messenger.transport_factory]
```

Outside the framework a transport takes the signers as its fifth argument, a PSR-11 container keyed by the name
`nonce_signer` holds, such as `new ServiceLocator(['app.signer' => fn () => $signer])`: `examples/external-signer.php`
does that, with the seed in a second process.

What a signer has to live with (measured with client 2.35.0 on NATS 2.10 and 2.15, the TLS figures and the reconnect with
client 2.28.0):

- It must answer within the server's authorization timeout, 2 seconds by default (`authorization { timeout }` in the
  server's configuration), and a TLS connection leaves it a little more. A signer that took 1.5 seconds passed and one that
  took 2.5 seconds failed the login, with an error from the client that does not mention the timeout.
- `connection_timeout` does not limit `sign()`, and a `sign()` that blocks holds up the whole process while it waits,
  other connections included.
- It is called once for each connection, when the server's `INFO` arrives, and again on every reconnect: a setup, a
  send, a get and an ack on one connection made one call.
- What it throws ends the login with its own message, as in `Failed to setup NATS stream '...': the signing service is
  down`, and with `reconnect: true` the client tries again until `Reconnect attempts exhausted`.
- It returns the signature as base64url text, as the client's own seed signer does. Raw bytes fail with an unrelated
  JSON error, `Malformed UTF-8 characters, possibly incorrectly encoded`; the transport does not check what it returns.

> **Tested by:** `testBuildPassesTheNonceSignerServiceAndTheConfiguredNkeyToTheClient`, `testBuildReadsTheNonceSignerFromTheDsnQuery`, `testBuildPassesAJwtWithTheNonceSignerAndNoNkeyToTheClient`, `testBuildPassesAJwtAndAnNkeyWithTheNonceSignerToTheClient`, `testBuildRejectsANonceSignerWithNeitherNkeyNorJwt`, `testBuildRejectsANonceSignerNextToASeedUsernamePasswordOrToken`, `testAnotherCredentialNextToTheFileIsRefused` (next to `creds_file`), `testBuildRejectsAnNkeyNextToANonceSignerThatIsNotAUsersPublicKey`, `testBuildRejectsANonceSignerTheLocatorDoesNotHave`, `testBuildRejectsANonceSignerWithoutNonceSigners`, `testBuildRejectsANonceSignerServiceThatIsNotASigner`, `testTheErrorNamesTheServiceIdOfTheNonceSigner`, `testANonceSignerValueThatIsNotAServiceIdIsNotRepeated`, `testBuildRejectsANonceSignerThatIsNotANonEmptyString`, `testBuildRejectsANonceSignerInTheDsnQueryThatIsNotANonEmptyString`, `testASeedIsTheSignerWhenNoNonceSignerIsNamed`, `testBuildRejectsAnNkeyWithoutASigner`, `testBuildRejectsAJwtWithoutASigner`, `testCredentialsAreRefusedWhenBuiltOrReachTheServerInTheConnect` (the 128 combinations of a user, token, `jwt`, `nkey`, seed, signer and `creds_file`), `testANonceSignerOnAServerThatSendsNoNonceCannotLogIn`, `anAutoconfiguredNonceSignerServiceReachesTheClient`, `aNonceSignerServiceTaggedByHandReachesTheClient`, `aNonceSignerServiceWithoutTheTagIsRefused`, `anApplicationThatAutoconfiguresTheNonceSignerInterfaceItselfKeepsItsTagAndGetsTheBundles`, `anotherBundlesExtensionThatAutoconfiguresTheNonceSignerInterfaceIsRefusedWhenTheContainerIsBuilt`, `theNonceSignerNamedByAnEnvironmentVariableReachesTheClient`, `theNonceSignerNamedInTheDsnQueryReachesTheClient`, `twoTransportsWithTwoNonceSignerServicesGetEachTheirOwn`, `anApplicationsOwnFactoryEntryWithoutTheNonceSignersRefusesATransportThatNamesOne`, `theReadmesFactoryEntryWithNonceSignersGivesTheClientTheService`, the Behat scenarios of `nats_nkey.feature` and `nats_jwt.feature` with a signing process that holds the seed (real logins on the NKey server and on the server in operator mode, a signing process with another user's seed refused by the server, and the refusals through the console), the example `external-signer.php`. Not in the suite: the timings above, a reconnect and a signer that throws, which were measured by hand.

### Retry Handler Behavior

The transport has two modes, set by `retry_handler`:

- **`symfony` (the default): Symfony decides.** Symfony's retry strategy (`max_retries`, `delay`, `multiplier`)
  decides whether and when a failed message runs again, and Symfony's failure transport keeps a message it gives
  up on (see [Keeping a message Symfony gives up on](#keeping-a-message-symfony-gives-up-on)). `retry_via` chooses
  how a retry reaches NATS: as a copy (the default) or as a NAK with Symfony's delay.
- **`nats`: NATS decides.** The transport NAKs a failed delivery, and NATS redelivers it after `nak_delay`, up to
  `max_deliver`. Symfony's retry strategy has no effect, and a failure transport is not for this mode (see
  below). What can never succeed is TERMed instead: a failure Symfony marks as unrecoverable, and a message that
  cannot be decoded.

In detail:

- `retry_handler: symfony` (default) sends `TERM` when a message is rejected. Symfony's retry/failure transport then handles redelivery.

  Which failed messages the worker rejects depends on the Symfony Messenger release. Up to 7.4.21 and 8.1.9 it
  also rejects a message it sends for retry, so that message is TERMed next to its retry copy. From 7.4.22 and
  8.1.10 it acknowledges that message once the retry copy is sent, so it is ACKed
  ([symfony/symfony#67038](https://github.com/symfony/symfony/pull/67038)). A `TERM`, and the `MSG_TERMINATED`
  advisory JetStream publishes for it (`$JS.EVENT.ADVISORY.CONSUMER.MSG_TERMINATED.<stream>.<consumer>`), then
  marks only a failure Symfony treats as final (retries used up, an unrecoverable exception, no retries
  configured) or a message that could not be decoded. Counts or alerts built on those advisories therefore drop
  after such a Symfony upgrade, although the transport did not change. No message is lost: the retry copy is in
  the stream.
- `retry_handler: nats` sends `NAK` when a message is rejected, so NATS redelivers the message itself. A message that cannot be decoded is TERMed in this mode too (5.9.1): a redelivery cannot decode it either. Up to 5.9.0 nats mode NAKed it, and NATS brought it back at once: to every new worker, which stopped again, or on 8.1 to the same worker, about 600 times a second, for ever without `max_deliver`. A failure Symfony marks as unrecoverable (`UnrecoverableExceptionInterface`, such as `UnrecoverableMessageHandlingException`) is TERMed too (5.10.0): it runs once, where NATS ran it again on every delivery `max_deliver` allowed.

**With several handlers, nats mode goes by every handler's failure, in either order** (#125). Symfony wraps the
failures of the handlers of one message in one `HandlerFailedException`, and treats it as unrecoverable only when every
exception it wraps is. Nats mode follows that rule: when every handler that failed threw an unrecoverable exception the
delivery is TERMed, and a mix of an unrecoverable failure and an ordinary one is NAKed, whichever handler ran first, so
NATS redelivers the message and every handler runs again. Once the unrecoverable failure is the only one left, that
delivery is TERMed. In 5.10.0 and 5.10.1, when Symfony did not request a retry, the first wrapped exception decided
whether the transport sent TERM or NAK: the transport read it from Symfony's `ErrorDetailsStamp`, which names only
that one, so with the unrecoverable handler first the message was TERMed and the other handler's failure, which a
redelivery could cure, was never tried again; with it second the message was NAKed. Earlier releases NAKed ordinary
handler failures and unrecoverable ones alike. The bundle registers `AddUnrecoverableFailureStampListener`, which tells
the transport with an `UnrecoverableFailureStamp` (`true` or `false`, never sent with the message). It tells only a
delivery that a transport in nats mode received, which `get()` marks with a `ReceivedInNatsModeStamp` holding the
delivery's token (not sent either), and only while that token is the one in the envelope's last
`TransportMessageIdStamp`. Only nats mode reads the stamp, so the envelopes of other receivers stay as they are, and
so does a copy of a nats-mode delivery that another transport stores, when that transport gives the copy an id of its
own, as Symfony's in-memory transport does, or serializes it, which drops the marker.

A custom transport may do neither: Symfony leaves the `TransportMessageIdStamp` to the transport ("if applicable",
`ReceiverInterface::get()`). When such a transport's `send()` stores the envelope as it is and its `get()` returns it,
a copy of a nats-mode delivery keeps the marker and the NATS delivery's id, so when the copy fails again in a worker
that consumes that transport, the listener classifies it too: `UnrecoverableFailureStamp(true)` for a handler failing
for good. The NATS delivery was settled already, as for any other copy, and only nats mode reads the stamp; to keep
its envelopes as they were sent, such a transport drops the non-sendable stamps when it takes one, as Symfony's
serializers do (`$envelope->withoutStampsOfType(NonSendableStampInterface::class)`), or gives each one a
`TransportMessageIdStamp` of its own.

Without the listener, the first exception decides when Symfony leaves the delivery to `reject()` with no retry, as with
`max_retries: 0`, which this mode asks for. When Symfony requested a retry, the transport leaves its copy out and NAKs
the delivery whatever the first exception is, so a mix with the unrecoverable failure first is NAKed then as well, with
the listener or without it. An application without the bundle registers it with its tag:

```yaml
# config/services.yaml (only without the bundle)
services:
    IDCT\NatsMessenger\EventListener\AddUnrecoverableFailureStampListener:
        tags: [kernel.event_subscriber]
```

A worker built by hand, outside the framework, adds it to the event dispatcher it gives Symfony's `Worker`, next to
Symfony's `AddErrorDetailsStampListener` and retry listener:

```php
use IDCT\NatsMessenger\EventListener\AddUnrecoverableFailureStampListener;

$dispatcher->addSubscriber(new AddUnrecoverableFailureStampListener());
```

It runs at priority -101, after Symfony's retry listener (100) and failure-transport listener (-100) have taken their
copies, so no copy is stored with the stamp, also in a transport that stores envelopes without a serializer, such as
the in-memory one.

> **Tested by:** `testNatsModeSettlesAFailureOfTwoHandlersByEveryExceptionThroughTheWorker`, `testNatsModeTermsAnUnrecoverableFailureAndNaksTheRest`, `testTheCopiesSymfonyTakesOfAFailureDoNotCarryTheListenersStamp`, `testGetMarksADeliveryInNatsModeWithItsToken`, `testTheListenerLeavesAnInMemoryFailureCopyOfANatsModeDeliveryAloneWhereItFailsAgain`, `testACopyAnEnvelopePreservingTransportStoresIsClassifiedUnlessItDropsTheMarkerOrGetsAnIdOfItsOwn` (a custom failure transport that stores the envelope as it is, without its non-sendable stamps, or with an id of its own), `testStampsWhetherEveryHandlerFailedForGood`, `testAddsNothingToADeliveryNoTransportInNatsModeReceived`, `testLeavesTheFailureOfAnInMemoryReceiverAlone`, `testRunsAfterSymfonysListenersHaveTakenTheirCopies`, `theListenerOfHandlerFailuresIsRegisteredOnceAfterSymfonysCopies`, the Behat scenarios `With two handlers, a mix of an unrecoverable failure and an ordinary one is NAKed in either order, and TERMed once the unrecoverable one is left` (with the warning Symfony's retry makes the transport log: once with `max_retries: 3`, never with 0) and `With two handlers that both fail for good, the first delivery is TERMed` (`nats_nak.feature`), the example `nats-retry-several-handlers.php` (with what Symfony decided, `willRetry()`, for each delivery)

**A message that cannot be decoded is handled as Symfony's own transports handle it** (Doctrine, Redis, AMQP), in
either mode. A message that cannot be decoded is one whose serializer throws a `MessageDecodingFailedException`, which
this transport's serializers throw for every way their decoder fails, warnings included. A warning or notice of the
application's own code that runs while a message is unserialized, such as the message's `__wakeup()`, goes to the
application's error handler instead, and the message decodes (see
[Creating Custom Serializers](#creating-custom-serializers)).

- **On Symfony Messenger 8.1 and later** the worker gets it as the decoding failure, a
  `MessageDecodingFailedException` message (5.10.0), and FrameworkBundle's `DecodeFailedMessageMiddleware` decodes it
  once more and fails it. Symfony's retry strategy and failure transport then deal with it like any failure in
  symfony mode, and nats mode TERMs it. When the serializer throws, as this transport's igbinary serializer does,
  Messenger 8.1.11 and later fail it once, as unrecoverable, and 8.1.0 to 8.1.10 retry it up to `max_retries`.
  FrameworkBundle puts that middleware in every bus. A bus built without it has no handler for the decoding failure,
  as with Symfony's own transports: with `allow_no_handlers` the worker acknowledges it and it is gone, and without,
  it fails as a missing handler and goes through the retry strategy.
- **Before 8.1** the transport TERMs it, since a redelivery cannot decode it either, and throws the decode error,
  which stops the worker that pulled it, as Symfony's own transports do. The next worker does not get it.
- **Any other exception of the serializer** propagates, and the message is left for redelivery after `ack_wait` (5.10.0),
  before Symfony Messenger 8.1 and for a transport built without FrameworkBundle: a serializer whose store or
  service failed for a moment may decode it then. Up to 5.9.x the transport took any exception for a decode
  failure and TERMed the message. From Symfony Messenger 8.1.12 on, with `batching` above 1, the messages of the
  same pull decoded before the failing one are not handled either, and are left for redelivery the same way (see
  [Batching Explained](#batching-explained)). What to throw a custom serializer's own exception as, and what it
  costs until `max_deliver` stops it, is "What `decode()` must throw" under
  [Creating Custom Serializers](#creating-custom-serializers) above.

In symfony mode, `retry_via` chooses how a retry Symfony decides on reaches NATS: as a copy (the default) or as a
NAK with Symfony's delay (see [Retrying through a NAK](#retrying-through-a-nak-retry_via-nak)).

**With the defaults, Symfony's retry delays are dropped.** Symfony's retry strategy waits between attempts
(1, 2 and 4 seconds with the framework's default strategy) by re-sending the failed message with a
`DelayStamp`. The transport applies a `DelayStamp` only when `scheduled_messages` is enabled, which needs
NATS 2.12 or later, and otherwise publishes the message at once. So with the defaults, each retry runs right
after the failure, and all of them are used up within milliseconds. Up to 5.9.x nothing reported that the delays
were dropped; since 5.10.0 the transport says so once per worker, through its logger (see [Logging](#logging)), at
the first retry it publishes without its delay:

```text
retry_via=copy on stream "my-stream", subject "my-topic": Symfony's retry was published at once, without its delay of 1000 ms: a copy waits only with scheduled_messages. Set retry_via: nak to have NATS wait, or scheduled_messages: true (NATS 2.12+, not on an interest stream).
```

To keep the delays:

- on NATS 2.12 or later, enable `scheduled_messages` (see [Delayed / Scheduled Messages](#delayed--scheduled-messages));
- on any server, set `retry_via: nak`: the transport NAKs the failed delivery with Symfony's delay, to the
  millisecond (see [Retrying through a NAK](#retrying-through-a-nak-retry_via-nak));
- or let NATS space out the attempts: `retry_handler: nats` with `nak_delay`, bounded by `max_deliver`, and with
  `max_retries: 0` (see below).

NATS 2.9 to 2.11 have no message schedules, and the transport refuses `scheduled_messages` there (see
[Delayed / Scheduled Messages](#delayed--scheduled-messages)): use `retry_via: nak` on those servers.

> **Tested by:** `testSendWithDelayStampButScheduledMessagesDisabledPublishesNormally`, `testARetryPublishedWithoutItsDelayIsLoggedOnce`, `testASendThatKeepsItsDelayOrHasNoneIsNotLogged`, the scenario `Failed message routed to Symfony failure transport via TERM` (one warning), `testSendWithDelayStampPublishesToDelayedSubjectWithScheduleHeaders`, `testNakRetryNaksWithTheDelaySymfonyComputed`, `testSetupRefusesScheduledMessagesOnAServerWithoutSchedules`

When NATS manages redelivery (`retry_handler: nats`), tune it with `nak_delay`, `ack_wait`, `max_deliver`, and `backoff`:

- **`nak_delay`** delays each NAK so a failing message backs off instead of redelivering immediately (a hot loop).
- **`max_deliver`** caps redeliveries. ⚠️ Without it, `retry_handler: nats` redelivers a permanently-failing ("poison") message **forever** - set `max_deliver` in production.
- **`backoff`** sets when NATS redelivers a delivery nobody settled (a crashed worker, an `ack_wait` that ran out), e.g. `[1, 5, 30]` seconds, and replaces `ack_wait` with its first step; pair it with `max_deliver` greater than the number of backoff steps. On its own it does not space out failed messages: the transport NAKs those, and a plain NAK is redelivered at once. To a NAK with a delay (`nak_delay`), NATS adds `backoff[n] - backoff[0]`.
- **`ack_wait`** is how long JetStream waits for an ACK before considering a delivery failed and redelivering - raise it for handlers that legitimately take a while.

**Symfony's retry strategy is ignored with `retry_handler: nats`.** Symfony's retry listener runs for every
transport, and FrameworkBundle gives each one a retry strategy (`max_retries: 3` by default). In nats mode the
transport does not publish the copy that retry sends, because NATS redelivers the original after the NAK, so
`max_retries`, `delay` and `multiplier` have no effect and `max_deliver` bounds the attempts. The worker then
settles the original: Symfony Messenger up to 7.4.21 and 8.1.9 rejects it, and 7.4.22, 8.1.10 and later
acknowledge it, since the retry was sent ([symfony/symfony#67038](https://github.com/symfony/symfony/pull/67038)).
The transport NAKs it either way. Set `max_retries: 0` on the transport anyway: with retries left on, Symfony
still logs each failure as a retry it never makes ("Sending for retry #1") and never treats the message as
failed for good. To have Symfony's retry strategy decide while NATS redelivers, use `retry_handler: symfony` with
`retry_via: nak` instead. The transport warns about retries left on in nats mode through its logger (see
[Logging](#logging)), once per transport object, so once per worker, the first time it leaves out such a retry:

```text
retry_handler=nats on stream "my-stream", subject "my-topic": Symfony's retry strategy retried a message that NATS redelivers itself. Set max_retries: 0 on this transport (Symfony still retries a RecoverableExceptionInterface), or have NATS carry out Symfony's retries with retry_handler: symfony and retry_via: nak (README, "Retry Handler Behavior").
```

The warning reads no configuration: a strategy that does not retry never sends a retry, so with `max_retries: 0`
it appears only when a handler throws a `RecoverableExceptionInterface`, which Symfony retries whatever
`max_retries` says. It works the same when `retry_handler` comes from a DSN in an environment variable.

> ⚠️ **Up to 5.7.1 of this transport, `max_retries: 0` is required with `retry_handler: nats` on Symfony
> Messenger 7.4.22, 8.1.10 or later.** Those releases acknowledge the message they send for retry, and 5.7.1
> and earlier passed that ACK on to NATS: with retries left on, a message whose handler failed once was gone,
> neither redelivered nor in a failure transport (#90). Later releases NAK it.

**A failure transport is not for nats mode.** Symfony sends a message there each time it treats a failure as
final: with `max_retries: 0` that is every failed delivery, so a message that keeps failing lands there up to
`max_deliver` times, and with retries left on only an unrecoverable failure lands there. In nats mode NATS's own
handling of a message that keeps failing takes its place: `max_deliver`, and the JetStream `MAX_DELIVERIES`
advisory. To keep a copy of each message given up on, use [`retry_via: nak`](#retrying-through-a-nak-retry_via-nak)
with a failure transport, which works as in symfony mode while NATS still redelivers the original (see the steps
below).

A later release may give nats mode one failure-transport copy, at the last delivery `max_deliver` allows: an event
subscriber can add Symfony's `SentToFailureTransportStamp` to every earlier failed delivery, which Symfony's
`SendFailedMessageToFailureTransportListener` then skips, with `max_retries: 0` so that Symfony retries nothing
itself. Symfony Messenger 7.4.6 to 7.4.8 and 8.0.6 to 8.0.8 ignore that stamp, and send every failed delivery. No
such subscriber exists yet.

**Nor is a `DispatchOnFailureStamp`** (Symfony Messenger 8.2). The stamp names a message to dispatch when the
stamped one fails for good, in place of a failure transport, and Symfony dispatches it each time it treats a
failure as final, as it sends a message to a failure transport. With `max_retries: 0` the failure message is
therefore dispatched at every failed delivery, up to `max_deliver` times, while NATS redelivers the message. With
retries left on it is dispatched for an unrecoverable failure only: a message that keeps failing never has it
dispatched, also not when NATS stops redelivering it. To have it dispatched once, when the retries are used up,
use [`retry_via: nak`](#retrying-through-a-nak-retry_via-nak): Symfony's retry strategy decides, NATS redelivers
the original, and the failure message is dispatched at the delivery Symfony gives up on.

> **Tested by:** `testDispatchOnFailureStampIsDispatchedOnlyWhenSymfonyGivesUpThroughTheWorker`, through
> Symfony's Worker; skipped before Symfony Messenger 8.2.

NATS's handling keeps the message in the stream after its last delivery only on some streams. NATS keeps it on a
stream with limits retention, and on a work-queue stream with one replica, or with three on NATS 2.12.5 and later.
It deletes it from a stream with interest retention inside a cluster, within seconds to about two minutes, and from
a replicated work-queue stream before 2.12.5; on a standalone server an interest stream loses it at a restart before
NATS 2.12.9 and on 2.14.0. On those streams a message that kept failing in nats mode leaves nothing behind but the
advisory, and up to 5.9.0 this section did not say so. Use `retry_via: nak` with a failure transport there, or a
stream with limits or work-queue retention. [docs/symfony_retry_via.md](docs/symfony_retry_via.md) has the
measurements. Since 5.10.0 `setup()` in nats mode with `max_deliver` warns once when the stream is one of those:

```text
retry_handler=nats on stream "my-stream": NATS 2.15.2 deletes a message that reached max_deliver from a stream with interest retention on a clustered server, so a message that keeps failing leaves nothing behind but the MAX_DELIVERIES advisory. Use retry_handler: symfony and retry_via: nak with a failure transport, or a stream with limits or work-queue retention (README, "Retry Handler Behavior").
```

To move a transport from nats mode to `retry_via: nak`:

1. Set `retry_handler: symfony` (or drop it, it is the default) and `retry_via: nak`.
2. Give the transport the `retry_strategy` that `nak_delay` and `max_deliver` stood for (`max_retries`, `delay`,
   `multiplier`, `max_delay`), and drop `nak_delay` and `backoff`: the builder refuses both with `nak`.
3. Set `max_deliver` above `max_retries + 1`, or leave it unset. At `max_retries + 1` or below, the retry of the
   last delivery it allows goes out as a copy, without its delay (logged once).
4. Add a failure transport for the messages Symfony gives up on.
5. Run `messenger:setup-transports`: the consumer keeps its `backoff` and its `max_deliver` until setup writes the
   new ones, and messages redelivered meanwhile still go by them.

> **Tested by:** `testSetupInNatsModeWarnsAboutAStreamWhereNatsDeletesWhatMaxDeliverStops`, `testSetupLogsNothingWhereNatsKeepsWhatMaxDeliverStops`, the scenario `In nats mode, setup warns about an interest stream when the server deletes a message stopped at max_deliver` (`nats_max_deliver.feature`), the example `nats-retry-on-a-cluster.php`

```yaml
framework:
  messenger:
    transports:
      nats_transport:
        dsn: 'nats-jetstream://localhost:4222/my-stream/my-topic?retry_handler=nats&max_deliver=5&nak_delay=10'
        retry_strategy:
          max_retries: 0
```

> **Tested by:** `testRejectUsesTermByDefault`, `testRejectUsesNakWhenRetryHandlerIsNats`, `testBeforeMessenger81AMessageThatCannotBeDecodedIsTermedAndItsErrorThrown`, `testBeforeMessenger81ATermThatFailsLeavesTheDecodeErrorThrown`, `testAnErrorOfTheSerializerOtherThanADecodingFailurePropagatesWithTheMessageUnsettled`, `testTheWorkerReadingTheWholePullFirstLeavesNoMessageHandledWhenTheSecondsDecodeFails`, `testFromMessenger81AMessageThatCannotBeDecodedGoesOnAsTheDecodingFailure`, `testNatsModeTermsAMessageThatCouldNotBeDecodedWhenTheWorkerSettlesIt`, `testSymfonyModeLeavesAMessageThatCouldNotBeDecodedToSymfonysRetryStrategy`, `testNatsModeTermsAnUnrecoverableFailureAndNaksTheRest`, `testNatsModeRunsAnUnrecoverableFailureOnceThroughTheWorker`, the Behat scenarios `A message that cannot be decoded is TERMed in nats mode, so no worker gets it again`, `A message that cannot be decoded is settled in symfony mode` and `An unrecoverable failure runs once in nats mode`, `testHandleFailedDeliveryUsesNakWithDelayWhenConfigured`, `testSetupAppliesConsumerRetryTuning`, `testBuildAcceptsNatsRetryTuningOptions`, `testBuildUsesRetryHandlerFromQuery`, `testNatsModeDoesNotPublishTheCopySymfonysRetrySends`, `testWorkerRetryInNatsModeNaksTheOriginalWithoutPublishingACopy`, `testWorkerInNatsModeNaksOnlyTheDeliveryItSentForRetry`, `testAckNaksADeliveryWhoseRetryCopyNatsModeLeftOut`, `testSymfonyModeAcksADeliveryItPublishedTheRetryCopyOf`, `testNatsModeWarnsOnceThatSymfonysRetryStrategyIsOn`, `testNatsModeWithoutSymfonysRetriesLogsNoWarning`, `testNoWarningWhenSendLeavesOutNoRetryCopy`, `testEachTransportWarnsOnceAboutItsOwnStreamAndSubject`, Behat scenarios `nats_nak.feature` (with `A message that fails once is redelivered with Symfony's default retry strategy`), `nats_term.feature` and `Symfony's retry strategy is ignored with the NATS retry handler`, the example `nats-retry.php`; the Behat feature `nats_retry_copy.feature` (symfony mode with `retry_via: copy`), the scenarios `A message stopped at max_deliver on a <retention> stream, across a restart of the server`, `A backoff spaces out the redeliveries of nats mode when the NAKs carry nak_delay <nak_delay>` and `A worker whose handler fails while its server goes away carries on through another server, in <mode> mode`, and the examples `retry-via-copy.php` and `nats-retry-backoff.php`

#### Retrying through a NAK (`retry_via: nak`)

In symfony mode, Symfony's retry strategy decides whether and when a failed message is retried. By default
(`retry_via: copy`) its retry reaches NATS as a copy: a new message on the same subject, while the failed
delivery is settled for good, with a TERM or, from Symfony Messenger 7.4.22 and 8.1.10 on, an ACK. With
`retry_via: nak` the copy is not published: the transport NAKs the failed delivery with the delay Symfony
computed, and NATS redelivers the original.

```yaml
framework:
  messenger:
    transports:
      async:
        dsn: 'nats-jetstream://localhost:4222/my-stream/my-topic?retry_via=nak'
        retry_strategy: { max_retries: 3, delay: 1000, multiplier: 2, max_delay: 60000 }
```

| | `retry_via: copy` (default) | `retry_via: nak` | `retry_handler: nats` |
|---|---|---|---|
| Decides whether to retry | Symfony's retry strategy | Symfony's retry strategy | NATS, up to `max_deliver` |
| Waits before a retry | Symfony's delay with `scheduled_messages` (NATS 2.12+), at a whole second rounded up, at most `stream_max_age` less a second; otherwise not at all (logged once) | Symfony's delay, to the millisecond, on any server | `nak_delay` |
| A retry is | a new message in the stream | the same message, redelivered | the same message, redelivered |
| `willRetry()` and the retry count | right | right, from the delivery count | false and 0, with `max_retries: 0` |
| Given up on | a TERM, one failure-transport copy | a TERM, one failure-transport copy | NATS redelivers nothing after `max_deliver` and publishes `MAX_DELIVERIES`; the message stays on some streams only |
| An unrecoverable failure | 1 run, a TERM, one failure-transport copy | 1 run, a TERM, one failure-transport copy | 1 run, a TERM (5.10.0; up to `max_deliver` runs before) |
| A message that cannot be decoded | Symfony's retry strategy and failure transport on Messenger 8.1 and later; before, a TERM, and the decode error stops the worker | the same | a TERM; before Messenger 8.1 the decode error also stops the worker |
| Failure transport | keeps what Symfony gives up on | keeps what Symfony gives up on | not for this mode |
| Other consumers on the subject | handle each retry copy as well | see nothing extra | see nothing extra |
| While a retry waits | holds nothing | holds one of the consumer's `max_ack_pending` slots | holds a slot for `nak_delay` |
| `max_deliver` | caps deliveries nobody settles | the same; past it a retry goes on as a copy | caps every redelivery |

Use `nak` on NATS 2.9 to 2.11, where a copy can't wait; for delays shorter than a second, or exact ones; when a
retry must not add a message to the stream; and when other consumers read the subject. Stay on `copy` when many
messages may wait at once with long delays: each waiting retry holds a `max_ack_pending` slot (1000 by default),
and once they are all held the consumer gets no new messages. Give the strategy a `max_delay` with `nak`, and keep
it below `stream_max_age`: a message that expires while it waits leaves the stream before its retry.

- The retry count is the count the message was published with plus its earlier deliveries, read from the
  delivery's reply subject. A delivery nobody settled, after a crash or an `ack_wait` that ran out, counts as a
  retry.
- The worker settles a retried message with `ack()` (Symfony Messenger 7.4.22, 8.1.10 and later) or `reject()`
  (earlier releases). The transport NAKs it either way, after checking the connection, as for any failure.
- A NAK cannot carry every retry. A retry copy without its delivery token is published as with `copy`. So is
  the retry of the last delivery `max_deliver` allows: NATS redelivers nothing after that delivery, so a NAK
  would end the message there, handled by nobody and in no failure transport. The copy goes on as a new
  message, with the retry count Symfony gave it and deliveries of its own, so Symfony's strategy runs to its
  end whatever `max_deliver` is. That one retry does not wait for its delay unless `scheduled_messages` is on
  (logged once per worker, since 5.10.0), it adds a message to the stream, and other consumers on the subject
  receive it. `max_deliver` is optional:
  leave it unset, or set it above the retries you expect, and it only caps deliveries nobody settles.
- The last delivery is the one the consumer's own `max_deliver` allows, which is what NATS applies, not the
  option's: the option takes effect only once `setup()` writes it to the consumer. The transport reads the
  consumer's limit at the first retry that needs it, and again after a minute (5.9.1). A consumer whose limit
  differs from the option, such as one another configuration's setup changed, or one with a limit while the option
  is unset, is followed and logged once as a warning. A user who may not ask for consumer info
  (`$JS.API.CONSUMER.INFO.<stream>.<consumer>`), whom the server refuses at once, leaves the option to decide, as up
  to 5.9.0, with one warning, and is not asked again on that connection. A JetStream error, such as a consumer that
  does not exist, a read that fails on the connection, as during a server restart, and one that gets no answer within
  `request_timeout` leave the value read before, or the option when nothing was read, to decide for that retry only,
  with one warning, and the next retry asks again. Up to 5.11.0 a read that failed on the connection or timed out made
  the send of the retry fail and stopped the worker: NATS redelivers nothing after the last delivery `max_deliver`
  allows, so that delivery was lost with no failure-transport copy, and with `batching` above 1 each stop also cost
  the messages behind it in the batch a delivery without a handler run (measured on nats-server 2.15.3 and 2.10.29).
  Up to 5.9.0 the option always decided, and such a consumer lost the retry of its last delivery: with the option
  unset or at 5 on a consumer limited to 3, the message ran 3 times and was gone, with no failure-transport copy.
- The builder refuses `retry_via` with `retry_handler: nats`, and with `nak` a positive `nak_delay` (the NAK
  carries Symfony's delay) and `backoff` (NATS would add `backoff[n] - backoff[0]` to each retry's delay). Run
  `messenger:setup-transports` after taking a `backoff` out: a consumer that still has one keeps adding it.
- `scheduled_messages` still schedules a `DelayStamp` the application sets itself. Symfony's retries are not
  scheduled with `nak`, except the two retries above that go out as a copy.
- A message that cannot be decoded goes through the retry strategy like any failure on Symfony Messenger 8.1 and
  later, which hand it to the worker as a message, and each NAK retry carries its earlier deliveries as its retry
  count, so `max_retries` ends the retries. On 8.1.11 and later one the serializer throws on, as this transport's
  igbinary serializer does, fails once, as unrecoverable. Before 8.1 it is TERMed at once and the decode error thrown.
- A retry that waits while the server restarts is still redelivered once, up to a second early: the server
  keeps the time in whole seconds.
- On NATS 2.9 the server now and then reports a redelivery as a first delivery, when its NAK delay ends just as
  a pull expires: a delay equal to `max_batch_timeout`. Both are 1 second by default, and the retry strategy's
  jitter makes an exact match rarer. Symfony then repeats the first delay and allows one retry more. No
  message is lost, and NATS 2.10 and later do not do it.

[docs/symfony_retry_via.md](docs/symfony_retry_via.md) is the reference: the terms, the three setups delivery by
delivery, what the server does with a NAK, and what was measured.

> **Tested by:** `testRetryViaIsCopyUnlessSetToNak`, `testBuildWithInvalidRetryViaThrowsException`, `testBuildRefusesRetryViaInNatsMode`, `testBuildRefusesAPositiveNakDelayWithNakRetries`, `testBuildRefusesBackoffWithNakRetries`, `testRetryViaCopyStillAcceptsNakDelayAndBackoff`, `testNakRetryNaksWithTheDelaySymfonyComputed`, `testNakRetryNaksPlainlyForADelayOfZero`, `testNakRetryNaksWithTheDelayOfARecoverableException`, `testNakRetryCutsADelayThatWouldOverflow`, `testNakRetryFollowsSymfonysRetryStrategyThroughTheWorker`, `testNakRetryTermsADeliverySymfonyDoesNotRetry`, `testNakRetryTermsAnUnrecoverableFailure`, `testFromMessenger81TheDecodingFailureOfARedeliveryCarriesItsRetryCount`, `testNakRetryPublishesTheCopyOfTheLastDeliveryMaxDeliverAllows`, `testNakRetryNaksADeliveryThatIsNotKnownToBeTheLast`, `testNakRetryRunsSymfonysStrategyToItsEndPastMaxDeliver`, `testNakRetryPublishesTheCopyOfTheConsumersLastDeliveryWhateverTheOptionSays`, `testNakRetryNaksADeliveryTheConsumerStillRedelivers`, `testTheConsumersMaxDeliverIsReadAgainOnceItIsAMinuteOld`, `testAConsumerThatCannotBeReadLeavesTheOptionAndIsNotAskedAgainOnThatConnection`, `testTheUnreadableConsumerWarningNamesTheSubjectJetstreamDomainOrApiPrefixQualifies`, `testAConsumerUnreadableLaterLeavesTheValueReadBefore`, `testARetryAfterSetupAsksForTheConsumersLimitAgain`, `testAConsumerReadThatFailsOnTheConnectionOrTimesOutLeavesTheOptionForThisRetryAndIsAskedAgain`, `testAConsumerReadThatFailsOnTheConnectionOrTimesOutLaterLeavesTheValueReadBefore`, `testAConsumerReadThatFailsOtherwisePropagatesFromTheSendOfTheRetry`, `testGetGivesARedeliveredMessageItsEarlierDeliveriesAsRetryCount`, `testGetAddsTheEarlierDeliveriesToTheRetryCountTheMessageCarries`, the Behat features `nats_retry_via.feature` and `nats_retry_via_consumer_info.feature`, and the examples `retry-via-nak.php`, `retry-via-nak-edge-cases.php`, `retry-via-nak-past-max-deliver.php`, `retry-via-nak-consumer-info.php`, `retry-via-nak-server-behaviour.php`, `retry-via-nak-across-a-restart.php` and `retry-via-copy-or-nak.php`, and, with `nak`, the outline `A message given up on without a failure transport stays on a limits stream and leaves a <retention> one, with retry_via <via>` of `nats_retry_copy.feature` and the second case of the example `retry-via-copy.php`. CI's lowest leg runs them on a Symfony Messenger that rejects a retried message (7.4.0 in the unit tests, 7.4.21 in the functional test app), the PHP 8.5 leg on one that acknowledges it.

#### Keeping a message Symfony gives up on

In symfony mode, with either `retry_via`, a message Symfony gives up on (its retries used up, an unrecoverable
failure, no retries configured) is TERMed. A TERM removes it from a stream with work-queue or interest retention, so
on such a stream only a failure transport keeps it. Two setups keep such a message:

- **A failure transport that is a NATS transport, on a stream of its own.** Symfony stores its copy of the message
  there, in JetStream:

  ```yaml
  framework:
    messenger:
      failure_transport: failed
      transports:
        async:
          dsn: 'nats-jetstream://localhost:4222/my-stream/my-topic?retry_via=nak'
          retry_strategy: { max_retries: 3, delay: 1000, multiplier: 2 }
        failed:
          dsn: 'nats-jetstream://localhost:4222/my-failed-stream/my-failed-topic?stream_max_age=604800'
  ```

  Symfony's `messenger:failed:*` commands list, show, retry and remove the messages stored there (see
  [Inspecting, Retrying and Removing Messages](#inspecting-retrying-and-removing-messages)), `messenger:stats` counts
  them, and `messenger:consume failed` handles them again, as on any transport.

  The failure transport's stream has limits retention unless `stream_retention` says otherwise, so a message
  handled again by `messenger:consume failed` stays stored there until the stream's limits remove it: give it
  `stream_max_age` or another limit. One handled by `messenger:failed:retry` is deleted.
- **A stream with limits retention, without a failure transport.** A TERM does not remove a message from it, so the
  message stays until the stream's limits (`stream_max_age` and the others) remove it. The stream keeps every
  handled message as well: the one Symfony gave up on is named by its `MSG_TERMINATED` advisory
  (`$JS.EVENT.ADVISORY.CONSUMER.MSG_TERMINATED.<stream>.<consumer>`), whose `stream_seq` is its stream sequence,
  or found with a consumer of your own.

The transport has no option that leaves such a message in a work-queue or interest stream instead: that was
`give_up_via: nak` ([#119](https://github.com/ideaconnect/symfony-nats-messenger/pull/119)), not taken for the
reasons in [docs/PRs/PR-113-symfony-retry-via.md](docs/PRs/PR-113-symfony-retry-via.md) ("Rejected Alternatives").

> **Tested by:** the Behat scenarios `Failed message routed to Symfony failure transport via TERM` (`nats_term.feature`) and `A message that keeps failing is retried through NAKs, then given up on with one failure copy` (`nats_retry_via.feature`), each with a failure transport on a NATS stream of its own that `messenger:stats` counts, and the outline `A message given up on without a failure transport stays on a limits stream and leaves a <retention> one, with retry_via <via>` of `nats_retry_copy.feature` for what a TERM leaves on each retention. Symfony's `messenger:failed:*` commands on that transport are tested in [Inspecting, Retrying and Removing Messages](#inspecting-retrying-and-removing-messages).

#### Inspecting, Retrying and Removing Messages

The transport implements Symfony Messenger's `ListableReceiverInterface` (#217). Symfony's commands that list messages
or read one by its id work on it:

| Command | On a NATS transport |
|---|---|
| `messenger:failed:show [id]` | lists the messages of the failure transport with their errors, or shows one |
| `messenger:failed:retry <id>...` | handles those messages again; each handled one is deleted from the stream |
| `messenger:failed:retry` without ids | goes through every waiting message, one at a time, and ends; with `-n` it needs ids, or on Symfony Messenger 8.2 a filter |
| `messenger:failed:remove <id>...` (`--all` too) | deletes those messages from the stream |
| `messenger:show <transport> [id]` | Symfony Messenger 8.2: lists the messages a transport's consumer has still to handle, or shows one |
| `--class-filter`, `--failed-after`, `--failed-before` | filter the listing: `--class-filter` of `messenger:failed:show` and `messenger:failed:remove` on every Symfony Messenger release the transport supports; from 8.2 on also `--class-filter` of `messenger:show` and `messenger:failed:retry`, and the two dates on the `messenger:failed:*` commands |

8.2's `FailedMessageRepository` works on it the same way.

- **The id is the stream sequence**, as a decimal string: `1`, `2`, and so on. `get()` keeps its own id, the
  delivery's reply subject, which no command passes back.
- **What is listed is what the consumer has still to handle**: the messages above its ack floor (every message at and
  below it is acknowledged), on the subjects of its live filters, oldest first. A listing reads the stream with the
  leader's `$JS.API.STREAM.MSG.GET`, one request per message, and changes nothing about the consumer: no delivery, no
  pending count. On a limits or interest stream, a message acknowledged out of order above the floor is listed too,
  and so is one a worker is handling at that moment: the consumer's info has no state per message. A delayed message
  of `scheduled_messages` waits on `<topic>.delayed.<uuid>`, which no filter takes, so it is not listed.
- **An id that names no message the consumer has still to handle is not found**: one that is no stream sequence, at
  or below the ack floor, no longer stored, or on a subject no filter of the consumer takes, such as another
  transport's on the same stream.
- **A message these commands are done with is deleted from the stream**, by its sequence: one retried and handled,
  removed, or redispatched. It was read by its id, not delivered, so there is no delivery to acknowledge or TERM. A
  consumer that holds it ack-pending, or has yet to deliver it, carries on without it: measured on nats-server 2.10.29
  and 2.14.10, on limits and work-queue streams. A message that is already gone counts as deleted.
- **The copy of a skipped or redispatched message gets a `Nats-Msg-Id` of its own** when the message carries a
  deduplication id (`deduplicate: true` on the transport it was sent through or on the failure transport, or a
  `DeduplicationIdStamp` of the application's): the copy that a skip sends back to the failure transport, and the
  one a redispatch sends to the message's own transport, are published before the message is deleted. Up to
  5.18.2 they had the id of the failure copy or of the first send, which the stream still held within its duplicate
  window, so JetStream dropped them and the delete lost the message (#230). The same holds for a message a worker
  could not decode, which Symfony Messenger 8.1 and later keep in the failure transport as the decoding failure: its
  deduplication id, if it has one, is inside the failure's payload, where the transport cannot read it, so a listed
  decoding failure always gets the `CopiedFromStreamStamp`, and its redispatch gets an id of its own when its message
  has a deduplication id (#232); without one it gets no `Nats-Msg-Id`, as before. See
  [Duplicate Protection](#duplicate-protection).
- **The retry of such a message is published as a copy**, whatever `retry_via` or `retry_handler` say: no NAK can
  carry the retry of a message that was not delivered, and leaving the copy out would lose the message when the
  original is deleted. The copy goes out at once, without its delay, with one warning per transport, unless
  `scheduled_messages` is on (NATS 2.12 and later). Its retry count is what Symfony gave it.
- **`messenger:failed:retry --keepalive` has nothing to keep alive** on a NATS transport, because the command reads
  the message and the consumer did not deliver it. The transport sends nothing. A worker that consumes the failure
  transport at the same time can handle the same message, so do not run both at once.
- **A message the serializer cannot decode** is listed as the decoding failure from Symfony Messenger 8.1 on
  (`messenger:show` says "The message could not be decoded."). Before 8.1, as `get()` does, it is deleted and its
  error thrown.
- **`stream_deny_delete: true` refuses every delete.** A retried or removed message then stays, and Symfony's command
  fails with a `TransportException` that names the option. A failure transport whose messages are retried or removed
  by id needs a stream without it.
- **Cost**: one request per listed message, so with a long round trip, list with a limit (`messenger:failed:show`
  shows 50 by default). Measured on loopback with 1000 messages stored: `all(50)` took 0.01 s and `all()` 0.17 s.

The process that runs these commands needs, besides what [Permissions a Worker Needs](#permissions-a-worker-needs)
lists for a worker of that transport, publish permission to:

- `$JS.API.CONSUMER.INFO.<stream>.<consumer>`, for the ack floor and the filters;
- `$JS.API.STREAM.MSG.GET.<stream>`, to read the messages;
- `$JS.API.STREAM.MSG.DELETE.<stream>`, to delete them.

A refused read or delete fails with a `TransportException` that names the subject to grant, and a consumer that does
not exist with one that says to run `messenger:setup-transports`.

> **Tested by:** `testTheTransportIsListable`, `testAllListsTheStoredMessagesInStreamOrderWithTheirSequenceAsTheId`, `testAListedEnvelopeCarriesNoStampOfADelivery`, `testAllStopsAtTheLimitWithoutReadingFurther`, `testAllMergesTheWalksOfTwoFiltersInStreamOrder`, `testAllWalksTheFiltersTheLiveConsumerHas`, `testAllStartsAboveTheAckFloor`, `testAllSkipsTheSubjectsNoFilterTakes`, `testAllOfAConsumerWithoutFiltersWalksTheWholeStream`, `testAllReadsOnPastAMessageTheCallerDeleted`, `testFromMessenger81AMessageThatCannotBeDecodedIsListedAsTheFailure`, `testBeforeMessenger81AMessageThatCannotBeDecodedIsDeletedAndItsErrorThrown`, `testAMissingConsumerSaysToSetTheTransportUp`, `testARefusedReadNamesTheSubjectToGrant`, `testFindReadsAMessageByItsSequence`, `testFindOfAnIdThatIsNoSequenceIsNull`, `testFindOfAMessageAtOrBelowTheAckFloorIsNull`, `testFindOfAMessageThatIsNoLongerStoredIsNull`, `testFindOfAMessageOnASubjectNoFilterTakesIsNull`, `testSettlingAListedEnvelopeDeletesItBySequenceOnly`, `testAnEnvelopeWhoseIdIsNotItsListedSequenceIsSettledAsADelivery`, `testKeepaliveOfAListedEnvelopeSendsNothing`, `testKeepaliveOfAnEnvelopeWhoseIdIsNotItsListedSequenceKeepsTheDeliveryAlive`, `testSettlingAListedEnvelopeOfAMessageThatIsGoneSucceeds`, `testADeleteTheStreamDeniesNamesTheOption`, `testARefusedDeleteNamesTheSubjectToGrant`, `testADeleteTheServerDidNotConfirmIsAnError`, `testTheRetryOfAListedEnvelopeIsPublishedAndTheOriginalDeleted`, `testTheRetryOfAListedEnvelopeWarnsThatItLosesItsDelay`, `testRetryingEveryFailedMessageHandlesEachOnceAndEnds`, `testRetryingAFailedMessageByIdThatFailsAgainKeepsItsCopy`, `testASkippedMessageWithADeduplicationIdStaysInTheFailureTransport`, `testARedispatchedMessageWithADeduplicationIdIsStoredOnItsTransport`, `testARedispatchedMessageThatFailsAgainGetsARetryAndAFailureCopyOfItsOwn`, `testASkipWhoseCopyIsStoredAlreadyDeletesTheOriginalAndKeepsOneCopy`, `testARedispatchWhoseCopyIsStoredAlreadyDeletesTheOriginalAndKeepsOneCopy` (`ListableReceiverTest`, with Symfony's own commands, Worker and listeners), the Behat feature `nats_failed_messages.feature`, the example `failed-messages.php`. The out-of-order acknowledgements, the deletes a consumer holds or has yet to deliver, `stream_deny_delete` and the cost were measured on nats-server 2.10.29 and 2.14.10 in the triage of #217.

### Long-Running Handlers (`--keepalive`)

NATS redelivers a message that is not acknowledged within the consumer's `ack_wait` (30 seconds unless set),
possibly to another worker, even while a handler is still working on it. `messenger:consume --keepalive`
prevents that: every few seconds (5 by default, `--keepalive=N` to change it) Symfony has the transport tell
NATS that the message is still in progress, which restarts its `ack_wait`.

From Symfony Messenger 8.1.12 on (8.2 included), each alarm covers the message being handled and the messages
of the same pull that still wait for their turn: the Worker reads the whole pull before it handles the first
message (see [Batching Explained](#batching-explained)) and keeps everything it already pulled alive. On every
earlier release (7.4, 8.0, and 8.1.0 to 8.1.11), it does not cover those that still wait. So before 8.1.12, with
`batching` above 1, set an `ack_wait` longer than a whole pull takes, or use `batching: 1`. On every release it
also covers the messages a batch handler holds.

```bash
symfony console messenger:consume nats_transport --keepalive=10
```

Symfony sends the keepalive from a `SIGALRM` signal handler, which needs the `pcntl` extension and can
interrupt the handler at any point. The NATS client is asynchronous, and PHP does not let it wait inside a
signal handler, so the transport queues the in-progress acknowledgement there, and it goes out the next time
the event loop runs:

- **A handler that waits on asynchronous work** - any call to NATS through this library, such as dispatching
  a message to a NATS transport, or amphp-based I/O - lets it out at once, or up to a second late when an event
  loop extension such as `event` is loaded. PHP runs the signal handler there only once something wakes the event
  loop, so the transport wakes it once a second, from the first message it receives until `close()`.
- **A handler that only blocks**, in a worker without `--concurrency` - plain PHP work, or blocking calls such as
  PDO queries or curl requests - lets it out only once it returns, too late to restart the timer. For such a
  handler, set `ack_wait` longer than its longest run instead; with `batching` above 1, make it cover a whole pull
  too, the setting that is safe on every release.

Keep `ack_wait` well above the keepalive interval plus that second, so a keepalive that goes out a little late
still arrives in time.

**Batch handlers** (Symfony's `BatchHandlerInterface`) acknowledge a message only when its batch is processed,
and the worker goes on pulling until then. `ack_wait` runs for every message the batch holds. A batch stays open
until it is full or a pull comes back empty. From Messenger 8.1 on, an empty pull closes it only once its last
message is as old as the handler's `getIdleTimeout()`: 1 second by default, and never with `null`. As long as no
pull comes back empty, the Worker also processes a batch 30 seconds after its last message (from Messenger 7.4.7,
8.0.7 and 8.1 on). So a steady trickle, other messages on the same transport, or a longer idle timeout can keep it
open past `ack_wait`. NATS then delivers its messages again, to the same worker too, and the handler gets them
twice, often within one batch. The transport's default options are enough for this: with `ack_wait` at its
30 seconds, a batch size of 100 and a message every 0.4 s do it. Each extra delivery counts against `max_deliver`.
Either run the worker with `--keepalive`, which covers every message the batch holds, or set `ack_wait` above the
longest time a batch can stay open plus the run of `process()`. With a `null` idle timeout there is no longest
time, so such a handler needs `--keepalive`. A `process()` that only blocks holds the keepalive back, so `ack_wait`
has to be above its run with `--keepalive` too.

**With `--concurrency`** (Messenger 8.2) child processes run the handlers, and the worker acknowledges a finished
message only when the pull in progress ends, up to [`max_batch_timeout`](#batch-timeout) later. Set `ack_wait`
above the handler's longest run plus `max_batch_timeout`, or use `--keepalive`. Here `--keepalive` also covers a
handler that only blocks, a batch handler's `process()` included, because the worker's own process sends it.

> **Tested by:** `testKeepaliveSendsInProgressForReplyToken`, `testKeepaliveFromASignalHandlerQueuesTheAcknowledgementInsteadOfWaiting`, `testKeepaliveDoesNotWaitForTheAcknowledgement`, `testKeepaliveWithoutAConnectionSendsNothingAndDoesNotDial`, `testKeepaliveWhoseAcknowledgementFailsRaisesNoUnhandledError`, `testKeepaliveThroughTheWorkerCoversTheWholePullFromMessenger8112On`, `testKeepaliveThroughTheWorkerCoversEveryMessageABatchHandlerHolds`, `testTheFirstMessageStartsOneUnreferencedTimerAndAnEmptyPullNone`, `testCloseEndsTheTimerAndTheNextMessageStartsAnother`, `testCloseEndsTheTimerOfATransportThatLostItsConnection`, `testATransportOutOfScopeLeavesNoTimer`, `testATransportThatOnlySendsHasNoTimer`, `testWithTheEventExtensionAnAlarmDuringOneLongWaitReachesKeepalive` (`KeepaliveTimerTest`), Behat scenarios `A message handled for longer than ack_wait is not redelivered while keepalive runs` and `Messages a batch handler holds past ack_wait are not redelivered while keepalive runs`. The idle timeout and the `--concurrency` part were measured by hand on Messenger 8.2.3 and nats-server 2.15.4.

## Important: Consumer Strategies

This is critical to understand before setting up multiple transport instances:

### ⚠️ Strategy A: Same Consumer, Batching = 1

**Use when:** Multiple instances should cooperate on the same consumer

```yaml
# All instances use the same consumer with batching=1
transports:
  nats_worker_1:
    dsn: 'nats-jetstream://localhost/my-stream/my-topic'
    options:
      consumer: 'shared-consumer'  # Same consumer name
      batching: 1                  # MUST be 1 for shared consumers

  nats_worker_2:
    dsn: 'nats-jetstream://localhost/my-stream/my-topic'
    options:
      consumer: 'shared-consumer'  # Same consumer name
      batching: 1                  # MUST be 1 for shared consumers
```

**Why batching must be 1:**
- With explicit acknowledge (ACK) mode, only messages that are explicitly acknowledged are considered processed
- Multiple instances sharing the same consumer need to ACK individually
- Batching > 1 with multiple instances causes delivery conflicts
- Each instance should fetch and ACK one message at a time

**Benefits:**
- Automatic load balancing across instances
- NATS handles message distribution
- Guaranteed single processing per message

> **Tested by:** `testReadmeBatchingExamplesAreAccepted` (batching=1), Behat scenario `Partial message consumption with multiple consumers`

### ✅ Strategy B: Different Consumers, Any Batching

**Use when:** Each instance needs independent message processing (duplicates allowed)

```yaml
# Each instance uses a different consumer
transports:
  nats_worker_1:
    dsn: 'nats-jetstream://localhost/my-stream/my-topic'
    options:
      consumer: 'worker-1-consumer'   # Unique consumer per instance
      batching: 10                    # Can use any batching

  nats_worker_2:
    dsn: 'nats-jetstream://localhost/my-stream/my-topic'
    options:
      consumer: 'worker-2-consumer'   # Unique consumer per instance
      batching: 10                    # Can use any batching
```

**Why this works:**
- Each consumer maintains its own state
- All messages are delivered to all consumers independently
- Each instance can use higher batching for better throughput
- Duplicate processing is expected (fan-out pattern)

**Use cases:**
- Event broadcasting to multiple systems
- Multiple independent processors
- Audit logging / event replay

> **Tested by:** `testReadmeBatchingExamplesAreAccepted` (batching=10), Behat scenario `Partial message consumption with multiple consumers`

## Batching & Timeouts

### Batching Explained

- **Higher batching**: Better throughput, slightly higher latency
- **Lower batching**: Lower latency, slightly reduced throughput
- **Optimal batching**: Depends on message size and processing time

From Symfony Messenger 8.1.12 on, the Worker reads the whole pull before it handles the first message (see
[Retry Handler Behavior](#retry-handler-behavior) for what that means when the serializer throws another exception
while a message of the pull is decoded).

- A pull's messages are delivered together, and `ack_wait` counts from then for each one, so a message waits
  for the handlers of those before it. Unless `--keepalive` covers it (see "Long-Running Handlers" above),
  NATS redelivers it after `ack_wait`, possibly to another worker, while the first worker still holds it and
  handles it later. Without `--keepalive` this holds on every release. See
  [Ack responses and redelivery](https://docs.nats.io/learn/jetstream/acknowledgment): "If a delivery is not
  ack'd, nak'd, or kept alive with in-progress before AckWait runs out, the server treats it as a silent
  failure and redelivers".
- A worker that stops inside a pull (`--limit`, a stop signal) handles the message in hand and settles
  nothing for the rest. Each of the rest comes back after `ack_wait` with one more delivery counted against
  `max_deliver`, which counts as a retry with `retry_via: nak` (see [Retry Handler Behavior](#retry-handler-behavior)).
  What to set: `batching: 1` for workers that stop often or that have a low `max_deliver`.

From Messenger 8.1 on, the Worker passes its `fetch_size` (the `messenger:consume --fetch-size` option) to
`get()`, which does not use it: `batching` alone decides how many messages a pull asks for, because a larger
pull waits up to [`max_batch_timeout`](#batch-timeout) for its messages. To take more per call, set `batching`.
On Messenger 8.2, `--concurrency` sets the fetch size to the same value unless `--fetch-size` is given
([`ConsumeMessagesCommand.php`](https://github.com/symfony/messenger/blob/v8.2.0/Command/ConsumeMessagesCommand.php#L388)
at `v8.2.0`), and that changes no pull: with `--concurrency=4` and the default `batching`, every pull still asked for
one message (seen in the server's trace on Messenger 8.2.3). For what `--concurrency` means for `ack_wait`, see
[Long-Running Handlers](#long-running-handlers---keepalive).

```yaml
options:
  batching: 1        # Fetch 1 message at a time (low latency)
  batching: 5        # Fetch 5 messages (balanced)
  batching: 20       # Fetch 20 messages (high throughput)
```

> **Tested by:** `testReadmeBatchingExamplesAreAccepted` - values 1, 5, 10, 20, 50 are all verified; `testTheWorkerReadingTheWholePullFirstLeavesNoMessageHandledWhenTheSecondsDecodeFails`, `testGetCalledDirectlyPullsBatchingWhateverFetchSizeItIsGiven`, `testTheWorkersFetchSizeReachesGetButBatchingDecidesThePullSize`, `testKeepaliveThroughTheWorkerCoversTheWholePullFromMessenger8112On`, `testTheWorkerStoppingInsideAPullSettlesNothingForTheRestOfIt`.

### Batch Timeout

Controls how long to wait for a batch to fill:

```yaml
options:
  batching: 10
  max_batch_timeout: 0.5  # Wait max 0.5s for batch to fill
                          # Returns early if timeout reached
```

> **Tested by:** `testReadmeTimeoutExamplesAreAccepted` - values 0.5, 1.0, 2.0 are verified. Behat scenarios `nats_batching.feature`.

**Example scenarios:**
- If you set `batching: 10` and `max_batch_timeout: 0.5`
- If 10 messages arrive quickly, all are fetched immediately
- If only 3 messages arrive in 0.5s, return those 3

### Connection Timeout

Controls the timeout for establishing the NATS connection: the first dial, and each new dial after the connection was lost (see [Losing the Connection](#losing-the-connection)):

```yaml
options:
  connection_timeout: 2.0  # Connection (dial) timeout in seconds
```

> **Tested by:** `testReadmeTimeoutExamplesAreAccepted` (1.0, 2.0, 3.0), `testBuildWithConnectionTimeoutPropagatesMs`

**Purpose:**
- Sets the timeout for the initial TCP/TLS dial and handshake when connecting to NATS
- Also bounds the PING that checks a connection before it is used again, after it sat idle or after an operation failed on it (`ping_after_idle`), unless `request_timeout` is shorter: a server that does not answer within it is treated as gone
- Does **not** bound how long an operation waits for the server's reply, which is `request_timeout`; the batch fetch is bounded separately by `max_batch_timeout`
- Bounds each dial attempt: a dial that fails is tried three times, with pauses of 2 and 4 seconds in between
- Lower values fail faster only when an attempt hangs, as with an unreachable host (about 6 seconds plus three times the value in all); a refused connection fails after about 6 seconds whatever the value
- Higher values tolerate slower connection establishment

**When to adjust:**
- Increase for high-latency networks or geographically distant NATS servers
- Decrease for faster failure detection in local environments
- Default of 1 second works well for most local/regional deployments

### Request Timeout

Controls how long an operation waits for the server's reply: the publish acknowledgement of `send()`, the
confirmation of an ACK with `ack_sync`, and the JetStream API calls of `setup()` and `getMessageCount()`:

```yaml
options:
  request_timeout: 30  # seconds (default: 10)
```

> **Tested by:** `testRequestTimeoutDefaultsToTenSeconds`, `testBuildWithRequestTimeoutPropagatesMs`, `testBuildWithInvalidRequestTimeoutThrowsException`, `testReadmeTimeoutExamplesAreAccepted` (10, 30)

A reply that does not arrive in time fails the operation with the client's `TimeoutException`. For `send()`
that does not prove the message was not stored: the server may have stored it and only its acknowledgement
was late, so dispatching the message again can store it twice, unless it carries a deduplication id (see
[Duplicate Protection](#duplicate-protection)). Raise the value for a slow or distant server,
or for a stream whose writes can take long, such as a replicated one under load; lower it to fail faster.
The wait of a pull in `get()` is bounded by `max_batch_timeout` instead (the client gives up a second later
on a pull the server does not answer at all), and the dial by `connection_timeout`.

### Duplicate Protection

A `send()` that timed out may still have stored the message (see [Request Timeout](#request-timeout)), so
dispatching it again can store it twice. JetStream drops a message whose `Nats-Msg-Id` it already stored within
the stream's duplicate window (`stream_duplicate_window`, 2 minutes unless set), and the transport fills that
header from a `DeduplicationIdStamp`:

```php
use IDCT\NatsMessenger\Stamp\DeduplicationIdStamp;

// Dispatched again with the same id after a send() that failed, the message is stored once.
$bus->dispatch(new OrderPlaced($orderId), [new DeduplicationIdStamp('order-placed-' . $orderId)]);
```

With `deduplicate: true` the transport gives every message an id of its own on its first send. The id is sent
with the message, so a copy sent again keeps it, which covers what Symfony sends again itself: a worker that
stopped after a retry or failure-transport send that timed out, the server having stored the copy, gets the
original redelivered by NATS after `ack_wait` and sends the same copy again, which JetStream drops. For that,
`stream_duplicate_window` has to be longer than `ack_wait` plus the handler's run. Each of Symfony's retries,
and the copy for a failure transport, gets an id of its own, so none of them is taken for the original. So does
the copy that the skip of `messenger:failed:retry` sends back to a failure transport, and the one a redispatch
(`messenger:failed:retry --redispatch`, or `FailedMessageRepository::redispatch()` of Symfony Messenger 8.2) sends
to the message's own transport: Symfony deletes the stored message once it has sent the copy, so a copy JetStream
dropped as a duplicate would lose the message. An id you add yourself, as above, is used with the option off as
well, and covers a message your application dispatches again as a new envelope, which would otherwise get a new id.

The header holds the id together with the subject the message is delivered to and the retry count, and on a
failure-transport copy the transport the message failed on. The subject is the topic, a `NatsSubjectStamp`'s
subject, or for Symfony's retry the subject the message arrived on; for a delayed message it is the subject the
schedule delivers to. JetStream deduplicates per stream whatever the subject, and Symfony hands each transport a
message is routed to the envelope the one before returned, id included, so transports that share a stream (see
[Multi-Subject Streams](#multi-subject-streams)) each keep their copy, and so does each stamped subject you send
one id to. Last comes `:copy-of:<stream>:<sequence>` on a message that the `messenger:failed:*` commands or
`FailedMessageRepository` read from a stream by its sequence (see
[Inspecting, Retrying and Removing Messages](#inspecting-retrying-and-removing-messages)): the transport adds a
`CopiedFromStreamStamp` naming that stream and sequence to such an envelope when it carries a
`DeduplicationIdStamp`, and to a decoding failure whatever it carries, since the deduplication id of the message it
failed to decode may be inside its encoded payload, where the transport cannot read it (#232). The stamp travels
with the copy, so the retries and the failure copy of a redispatched message that fails again are messages of their
own too. A copy made a second time of the same stored message, after a skip or a redispatch whose delete never ran,
gets the same id and is dropped, and the delete then goes ahead.

```yaml
options:
  deduplicate: true   # default: false
```

With [`reconnect: true`](#automatic-reconnect), `resend_on_reconnect: true` puts the id to one more use: a send whose
server went away after it took the message and before it answered goes out once more on the recovered connection,
where JetStream drops it if the first copy was stored.

> **Tested by:** `testSendWithDeduplicationStampsTheEnvelopeAndPublishesItsMessageId`, `testSendKeepsTheDeduplicationIdTheEnvelopeCarries`, `testSendGivesEachRetryAndTheFailureTransportCopyAMessageIdOfItsOwn`, `testSendWithoutDeduplicationSendsNoMessageIdAndAddsNoStamp`, `testSendUsesAnApplicationDeduplicationIdWithTheOptionOff`, `testSendDelayedMessageWithDeduplicationPublishesItsMessageId`, `testDeduplicateIsOffByDefaultAndCanBeEnabled`, `testSendGivesTheCopiesForTwoTransportsOnOneStreamMessageIdsOfTheirOwn`, `testSendGivesTheFailureCopiesOfTwoTransportsMessageIdsOfTheirOwn`, `testSendGivesTheCopiesForTwoStampedSubjectsMessageIdsOfTheirOwn`, `testSendGivesATransportThatDoesNotReadTheStampedSubjectAMessageIdOfItsOwn`, `testSendNamesTheScheduleTargetInTheMessageIdOfADelayedStampedMessage`, `testSendNamesTheReceivedSubjectInTheMessageIdOfARetry`, `testSendNamesTheTopicInTheMessageIdOfAFailureTransportCopy`, `testSendNamesTheStreamMessageACopyWasReadFromLastInItsMessageId`, in `ListableReceiverTest` (Symfony's own command, listeners and `FailedMessageRepository` over a double that deduplicates as JetStream does) `testAListedEnvelopeNamesTheMessageItWasReadFromOnlyWhenItCarriesADeduplicationId`, `testASkippedMessageWithADeduplicationIdStaysInTheFailureTransport`, `testARedispatchedMessageWithADeduplicationIdIsStoredOnItsTransport`, `testARedispatchedMessageThatFailsAgainGetsARetryAndAFailureCopyOfItsOwn`, `testASkipWhoseCopyIsStoredAlreadyDeletesTheOriginalAndKeepsOneCopy`, `testARedispatchWhoseCopyIsStoredAlreadyDeletesTheOriginalAndKeepsOneCopy`, `testARetryOrAFailureCopySentAgainIsDroppedAndTheSendReturns`, Behat scenarios `A message dispatched again with the same deduplication id is stored once`, `Distinct messages are all stored with the deduplicate option`, `A message routed to two deduplicating transports on one stream is stored for each`, `With deduplicate a failed message skipped by messenger:failed:retry stays in the failure transport` and `With deduplicate a failed message redispatched by messenger:failed:retry is stored on its transport`, the example `failed-messages.php`

### Losing the Connection

Unless [`reconnect`](#automatic-reconnect) is on, the transport does not reconnect in the background. From Symfony
Messenger 7.4.24 and 8.1.12 on, the Worker calls `close()` once each time it stops - at a normal stop and when an
exception ends it; nothing in Symfony called it before those releases. An operator sees the client's `info` line
`NATS connection Closed` when it runs. When the connection has been lost, the next operation dials again instead:

- A connection is lost when the NATS server restarts, when the network drops it, or when the server closes
  it because the client stopped answering its pings. A PHP process answers them only while it is inside a
  transport call, so a server with default settings drops a connection that has been idle for about 6 to 8
  minutes; a load balancer or NAT gateway may drop an idle connection sooner.
- The operation that runs into the lost connection fails. For `send()` that means the outcome is unknown:
  the server may or may not have stored the message. Once the client reports the connection closed, the
  next operation opens a new one, on a cluster possibly to another server (see
  [Using a NATS Cluster](#using-a-nats-cluster)). A consumer worker exits on the failed `get()`, unless the
  transport has a [`cooldown_strategy`](#keeping-a-workers-other-transports-running-cooldown_strategy), and its
  supervisor starts a new one; a process that sends for longer than one request (a web app in worker mode
  such as FrankenPHP or RoadRunner, a daemon, a handler that dispatches) keeps working from the next
  operation on.
- With `auto_setup`, the new connection is verified in the same call that dials it, and a dial that fails
  surfaces as the connection error itself.

A connection that was dropped while it sat idle would make the next operation the one that fails. To avoid
that, an operation that finds the connection unused for longer than `ping_after_idle` (30 seconds by
default) first checks it with one PING. If the server does not answer within `connection_timeout` (or
`request_timeout`, when that is shorter), the transport closes that connection and runs the operation on a
new one, so the first message after a quiet period goes out instead of failing. The PING costs one round
trip, and only after a quiet period. A lower value also catches a server restart between two operations
further apart than it, at the cost of that round trip more often. The same check follows an operation that
failed on the connection - a JetStream error reply does not count, since the server answered it - because
the client can keep reporting a dead connection open, and a send to a connection that silently stopped
delivering only times out. A pull from such a connection ends empty, which reads as no messages rather than
a failure, but the server never answered it: a server that is there ends every pull itself, after
`max_batch_timeout` at the latest. So the check follows such a pull too, and the pull after it runs on a new
connection. The NAK or TERM of a message whose handler failed runs the check too, even right after a pull: the
handler may have run into the server going away, and the client reads the socket only while an operation waits
for a reply, so a server that closed the connection meanwhile leaves that close unread, and an acknowledgement
written then was taken by the socket and lost (see
[A Handler Failing During the Loss](#a-handler-failing-during-the-loss)). Since client 2.28.0, which 5.8.0
requires, the client notices such a close itself before it writes, but the check still matters: with
`reconnect: false` the client would fail the NAK with `Reconnect is disabled` and end the worker, where the check
dials another server first, and a close behind data not read yet, such as a TLS server's `close_notify`, is one the
client cannot notice that way. That costs one round trip per failed message; the ACK of a handled message is not
checked. `ping_after_idle: 0` turns all of these checks off.
`keepalive()` never checks: Symfony calls it from a signal handler.

```yaml
options:
  ping_after_idle: 30   # seconds; 0 turns the check off
```

> **Tested by:** `testOperationAfterTheClientClosedDialsAgain`, `testAutoSetupVerifiesTheNewConnectionBeforeTheSameCallPublishes`, `testFailedDialAfterTheClientClosedSurfacesAsTheConnectionErrorAndIsRetried`, `testIdleConnectionIsCheckedWithAPingAndKeptWhenTheServerAnswers`, `testIdleConnectionThatDoesNotAnswerThePingIsReplacedBeforeTheOperation`, `testPingUnansweredWithinTheConnectionTimeoutReplacesTheConnection`, `testRecentlyUsedConnectionIsNotPinged`, `testPingAfterIdleZeroTurnsTheCheckOff`, `testKeepaliveNeitherPingsNorDials`, `testOperationThatFailedOnTheConnectionMakesTheNextOneCheckItFirst`, `testJetStreamReplyDoesNotMakeTheNextOperationCheckTheConnection`, `testPullTheServerDidNotAnswerMakesTheNextOperationCheckTheConnection`, `testOnlyAPullTheServerDidNotAnswerMakesTheNextOneCheckTheConnection`, `testIdleTimeCountsFromTheEndOfAnEmptyPull`, `testSettlingAFailedDeliveryChecksTheConnectionFirst`, `testPingAfterIdleZeroTurnsTheCheckBeforeSettlingAFailedDeliveryOff`, `testBuildWithInvalidPingAfterIdleThrowsException`, `testTheWorkerClosesTheTransportWhenItStopsOnTheMessengerReleasesThatDoSo`, `testTheWorkerReadingTheWholePullFirstLeavesNoMessageHandledWhenTheSecondsDecodeFails`, Behat scenarios `A message sent after the server dropped the idle connection goes out` and `Without the check the message sent after the server dropped the connection fails`

#### Keeping a Worker's Other Transports Running (`cooldown_strategy`)

A failed `get()` ends the worker, and with it the other transports that worker consumes (`messenger:consume orders
notifications`). From Symfony Messenger 8.2 on, a transport's `cooldown_strategy` keeps the worker running: when that
transport's `get()` fails, the worker logs a warning, leaves the transport alone for a while and goes on with its
others. A worker of that transport alone waits and tries again. The strategy takes only a `TransportException`, which
`get()` throws when the connection, `auto_setup` or the pull fails (#249):

```yaml
framework:
  messenger:
    transports:
      orders:
        dsn: 'nats-jetstream://nats.internal:4222/orders/orders.created'
        options:
          consumer: 'worker'
        # Symfony's own key, beside options: the transport refuses it inside them.
        cooldown_strategy:
          failure_threshold: 2  # failures in a row, failed messages count as well (Symfony's default: 5)
          delay: 10000          # ms: about 10 s, then 20 s, 40 s and at most 60 s (Symfony's default: 1000)
      notifications:
        dsn: 'doctrine://default'
```

The first `get()` after a cooldown dials again, so the worker receives from NATS once the server is back. What the
option does not do on this transport:

- **A `get()` that dials holds the whole worker.** The worker calls its transports one after another, and a refused
  dial takes about 6 seconds, whatever [`connection_timeout`](#connection-timeout) is. So cool down after few
  failures, for longer than a dial takes, and leave [`reconnect`](#automatic-reconnect) off: with it such a `get()`
  runs the client's whole attempt loop. Measured over 60 s without a server (Messenger 8.2.2, client 2.52.2), with
  `jitter: 0`, NATS named first and another transport that always has a message, which takes 100 ms to handle:

  | `failure_threshold`, `delay`, `multiplier` | Messages handled | Worker held by dials |
  |---|---|---|
  | 5, 1000, 2 (Symfony's defaults) | 120 | 48 s |
  | 1, 1000, 2 | 300 | 30 s |
  | 1, 10000, 2 | 419 | 18 s |
  | 2, 10000, 2 (as above) | 359 | 24 s |
  | 1, 10000, 2, with `reconnect: true` and `max_reconnect_attempts: 2` | 233 | 37 s |
  | 5, 1000, 2, the other transport named first | 599 | 0 s (NATS not pulled) |

  In the last row NATS is not pulled because a worker turns to a transport only when those named before it had no
  message.
- **It counts failed messages too.** Symfony's strategy cools a transport down when its messages fail as well, unless
  they fail for good (an unrecoverable failure). With `failure_threshold: 1` every such message pauses this transport:
  four waiting messages that all fail were handled at 0, 10, 30 and 70 s. Hence the 2 above: a handled message resets
  the count, so one failed message between handled ones pauses nothing, and an outage costs one dial more. To count
  failed `get()` calls only, name a service of your own (`cooldown_strategy: { service: ... }`, a
  `CooldownStrategyInterface`) whose `recordFailure()` ignores a failure that comes with an envelope.
- **It covers `get()` only.** When the server goes away while a handler runs, the acknowledgement after it fails and
  ends the worker, with the option too (see
  [A Handler Failing During the Loss](#a-handler-failing-during-the-loss)). Keep the supervisor that starts a new one.
- **A mistake that lasts cools down too.** A missing consumer without `auto_setup`, a missing permission or an
  `auto_setup` that fails no longer ends the worker. Its sign is then Symfony's warning `Fetching messages from
  transport orders failed: ...`, one for each attempt: watch for it.
- **It does not sit out an exception of the serializer.** Through FrameworkBundle, as configured above, such an
  exception makes the message one that cannot be decoded: the worker removes it and runs on, and the message is lost
  unless a failure transport keeps it. Only with a transport built without the bundle does the exception end the
  worker, and the message comes back after `ack_wait` (see
  ["What `decode()` must throw"](#creating-custom-serializers)).

> **Tested by:** `testAWorkerWithACooldownStrategyGoesOnWithItsOtherTransportAndPullsAgainAfterTheCooldown`, `testAFailedGetThrowsATransportExceptionOverTheFailure`, `testAnExceptionOfTheSerializerLeavesGetAsItWasThrown`, `testALogicExceptionFromThePullLeavesGetAsItWasThrown` (`FailedGetTest`)

### Subscription Limits

The transport holds up to two subscriptions on its connection: the reply inbox of its requests, which the first
`send()`, `ack_sync` acknowledgement, `setup()` or `getMessageCount()` on a connection subscribes, and the reply inbox
of the pull in progress. NATS caps the subscriptions a connection may hold at the smallest of the server's
`max_subscriptions`, the account's limit and the user's. With a cap of one, the server refuses the pull's inbox with
`maximum subscriptions exceeded`, and every pull after the first request on that connection fails. `get()` then
throws Symfony's `TransportException`, with the client's `SubscriptionLimitException` as its previous exception:

```text
Cannot pull from NATS stream "orders", consumer "worker": the subscription limit was exceeded. This transport requires capacity for at least two subscriptions per connection. Check server, account and user limits.
```

Like any failed `get()`, it ends a worker's run, unless the transport has a
[`cooldown_strategy`](#keeping-a-workers-other-transports-running-cooldown_strategy). Raise the limit to at least
two. The operation after the failure checks the connection first, as after any other failure on it (see
[Losing the Connection](#losing-the-connection)): the server sends the same error when an account's limit is lowered
below what the connection holds, and closes the connection right behind it.

> **Tested by:** `testAtALimitOfOneThePullFailsWithATransportExceptionNamingTheLimit`, `testAtALimitOfOneAPullWhoseRefusalTheHeartbeatReadsFailsTheSameWay`, `testAtALimitOfTwoPullsDeliverAndAcknowledge`, `testALimitErrorTheServerClosesTheConnectionBehindKeepsTheCheckBeforeTheNextOperation`, `testALimitErrorTheServerClosesTheConnectionBehindLeavesAClosedClientThatIsReplacedWithoutACheck`, `testPullRefusedAtTheSubscriptionLimitFailsWithATransportExceptionAndTheNextOperationChecksTheConnection`, `testAutoSetupRetriedPullRefusedAtTheSubscriptionLimitFailsWithATransportException`, `testPullThatFailedOnTheConnectionOtherwiseThrowsATransportExceptionWithTheClientsMessage`

### Permissions a Worker Needs

A pull is a publish to `$JS.API.CONSUMER.MSG.NEXT.<stream>.<consumer>`, with a reply inbox the worker subscribes to.
A worker's NATS user therefore needs, besides the subscribe permission for the client's reply inboxes (`_INBOX.>`, or
`<inbox_prefix>.>` with `inbox_prefix`; see [A User Limited to Its Own Inbox Prefix](#a-user-limited-to-its-own-inbox-prefix)):

- **publish to `$JS.API.CONSUMER.MSG.NEXT.<stream>.<consumer>`**, to pull;
- publish to the reply subjects of the deliveries, to acknowledge, NAK or TERM them:
  - `$JS.ACK.<stream>.<consumer>.>`, the v1 form NATS uses by default;
  - `$JS.ACK.<domain>.<account-hash>.<stream>.<consumer>.>`, the v2 form, on a server with the feature flag
    `js_ack_fc_v2` (`feature_flags { js_ack_fc_v2: true }`, NATS 2.14 and later, off by default). `<domain>` is the
    JetStream domain, `_` when none is set, and `<account-hash>` the 8 characters the server derives from the
    account's name: the third and fourth tokens of a delivery's reply subject. `$JS.ACK.*.*.<stream>.<consumer>.>`
    grants it without naming them. A user with only the v1 form receives the deliveries of such a server but cannot
    settle them: the delivery stays pending. With `ack_sync` the acknowledgement fails with the client's
    `PermissionViolationException`; without it `ack()` returns as if it had worked;
- publish to `<topic>`, for the copies Symfony's retries publish with `retry_via: copy` (the default), and with
  `scheduled_messages` to `<topic>.delayed.>`, where a retry with a delay goes. `retry_via: nak` needs the same for
  the retries it still publishes as a copy (see [Retrying through a NAK](#retrying-through-a-nak-retry_via-nak)).
  Without it, the retry's publish after the handler's failure fails with `PermissionViolationException` on that
  subject;
- publish to `$JS.API.CONSUMER.INFO.<stream>.<consumer>`, for `messenger:stats`, the diagnosis of a pull's 503 and the
  consumer's `max_deliver` with `retry_via: nak`;
- with `scheduled_messages`, publish to `$JS.API.INFO`, for the JetStream API level that tells whether the JetStream
  has message schedules. The setup and the first delayed send on a connection ask for it, a worker's retries with a
  delay among them. Without it, the client logs an error line for the refusal once per connection, and the release
  of the server the worker is connected to decides instead, as up to 5.12.2 (see
  [Delayed / Scheduled Messages](#delayed--scheduled-messages));
- with `stream_metadata`, on a connected server before 2.10 only (a leaf node in front of a newer hub), publish to
  `$JS.API.INFO` as well: the setup asks for the level there before it refuses the option. Without it the setup is
  refused, as it was up to 5.15.0 (see [Stream Metadata](#stream-metadata));
- with `scheduled_messages`, publish to `$JS.API.STREAM.INFO.<stream>`, and on a stream with interest retention to
  `$JS.API.CONSUMER.LIST.<stream>`, for the check that the stream keeps the delayed messages (see
  [Delayed / Scheduled Messages](#delayed--scheduled-messages)). A worker makes it before its first pull, in the setup
  when `auto_setup` is on (next item). Without `auto_setup`, either read refused costs an error line from the client
  and a warning that the stream could not be checked, once per worker process, and the pulls follow;
- with `auto_setup`, what `messenger:setup-transports` needs: the stream and consumer management API under
  `$JS.API.STREAM.` and `$JS.API.CONSUMER.`. With `scheduled_messages` too, the setup makes the same check before it
  writes the stream, and `$JS.API.STREAM.INFO.<stream>` is then required: refused, it fails the setup, and with it the
  `get()` or `send()` that ran it, before the first pull or publish (`Failed to setup NATS stream '<stream>': ...`, the
  client's `PermissionViolationException` as the previous exception). A refused `$JS.API.CONSUMER.LIST.<stream>` is
  let through with the warning there too, and the pulls follow.

Symfony's `messenger:show` and `messenger:failed:*` commands read a transport's messages by their stream sequence, and
`messenger:failed:retry` and `messenger:failed:remove` delete them: the process that runs them needs, besides the
consumer info above, `$JS.API.STREAM.MSG.GET.<stream>` and `$JS.API.STREAM.MSG.DELETE.<stream>` (see
[Inspecting, Retrying and Removing Messages](#inspecting-retrying-and-removing-messages)).

With `jetstream_domain` or `jetstream_api_prefix` set, every `$JS.API.` subject above goes out under
`$JS.<domain>.API.` or under the prefix instead: with `jetstream_domain: hub`, a pull publishes to
`$JS.hub.API.CONSUMER.MSG.NEXT.<stream>.<consumer>`, not `$JS.API.CONSUMER.MSG.NEXT.<stream>.<consumer>`. The server
checks the subject the transport publishes to, so a grant of the `$JS.API.` form allows none of these calls: grant
the subject the transport actually uses. The acknowledgement subjects (`$JS.ACK.`), `<topic>` and the reply inboxes
(`_INBOX.>`, or `<inbox_prefix>.>` with `inbox_prefix`) keep their own names either way. The same applies to every
other `$JS.API.` subject named elsewhere in this README. See
[JetStream Domains and Leaf Nodes](#jetstream-domains-and-leaf-nodes) for the grants this makes on a leaf node and
through an account import.

When the failure transport is a NATS transport too, the worker's process sends the messages Symfony gives up on
through it, with the credentials of that transport's DSN. They need both of these:

- **publish to the failure transport's topic**, for the copy;
- **subscribe to the client's reply inboxes (`_INBOX.>`, or `<inbox_prefix>.>` with the failure transport's own
  `inbox_prefix`)**, where JetStream's acknowledgement of that publish arrives. The failure transport is a transport
  of its own, with its own client and options: the worker's `inbox_prefix` does not reach it.

Without the second, the send fails, and the worker stops before it settles the original, which stays pending. Which
exception reaches the worker depends on `auto_setup` on the failure transport:

- without it (the default), the client's `IDCT\NATS\Exception\ConnectionException`, as the publish threw it
  (`request/reply is unavailable on this connection: the shared reply-inbox subscription "_INBOX.<inbox>.*" was
  rejected by the server (permissions violation). ...`);
- with it, a plain `\RuntimeException` from the failure transport's setup, which its first `send()` runs and whose
  first request fails the same way before anything is published (`Failed to setup NATS stream '<stream>':
  request/reply is unavailable ...`), with that `ConnectionException` as its `getPrevious()`.

Both are `\RuntimeException`s (the client's `ConnectionException` extends its `NatsException`, a `\RuntimeException`).
A `catch (ConnectionException $e)` takes only the first: to take both, catch `\RuntimeException` and check the
exception or its `getPrevious()` for a `ConnectionException`.

Without `auto_setup`, JetStream may already have stored the copy when the send fails, and redelivery can then produce
another copy. Measured on nats-server 2.15.2, after two worker runs: two copies by default; one with
`deduplicate: true` on the transport in the process that published the original, whose send gives the message the id
the copy keeps, so that JetStream drops the copy sent again within the failure stream's duplicate window (see
[Duplicate Protection](#duplicate-protection)); two again with `deduplicate: true` only in the worker's configuration
of that transport, since the message then carries no id; none with `auto_setup` on the failure transport, whose setup
failed before the first copy. With `auto_setup` the failure transport's credentials need what its setup needs as
well.

> **Tested by:** Behat scenario `A failure transport whose own user may publish to its topic and receive its replies takes one copy and the original is settled` (`nats_term.feature`), `testWithoutAutoSetupAFailureCopyWhoseReplyInboxIsRefusedThrowsTheClientsConnectionException`, `testWithAutoSetupTheFirstFailureCopyWhoseReplyInboxIsRefusedThrowsTheSetupsRuntimeException`, `testAStreamThatCannotBeReadIsLetThroughWithOneWarning`, `testWithAutoSetupAStreamThatCannotBeReadFailsTheSetupBeforeThePull`, `testWithAutoSetupTheFirstSendFailsTheSetupOnAStreamThatCannotBeRead`, `testWithAutoSetupAConsumerListThatCannotBeReadIsLetThroughWithOneWarning`

The server refuses a pull the user may not publish with `-ERR 'Permissions Violation for Publish to "..."'` and keeps
the connection open. Client 2.36.1 and later fail such a pull as soon as they read the refusal, with their
`PermissionViolationException`, and `get()` throws Symfony's `TransportException` with it as the previous exception,
naming the subject to grant:

```text
Cannot pull from NATS stream "orders", consumer "worker". Grant the worker permission to publish to "$JS.API.CONSUMER.MSG.NEXT.orders.worker".
```

Like any failed `get()`, it ends a worker's run, so `messenger:consume` exits nonzero and a supervisor or health check
sees it, unless the transport has a [`cooldown_strategy`](#keeping-a-workers-other-transports-running-cooldown_strategy):
the worker then logs a warning at each attempt instead. Before, each refused pull waited `max_batch_timeout` plus a
second and ended as an empty one: the worker ran on, reported nothing, and the messages waited for ever (#130). The
refusal is no failure of the connection: the server answered and keeps it open, so a refused pull leaves the next
operation subject to the usual `ping_after_idle` check, counted from the refused pull. With `auto_setup` the pull
retried after re-provisioning gets the same treatment.

What client 2.36.1 does not fail (its release notes):

- **A pull that has received a message.** The message shows that the pull's own publish got through, so the client
  takes a refusal of its subject for the answer to another publish, and the pull goes on to its usual end: its batch,
  its expiry (`max_batch_timeout`) or a terminal status. `get()` returns what that pull received, and the worker's next
  pull is the one that fails. A heartbeat does not count as a message.
- **A refusal whose subject the client cannot match to the pull's**: a subject the account maps to another one, or a
  stream or consumer name the server writes with `\u` escapes (ideaconnect/php-nats-jetstream-client#259). Such a
  pull ends as an empty one once it expires, and the worker idles as before 2.36.1.

> **Tested by:** `testPullRefusedForLackOfPermissionFailsWithATransportExceptionAndLeavesTheUsualIdleCheck`, `testAutoSetupPullRefusedForLackOfPermissionFailsWithATransportException`, Behat scenario `A worker whose user may not pull stops with the permission it needs`, the example `refused-pull.php`

#### A User Limited to Its Own Inbox Prefix

A grant of `_INBOX.>` lets a user subscribe to the replies of every client of the account that keeps the default
prefix: their request replies and, with JetStream, the messages their pulls receive. NATS deployments that keep users
apart give each one an inbox prefix of its own and grant only that. `inbox_prefix` (#195) sets the prefix of every inbox
the transport's client subscribes to:

- the request inbox, `<prefix>.<id>.*`, where the replies of `setup()`, the acknowledgement of `send()`, the message
  count and an `ack_sync` acknowledgement arrive;
- the pull inbox, `<prefix>.JS.FETCH.<id>`, one per pull, where the pulled messages arrive. It follows the prefix from
  client 2.39.1, the lowest release the transport allows; before it, it stayed under `_INBOX`.

```yaml
framework:
  messenger:
    transports:
      orders:
        dsn: 'nats-jetstream://worker-a:%env(NATS_PASSWORD)%@nats.internal:4222/orders/orders.created'
        options:
          inbox_prefix: 'worker-a'
```

```text
# The worker's user: publish as listed above, subscribe only under its own prefix.
{ user: worker-a, password: "...", permissions: { publish: [...], subscribe: ["worker-a.>"] } }
```

- **One grant covers both inboxes: `<prefix>.>`.** A grant of `<prefix>.*.*` covers only the request inbox, since the
  pull inbox has three tokens after the prefix and the request inbox's replies two.
- **A prefix is a subject of non-empty tokens** without whitespace, control characters, `*` or `>`, such as `worker-a`
  or `acc.w1`. An empty or blank value, a leading, trailing or double dot and a wildcard are refused when the transport
  is built; the client would refuse them only at the first request of each connection.
- **Give each user a prefix of its own.** Every user granted `<prefix>.>` can subscribe to the replies under it, the
  pulled messages included.
- **A NATS failure transport** has its own client and options: give it its own `inbox_prefix` when its user is limited
  the same way.

Without `inbox_prefix`, such a user cannot use the transport. Measured with client 2.42.0 on nats-server 2.15.3, as a
user whose only subscribe grant is its own prefix:

- `send()` fails with the client's `IDCT\NATS\Exception\ConnectionException`, `request/reply is unavailable on this
  connection: the shared reply-inbox subscription "_INBOX.<inbox>.*" was rejected by the server (permissions
  violation). Grant the account subscribe permission for the reply-inbox wildcard "_INBOX.>" to use
  request()/requestMany().`, and `setup()` with a `\RuntimeException`, `Failed to setup NATS stream '<stream>': `
  followed by the same message, that `ConnectionException` as its previous exception;
- each `get()` fails with Symfony's `TransportException`, a `ConnectionException` of the client's as its previous
  exception and with the same message, `JetStream pull fetch failed: the server rejected its reply-inbox
  subscription "_INBOX.JS.FETCH.<id>": 'Permissions Violation for Subscription to "_INBOX.JS.FETCH.<id>"'`;
- `messenger:stats` shows 0, as the count reads as 0 on any error.

> **Tested by:** `testTheBuilderHandsThePrefixToTheClient`, `testTheBuilderTrimsThePrefix`, `testTheBuilderRefusesAPrefixThatIsNotASubjectOfNonEmptyTokens`, `testEveryInboxOfTheTransportIsUnderThePrefix`, the Behat feature `nats_inbox_prefix.feature`, the example `inbox-prefix.php`

### Automatic Reconnect

Who recovers a lost connection is a choice between two modes.

**`reconnect: false` (the default): Symfony owns recovery.** The NATS client runs with reconnect off. The
operation that runs into the lost connection fails at once, the next one dials again, a consumer worker exits
on the failed `get()`, unless the transport has a
[`cooldown_strategy`](#keeping-a-workers-other-transports-running-cooldown_strategy), and its supervisor starts a new
one, and Symfony's retries and failure transport take care of the message. See
[Losing the Connection](#losing-the-connection); nothing below applies.

**`reconnect: true`: the client owns recovery.** The NATS client re-dials in the background as soon as it
notices the loss, with exponential backoff (100 ms doubling up to 10 s, with jitter) and up to
`max_reconnect_attempts` times per recovery (the client's default is 10), replays its subscriptions and flushes
the frames it buffered meanwhile. The transport steps back from recovering the connection itself:

```yaml
options:
  reconnect: true             # the client recovers a lost connection (default: false)
  max_reconnect_attempts: 20  # attempts per recovery (default: null = the client's default of 10)
```

In a DSN: `?reconnect=true&max_reconnect_attempts=20`.

- A client in the middle of its recovery is left alone: no PING, no dial of the transport's own. The
  operation waits for the recovery within its own budget: a request (`send()`, an `ack_sync` ACK, `setup()`,
  `getMessageCount()`) within `request_timeout`, a pull within `max_batch_timeout` plus one second, after
  which it ends empty. The budget is per request, not per method: `setup()` makes three or more requests, a
  publish retries a missing responder three times on its own, and the first dial of a process is not bounded
  by it at all.
- The PING check of [Losing the Connection](#losing-the-connection) still runs, and when the PING fails, what
  the client made of the connection decides. A client that is recovering, or that already recovered (its
  reconnect count moved, so the PONG belonged to the lost connection), keeps its connection. A client that
  still reports the same connection open is replaced, as without the option: nothing in the client recovers
  a connection it does not know to be lost before its heartbeat has gone unanswered three times, about 90 s at
  the client's defaults, and the heartbeat only runs while an operation holds the event loop. A client that
  gave up is Closed and dialled again. A PHP process runs the event loop only inside a transport call, so the
  client notices a lost connection when an operation writes to it or when this check runs: a `ping_after_idle`
  shorter than the quiet periods between operations makes the first operation after one check first and go out
  on the recovered connection, where without the check it writes into the dead socket, waits `request_timeout`
  and fails, and only the next operation goes out. A connection the server closed is the exception since client
  2.28.0: the client sees that close before it writes, and the operation goes out on the recovered connection
  without the check; a connection that went silent, or a close behind data not read yet (a TLS server's
  `close_notify`), it still cannot see.
- With `auto_setup`, provisioning is verified again once the client reconnected, because the stream may have
  gone with the server (a memory stream over a restart, a failover to a server without it). A send begun while
  the client was recovering can still land on a server without the stream; when its publish fails with the
  client's 503 "No JetStream responder", `setup()` runs once and the same frame is published once more, then a
  second failure propagates. Nothing answered the first publish, so the second cannot duplicate it.
- When the recovery gives up, the client is Closed and the acknowledgements it buffered during the outage are
  discarded; the messages come back after `ack_wait`, counting one delivery against `max_deliver`. The client
  reports the discard at error level through the logger the bundle gives it (`Reconnect exhausted: N bytes of
  buffered publishes were discarded`, under Monolog's `messenger` channel). The next operation dials again,
  and with the option on that dial runs the client's attempt loop inside the operation. Exhaustion surfaces
  as the client's `ConnectionException` ("Reconnect attempts exhausted"), from `get()` as the previous exception
  of a `TransportException` with that message, rather than being flattened into an empty queue, so a worker
  without a `cooldown_strategy` ends and its supervisor restarts it. The same loop runs for a failed first dial, so
  `messenger:setup-transports` against a server that is down fails only after it.
- What a worker gets: it polls through an outage shorter than one recovery cycle without exiting, every pull
  ending empty after `max_batch_timeout` plus a second. On a server released before nats-server 2.14.10 and 2.15.3,
  that includes the last moments of a graceful stop, which on NATS 2.15 leave the connection open while the server
  stops each durable consumer on a file stream, in about 10 ms each, and lame duck mode (`nats-server --signal ldm`,
  SIGUSR2), in which such a server stops JetStream at once and keeps the connections for its grace period
  (`lame_duck_grace_period`, 10 s by default) before it closes them and exits: a pull written then gets 503, the same
  status a missing consumer gives. nats-server 2.14.10 and 2.15.3 close the client connections before they stop
  JetStream, and keep JetStream running in lame duck mode until they close the connections, so a worker on them sees
  its connection close, or goes on pulling through the grace period, and gets no 503 from the stop. After a 503 the
  client asks for the consumer. The server going away leaves that question unanswered, and closes the connection
  or announces lame duck mode, and the pull is an empty batch; a server that stays answers it, and the 503 keeps its
  reading as a missing consumer unless the answer is the consumer itself, which is an empty batch as well: a question
  asked while the consumer's leader changes in a cluster goes unanswered, so after `request_timeout` without an answer
  the transport asks once more (#201; see [Note on a server that stops](#provisioning-the-stream--consumer)). Up to 5.8.0 that pull
  ended the worker, with `JetStream pull request ended with status 503` or, with `auto_setup`, `Failed to setup NATS
  stream` (#106). Under a supervisor the worker starts again. `max_reconnect_attempts` sizes the cycle in attempts,
  not in seconds: the client's default of 10 gives about 109 s against a server that refuses connections,
  where a refused dial costs about 6 s. An `ack_sync` acknowledgement that runs into the outage still fails
  after `request_timeout`, which ends the worker's run as any exception from `ack()` does: synchronous
  acknowledgement keeps its meaning. The retry copy Symfony sends when a handler fails in the default
  `retry_handler: symfony` is a publish: one sent after the server closed the connection goes out on the recovered
  connection (client 2.28.0), but one the server took and could not answer before it went away fails after
  `request_timeout` and ends the run, unless `resend_on_reconnect` sends it again (below; see also
  [A Handler Failing During the Loss](#a-handler-failing-during-the-loss)).
- An ACK, NAK or TERM written during a recovery is buffered by the client, and `ack()` or `reject()` returns at
  once. That holds too when its own write is the first to notice the lost connection while the client still
  reports it open: the write starts the recovery, and the frame goes out on the connection the recovery makes.
  Before client 2.27.1, which the transport requires since 5.7.1, such a write ran the recovery inline, so one
  `ack()` or `reject()` could wait for a whole attempt loop
  ([client issue #244](https://github.com/ideaconnect/php-nats-jetstream-client/issues/244)). Since client 2.28.0,
  which 5.8.0 requires, the same holds for an acknowledgement written after the server closed the connection while
  nothing read it, which the socket used to take and lose. `keepalive()` only
  queues its frame, as it must inside a signal handler, and never waits, PINGs or dials.
- A server that stops gracefully ends every pull in flight with `409 Server Shutdown`, and a consumer whose
  leader moved ends them with `409 Leadership Change`. Both are empty batches, in either mode, and no longer
  read as a missing consumer; after a shutdown the next operation checks the connection first.

Measured on nats-server 2.14.2 with client 2.27.0 and PHP 8.5, `request_timeout` 10, `connection_timeout` 1,
`max_batch_timeout` 1, `auto_setup` with a memory stream, the server stopped with `docker stop` for about 53 s
and the same transport object throughout. A refused dial on localhost costs about 6 s:

| Operation while the server is down | `max_reconnect_attempts` 10 (the client's default) | `max_reconnect_attempts` 2 |
|---|---|---|
| `send()` in flight at the stop | 10.0 s, `TimeoutException` | 10.0 s, `TimeoutException` |
| next `send()` | 10.0 s, `TimeoutException` (the client is still recovering) | 2.4 s, `Reconnect attempts exhausted` (the recovery gave up inside the wait) |
| `get()` | 2.0 s, empty | 18.4 s, `Reconnect attempts exhausted` |
| plain `ack()` | 0.00 s, buffered | 18.4 s, `Reconnect attempts exhausted` |
| `getMessageCount()` | 20.0 s (two requests), 0 | 18.4 s, 0 |
| `send()` after those | 10.0 s, `TimeoutException` | 18.4 s, `Reconnect attempts exhausted` |
| first `send()` once the server is back | 2.8 s, stored; the memory stream recreated | 0.13 s, stored; the memory stream recreated |

With 10 attempts the recovery cycle outlasted the outage, so every operation waited within its own budget
and none dialled; once the server was back, the first send waited for the client's next attempt, at the 10 s
cap of the backoff by then. With 2 attempts the client gave up about 12 s into the outage, and from then on
every operation dialled inline, one dial and two attempts, and failed with the client's exception. Before
this mode existed in the transport, the option as first proposed ran the whole attempt loop inside every
operation during an outage, 109 s each at the defaults. The figures are measurements, not bounds: the option
bounds attempts per recovery, not time, and a process can run any number of recovery cycles over its life.

**When to enable:** long-running workers where a restart is expensive, against a NATS cluster whose nodes
restart or fail over (see [Losing a Server](#losing-a-server)). Not for web requests that dispatch: a
request handler stalls for a whole attempt loop when it runs into an outage once the client gave up. Leave
it off to rely on the process supervisor and Symfony's retries, and to have `messenger:setup-transports`
fail fast when NATS is unreachable.

**A send in flight when its server goes away (`resend_on_reconnect`).** A `send()` whose server took the message
and went away before it answered, as a stream's leader that stops, waits out `request_timeout` on the recovered
connection and fails with `TimeoutException`, its outcome unknown: the server that took it can no longer answer.
With `resend_on_reconnect: true` the client writes the same publish once more on the
recovered connection, within the same `request_timeout`, when it carries a `Nats-Msg-Id`, which `deduplicate: true`
or a `DeduplicationIdStamp` gives it (see [Duplicate Protection](#duplicate-protection)). JetStream drops it when
the first copy was stored and answers it either way, so the send succeeds; Symfony's retry copy is covered the same
way. Only a replaced connection triggers it, never a slow answer, at most once per publish, and a publish without
an id is never sent again (client 2.28.0,
[client issue #249](https://github.com/ideaconnect/php-nats-jetstream-client/issues/249)).

```yaml
options:
  reconnect: true             # required with resend_on_reconnect
  deduplicate: true           # or a DeduplicationIdStamp of your own on each message
  resend_on_reconnect: true   # default: false
```

In a DSN: `?reconnect=true&deduplicate=true&resend_on_reconnect=true`. It is off by default because of two limits,
the client's: the stream's duplicate window has to be longer than `request_timeout` (the 2-minute default is; the
transport refuses a `stream_duplicate_window` that is not, but cannot check the window of a stream it does not
configure), and on a NATS 2.10 cluster a new stream leader can take the publish before it has applied what the old
leader replicated, so a copy may be stored twice there.

> **Tested by:** `testBuildTurnsClientReconnectAndPedanticModeOff`, `testBuildWithReconnectOptionsPropagatesToNatsOptions`, `testBuildWithReconnectFromDsnQueryString`, `testBuildKeepsTheClientReconnectAttemptDefaultWhenOnlyReconnectIsEnabled`, `testBuildWithInvalidMaxReconnectAttemptsThrowsException`, `testResendOnReconnectIsOffByDefault`, `testBuildWithResendOnReconnectPropagatesToNatsOptions`, `testBuildWithResendOnReconnectWithoutReconnectThrowsException`, `testBuildWithResendOnReconnectAndADuplicateWindowNotLongerThanTheRequestTimeoutThrowsException`, `testBuildWithResendOnReconnectAcceptsALongerOrAnUnsetDuplicateWindow`, `testASendWhoseServerWentDownBeforeItAnsweredIsWrittenAgainOnlyWithResendOnReconnectAndAMessageId`, `testBuildPassesTheLoggerToTheClientAndNoneByDefault`, `testReconnectModeLeavesAClientInTheMiddleOfItsRecoveryAlone`, `testReconnectModeReadsAFailedPingAgainstTheClientsRecovery`, `testReconnectModeTakesARecoveredConnectionAsChecked`, `testWithoutReconnectAFailedPingReplacesTheConnectionAndTheReconnectCountIsNeverRead`, `testReconnectModeVerifiesProvisioningAgainAfterTheClientReconnected`, `testReconnectModeReprovisionsOnceWhenTheFirstPublishAfterTheReconnectFindsNoResponder`, `testReconnectModeDoesNotRetryAPublishOutsideTheNoResponderCase`, `testAPullTheServerEndedForItsShutdownIsEmptyAndTheNextOperationChecksTheConnection`, `testAPullEndedByALeadershipChangeIsEmptyAndTheNextOneDoesNotCheckTheConnection`, `testA409ReportingAConfigurationErrorStaysVisible`, `theBundleHandsTheApplicationsLoggerToTheFactory`, `testAnAcknowledgementWhoseWriteFindsTheConnectionLostReturnsAtOnceAndTheRecoverySendsIt`, the real-client tests in `tests/unit/ReconnectModeTest.php`, and the Behat scenarios `A worker keeps consuming across a server restart` and `A message sent after a server restart goes out on the reconnected connection and the memory stream is recreated`; the examples `reconnect.php` and `cluster-failover.php` (a failover in a three-server cluster)

## Stream Configuration

### Retention Policies

Control how long messages are kept in the stream:

```yaml
options:
  # By age (24 hours)
  stream_max_age: 86400

  # By total size (1GB)
  stream_max_bytes: 1073741824

  # By total message count across the entire stream (NATS: max_msgs)
  stream_max_messages: 1000000

  # By message count per individual subject (NATS: max_msgs_per_subject)
  stream_max_messages_per_subject: 1000

  # Unlimited (default)
  stream_max_age: 0
  stream_max_bytes: null
  stream_max_messages: null
  stream_max_messages_per_subject: null
```

> **Tested by:** `testReadmeStreamRetentionExamplesAreAccepted` - all retention options above are verified. Behat scenarios `nats_stream_limits.feature`.

> **Note:** `stream_max_messages` limits the total number of messages stored in the stream (maps to NATS `max_msgs`), while `stream_max_messages_per_subject` limits messages retained per individual subject (maps to NATS `max_msgs_per_subject`). The per-subject limit is especially useful with [multi-subject streams](#multi-subject-streams) to prevent one high-volume subject from dominating retention.

### High Availability

```yaml
options:
  # Single replica (no redundancy)
  stream_replicas: 1

  # 3 replicas (recommended for production)
  stream_replicas: 3
```

More than one replica needs a JetStream cluster: a standalone server refuses to create such a stream. Left
unset, `stream_replicas` gives a new stream one replica and leaves the count of an existing stream alone, so
a stream scaled up in NATS is not scaled back down by the next `setup()`. See
[Using a NATS Cluster](#using-a-nats-cluster).

When `setup()` changes the replica count of an existing stream, NATS moves the stream's durable consumer to the
stream's new set of servers after it has answered the update. A consumer whose leader was on a server the stream
left has no leader for a moment, and the server answers a request for it with err_code 10008, "JetStream system
temporarily unavailable" (measured on nats-server 2.10 going from 2 replicas to 1). In the same moment a request
can also be told that the stream is not found (err_code 10059), or get no answer at all. `setup()` asks for the
consumer again on either code, every 100 ms for up to 5 seconds, and once more after a request that got no
answer within `request_timeout`, so `messenger:setup-transports` does not fail on that moment. A cluster that
stays unavailable longer, a stream that really is gone, and a second request without an answer still fail the
setup with the server's message.

> **Tested by:** `testReadmeStreamRetentionExamplesAreAccepted` (replicas 1 and 3), `testSetupPassesConfiguredStreamOptions`, `testSetupPreservesExistingReplicaCountWhenStreamReplicasNotConfigured`, `testSetupOverridesExistingReplicaCountWhenStreamReplicasExplicitlyConfigured`, `testSetupAsksForTheConsumerAgainWhileTheClusterIsTemporarilyUnavailable`, `testSetupCreatesTheConsumerAgainWhileTheClusterIsTemporarilyUnavailable`, `testSetupWaitsBeforeAskingTheTemporarilyUnavailableClusterAgain`, `testSetupGivesUpOnATemporarilyUnavailableClusterAfterFiveSeconds`, `testSetupDoesNotAskForTheConsumerAgainAfterAnotherJetStreamError`, `testSetupAsksForTheConsumerAgainWhileTheMovedStreamIsReportedAsNotFound`, `testSetupCreatesTheConsumerAgainWhileTheMovedStreamIsReportedAsNotFound`, `testSetupGivesUpOnAStreamStillReportedAsNotFoundAfterFiveSeconds`, `testSetupReadsAMissingConsumerAsNoConsumerWithoutAskingAgain`, `testSetupAsksForTheConsumerOnceMoreAfterARequestTheClusterDidNotAnswer`, `testSetupCreatesTheConsumerOnceMoreAfterARequestTheClusterDidNotAnswer`, `testSetupGivesUpOnASecondConsumerRequestTheClusterDidNotAnswer`, `testEachConsumerRequestGetsItsOwnSecondTryAfterAnUnansweredOne`, `testSetupGivesUpOnATemporarilyUnavailableClusterAfterAnUnansweredRequestPastFiveSeconds`, the example `stream-placement.php` (from 2 replicas to 1 on the test cluster)

### Stream Placement

In a JetStream cluster you can pin a stream to a named cluster and/or to the servers that carry specific
tags (`server_tags` in the NATS server configuration). A stream is only placed on servers carrying
**all** of the listed tags:

```yaml
options:
  # Only on servers tagged both "ssd" and "eu-west"
  stream_placement_tags: ['ssd', 'eu-west']

  # In the "east" cluster of a super-cluster
  stream_placement_cluster: 'east'

  # Both at once
  stream_placement_cluster: 'east'
  stream_placement_tags: ['ssd']
```

In a DSN the tags are a comma-separated list: `?stream_placement_tags=ssd,eu-west`.

> **Tested by:** `testBuildAcceptsStreamPlacementOptions`, `testBuildSplitsCommaSeparatedStreamPlacementTags`, `testBuildParsesStreamPlacementFromDsnQueryString`, `testSetupPassesStreamPlacementOnCreate`, `testSetupUpdateAppliesConfiguredStreamPlacementToAnExistingStream`, `testSetupUpdatePreservesServerStreamPlacementWhenNotConfigured`, `testSetupUpdateMergesConfiguredPlacementIntoTheLivePlacement`, `testSetupExplainsHowToStageAMoveAndScaleRejection`, `testAutoSetupRepeatsARejectedMoveAndScaleUpdateOnEverySend`, Behat scenarios in `nats_stream_placement.feature`, and the example `stream-placement.php` on a three-server cluster

- Both options default to `null`, which leaves the stream's placement untouched: a new stream gets the
  server's default placement and an existing stream keeps whatever placement it already has. This
  matters because a JetStream update that omits `placement` clears it, so the transport echoes the live
  value back whenever the options are unset.
- On an existing stream each option replaces its own field of the live placement and nothing else:
  `stream_placement_tags` replaces the tag list and keeps a cluster pin set in NATS, and
  `stream_placement_cluster` replaces the cluster and keeps the live tags. Neither option can clear the
  other field, so to remove a placement, or one half of it, change it in NATS directly.
- nats-server compares the stored placement with the new one field by field and treats any difference as
  a request to place the replicas again, even when the servers they are on already satisfy the new
  constraints, and even when only the order of the tags changed. The transport therefore keeps the live
  tag list as the server stores it whenever the configured tags name the same set, and compares the tags
  exactly: `SSD` and `ssd` match the same servers, but the server's `unique_tag` bypass (below) is
  case-sensitive, so a tag that differs only in case is sent as a change. The server accepts a new
  placement at once and `setup()` returns; the replica migration runs in the background (`nats stream
  info` shows the replicas as not current until it finishes).
- In a super-cluster a placement that names tags but no cluster is resolved in the cluster the client
  running `setup()` is connected to, then in the clusters that one lists as alternates, on create and on
  a move alike. A tags-only change can therefore relocate the stream to another cluster. Set
  `stream_placement_cluster` to keep the stream where it is: the transport does not fill the cluster in
  from the live stream, because a pin it made up would show in `nats stream info` as configuration nobody
  asked for, and the options could never clear it again.
- NATS refuses to change the placement and `stream_replicas` in the same update (err_code 10123), and
  `setup()` fails with the server's message and the staging steps. Stage the two changes: run
  `messenger:setup-transports` with only one of them (for example the placement options as they were and
  the new `stream_replicas`), wait until `nats stream info` shows every replica as current, then run it
  again with the other change. Running the same combined configuration twice is not staging. With
  `auto_setup: true` the transport runs `setup()` before the first `send()` or `get()` of a process, so
  every one of them repeats the rejected update and fails until the configuration is staged; nothing is
  published or consumed meanwhile. The transport does not split the update itself, because a `setup()`
  that applied one half and returned would count as done and the other half would never be applied.
- **Exclusion tags and the `unique_tag` bypass (NATS 2.12+).** A tag prefixed with `!` excludes the
  servers that carry it, for example `!disk:hdd`. The server strips the `!` before it looks at the
  cluster's `unique_tag` setting, and any placement tag that starts with that configured prefix switches
  the uniqueness constraint **off** for the stream (nats-server's own comment: "disable uniqueness check
  if explicitly listed in tags"). So with `unique_tag: "zone:"`, the tag `!zone:ignore` excludes nobody
  and only lifts the requirement that replicas sit in distinct zones, which lets a 3-replica stream be
  created on a cluster with fewer than 3 zones. A positive tag that every server carries and that starts
  with the prefix, such as `zone:any` added to each server's `server_tags`, has the same effect on any
  server version. On 2.11 and older the `!` is not stripped, so `!zone:ignore` is a mandatory tag nothing
  matches and creation fails with `tags not matched`.
- On a clustered server, tags that no server carries make stream creation fail with a JetStream error such
  as `no suitable peers for placement`. A standalone (non-clustered) server accepts and stores any
  placement without acting on it.

Taking an existing single-replica stream to three replicas on `ssd` servers, in two stages:

```yaml
# Stage 1: the replica count alone. The placement options stay as they were (here unset, so the live
# placement is echoed back). Run messenger:setup-transports, then wait until `nats stream info` shows
# every replica as current.
options:
  stream_replicas: 3
```

```yaml
# Stage 2: the placement. Run messenger:setup-transports again.
options:
  stream_replicas: 3
  stream_placement_tags: ['ssd']
```

### Stream Metadata

A JetStream stream has a `metadata` map of names to strings (NATS 2.10 and later), for labels such as the team
that owns it or the group a tool selects streams by. `stream_metadata` sets entries in it:

```yaml
options:
  stream_metadata:
    group: 'odds'
    team: 'core'
```

In a DSN each entry is `stream_metadata[name]=value`:

```yaml
dsn: 'nats-jetstream://localhost:4222/my-stream/my-topic?stream_metadata[group]=odds&stream_metadata[team]=core'
```

- It defaults to `null`, which leaves the stream's metadata untouched: a new stream gets none, and an existing
  stream keeps what it has. A JetStream update that omits `metadata` clears it, so the transport sends the live
  map back whenever the option is unset, as it always did.
- **A `stream_metadata` in the transport's `options` replaces the DSN's map as a whole**, as any option set in
  both places does: with `?stream_metadata[group]=odds` in the DSN and `stream_metadata: { team: core }` in the
  options, only `team` is set, and `group` is not. Keep the entries in one place.
- A name you configure is trimmed: `' group '` sets `group`. The names already on the stream are left as they
  are, space and all, so an entry another tool named `' group '` stays next to yours.
- **On an existing stream each entry you name is set in the live map and nothing else changes**, as each
  placement option changes only its own field of the live placement:
  - a name the stream has gets your value;
  - a name it does not have is added;
  - every other entry stays, such as one an operator's tooling wrote with `nats stream edit --metadata`.
- **A null value removes an entry:**

  ```yaml
  options:
    stream_metadata:
      group: 'odds'
      team: ~      # removed from the stream, whoever wrote it
  ```

  A name the stream does not have is no change, and a new stream is created without it. Taking a name out of
  the configuration removes nothing: the entry stays on the stream until it is given null. An empty map is
  refused for that reason. This is where metadata differs from the placement options, which cannot clear a
  field: an entry is a label, and removing one moves nothing, while clearing a placement field lets the server
  move the stream's replicas.
- **A DSN cannot remove an entry.** It has no null: `stream_metadata[team]=` is the empty string, which is a
  value NATS accepts and the transport sets. Put the map in the transport's `options` to remove one.
- **Names starting with `_nats.` are NATS's own** and are refused, to set and to remove. From 2.11 on the
  server writes `_nats.ver`, `_nats.level` and `_nats.req.level` there; the transport sends them back as they
  came, and the server sets them again itself.
- A name must not be empty, and a value is a string (an integer is written as one) or null. The names and
  values to set may take 128 KiB together at most, the server's limit for the whole map. Anything else is
  refused when the transport is built, rather than quietly left out.
- **A map whose names are exactly `0`, `1`, ... in that order is refused too**, such as `{ 0: ~ }` or
  `stream_metadata[0]=a`: PHP holds such a map as a list and cannot tell it from one. Other names that are
  decimal integers are fine (`{ 1: ~ }`, `stream_metadata[7]=a`), and so are `0` and `1` next to another name.
  The entries of an existing stream are sent back as they are, whatever their names.
- **NATS before 2.10 has no stream metadata** and drops the field without a word. `messenger:setup-transports`,
  and with `auto_setup` the first send or get, fail there with `The 'stream_metadata' option requires NATS Server
  >= 2.10, ...` instead of leaving a stream without the entries. On a leaf node with `jetstream_domain` the hub's
  JetStream holds the stream, and its release can differ from the leaf node's (#204):
  - The release of the server the transport is connected to is read first. 2.10 or later, and a version the
    transport cannot read, go on without another request.
  - Before 2.10 the transport asks for the JetStream API level of the JetStream it uses, as `scheduled_messages` does
    (under the domain or the prefix, once per connection for both options), before it refuses. A level of 1 or more
    is NATS 2.11 or later, which keeps the entries: a leaf node of 2.9 in front of a hub of 2.11 or later sets the
    stream up.
  - No level is refused, as 2.9 and 2.10 both report none. So a leaf node of 2.9 in front of a hub of 2.10 stays
    refused (`... and the JetStream of this account reports no API level ...`): run the leaf node on 2.10 or later.
    A level the server refuses to tell, or one that gets no answer, is refused as well, and the message says why
    (`... and the JetStream API level could not be read (...)`).
  - A hub before 2.10 behind a leaf node of 2.10 or later passes that check and drops the entries. The transport
    compares the stream the create or the update returns with the entries it sets, and fails the setup when one is
    missing: `... but after the create the stream 'my-stream' lacks the entries it sets (group, team): the JetStream
    that holds it (on a leaf node under jetstream_domain, the hub's) is older than 2.10 and dropped them.` The stream
    exists by then, as a setup without the option leaves it, and the next setup fails the same way. Remove
    `stream_metadata` or upgrade the hub. Entries given null are not checked: a stream without metadata has nothing to
    remove them from.
- On a cluster the metadata belongs to the stream, so every replica reports it. Changing it moves nothing.

> **Tested by:** `testBuildAcceptsStreamMetadata`, `testBuildAcceptsStreamMetadataEntriesToRemove`, `testBuildWithInvalidStreamMetadataThrowsException`, `testBuildRefusesStreamMetadataWhoseNamesAreExactlyZeroOneInOrder`, `testBuildRefusesAStreamMetadataNameNatsKeepsForItself`, `testBuildRefusesToRemoveAStreamMetadataNameNatsKeepsForItself`, `testBuildRefusesStreamMetadataLargerThanTheServerAllows`, `testStreamMetadataAccessorReadsTheMapAndTreatsAnythingElseAsUnset`, `testStreamMetadataRemovalsAccessorReadsTheNamesGivenNull`, `testStringMapValue`, `testSetupPassesStreamMetadataOnCreate`, `testSetupUpdateSetsTheConfiguredEntriesInTheLiveMetadata`, `testSetupRefusesStreamMetadataOnAServerWithoutIt`, `testSetupRefusesAStreamMetadataRemovalOnAServerWithoutStreamMetadata`, `testSetupGoesOnWhenTheServerMayHoldStreamMetadataOrNoneIsSet`, `testSetupConnectsToReadTheVersionBeforeItRefusesStreamMetadata`, `testSetupGoesOnWithStreamMetadataWhenTheJetStreamReportsALevelThoughTheConnectedServerIsOlder`, `testSetupRefusesStreamMetadataOnAnOlderServerWhenTheLevelCannotBeRead`, `testStreamMetadataAndScheduledMessagesReadTheApiLevelOncePerConnection`, `testARefusedReadOfTheLevelIsSharedByStreamMetadataAndScheduledMessages`, `testSetupFailsWhenTheWrittenStreamLacksTheEntriesStreamMetadataSets`, `testSetupGoesOnWhenTheWrittenStreamHasTheEntriesStreamMetadataSets`, `testSetupDescribesAStreamMetadataRefusalItDidNotMake`, the Behat scenarios of `nats_stream_metadata.feature`, and `examples/stream-metadata.php` (the test server and a stream with three replicas on the test cluster). A leaf node and a hub on different releases were measured by hand (#204), not tested: the test hub and its leaf node run one release.

## Using a NATS Cluster

The transport runs against a NATS cluster as it runs against a single server. A cluster changes how a process
finds the servers, what happens when the one it is connected to goes away, and how many servers a stream lives
on. Two examples show it on the three-server JetStream cluster `composer nats:start` runs next to the test
servers ([`examples/README.md`](examples/README.md#the-test-cluster) describes it):
[`cluster-failover.php`](examples/cluster-failover.php) stops the server a worker is connected to, and the
worker carries on through another one; [`stream-placement.php`](examples/stream-placement.php) places a
stream's replicas on tagged servers and stages a move.

```yaml
framework:
  messenger:
    transports:
      nats_transport:
        # One server of the cluster, or a name that resolves to several; the client learns the others from it.
        dsn: 'nats-jetstream+tls://nats.internal:4222/orders/orders.created'
        options:
          stream_replicas: 3            # the stream outlives the loss of one server
          reconnect: true               # a worker fails over to another server instead of exiting
          max_reconnect_attempts: 20
          tls_required: true            # TLS for the servers learned from the cluster as well
          tls_ca_file: '/etc/nats/ca.pem'
```

> **Tested by:** `testReadmeDsnExamplesParseSuccessfully[README: cluster transport]`, `testReadmeClusterOptionsAreAccepted`, the examples `cluster-failover.php` and `stream-placement.php` (CI runs both on the test cluster)

### Finding the Servers

The DSN names one server. Once connected, the NATS client learns the other servers of the cluster from it (the
`connect_urls` the server sends) and keeps them for its later dials. What it learns is the address each server
advertises, so behind NAT, in Docker or in Kubernetes set `client_advertise` in every server's configuration to
an address the application reaches that server on, as the test cluster does. A cluster that advertises nothing
(`no_advertise`) leaves the client with the DSN's server alone.

Until it has connected once, a process knows only the server its DSN names, and so does every PHP-FPM request
that dispatches, since each one builds its transport anew. One that starts while that server is down cannot
connect, whichever servers of the cluster are up: it fails after one dial, about 6 s against a refused port, or
with `reconnect: true` after the client's whole attempt loop over that one server. Point the DSN at a name
that resolves to several servers of the cluster (the dial tries each address it resolves to in turn), or at a
load balancer or a Kubernetes Service in front of the cluster.

### Losing a Server

What a process does when the server it is connected to goes away depends on
[`reconnect`](#automatic-reconnect):

- **`reconnect: false` (the default):** the operation that runs into the lost connection fails, and the next
  one dials the next server in the client's list, learned ones included; a server there that is down as well
  costs that operation a failed dial, and the one after it tries the next. A process that keeps running, such
  as a long-lived sender, carries on through another server. A consumer worker exits on the failed `get()`,
  though, unless the transport has a [`cooldown_strategy`](#keeping-a-workers-other-transports-running-cooldown_strategy),
  and the worker its supervisor starts knows only the DSN's server again (see above).
- **`reconnect: true`:** the client recovers the connection in the background on a server it learned, and a
  worker polls on. `cluster-failover.php` stops the server a worker is connected to halfway through its
  messages: the worker receives the rest through another server, without an exception. A handler that fails
  or succeeds at that moment no longer stops the worker or loses its acknowledgement, in either retry mode (see
  [A Handler Failing During the Loss](#a-handler-failing-during-the-loss)). A change of the leader of the worker's
  consumer, after a crash of the server that led it (any release) or a stop of it (nats-server 2.15.3), costs one
  empty `get()` of up to `request_timeout` instead of ending the worker, whichever server the worker is connected to
  (#201, measured on loopback with the release binaries of nats-server 2.10.29 and 2.15.3; see
  [Note on a server that stops](#provisioning-the-stream--consumer)).

Measured on the test cluster (nats-server 2.15.1, client 2.28.0, PHP 8.5), a stream with three replicas, the
DSN on the server that leads it, that server stopped with `docker stop`, `request_timeout` 10 and
`max_reconnect_attempts` 2 (for the pause, `ping_after_idle` 1 and 2 s), one transport object throughout:

| | `reconnect: false` | `reconnect: true` |
|---|---|---|
| first `send()`, right after the stop | fails at once, `Reconnect is disabled` | stored at once, through another server (client 2.27.2: 10.0 s, `TimeoutException`) |
| first `send()`, after a pause longer than `ping_after_idle` | stored at once, through another server | stored at once, through another server |
| next `send()` | stored at once, through another server | stored at once, through another server |
| a new transport whose DSN names the stopped server | 6.0 s, connection refused | 18.4 s, `Reconnect attempts exhausted` |

Right after the stop, the first send ran into the connection the server had closed. The client sees that close
before it writes (since client 2.28.0): with the option off it reports the loss at once, and the send was not
written; with it on it recovers the connection on another server and the send goes out there. With client 2.27
the send went into the closed socket, and with the option on it waited for a reply that never came. After a pause
longer than `ping_after_idle` the check that runs first finds the connection gone, in either mode, and the send
goes out through another server (see [Losing the Connection](#losing-the-connection)). A send the server took and
could not answer before it went away still fails after `request_timeout` with the option on, unless
`resend_on_reconnect` sends it again (see [Automatic Reconnect](#automatic-reconnect)); whether such a send was
stored is unknown (see [Duplicate Protection](#duplicate-protection)).

#### A Handler Failing During the Loss

The server a worker is connected to goes away while a handler runs, as in a deploy or a rolling restart. The
server closes the connection on its way out, and the client, which reads the socket only while an operation waits
for a reply, has not read that close when the handler returns. What the worker writes next - the ACK of a handled
message, Symfony's retry copy of a failed one, or the NAK of a failed one in nats mode - meets that unread close.
Since client 2.28.0, which 5.8.0 requires, the client notices the close before it writes and handles the write as
one that failed: with `reconnect: true` the client recovers the connection on another server of the cluster and the
write goes out there, and with `reconnect: false` it fails at once with `Reconnect is disabled`.

- **`reconnect: true`: the worker carries on, in both retry modes.** A handled message's ACK reaches the cluster,
  and the message is not handled again. A failed message's retry copy (`retry_handler: symfony`) is stored at once
  and handled, or its NAK (`retry_handler: nats`) takes effect and the message comes back `nak_delay` later. With
  client 2.27 the ACK was lost, so the message was handled again after `ack_wait`, and the retry copy timed out
  after `request_timeout` and stopped the worker.
- **`reconnect: false`: the worker exits on an ACK or a retry copy,** since the client may not reconnect, and the
  message comes back after `ack_wait`, to the worker the supervisor starts or to another one, counting one
  delivery against `max_deliver`. In nats mode a failed message's NAK still keeps the worker going: the NAK checks
  the connection first with one PING (see [Losing the Connection](#losing-the-connection)), the transport dials
  another server, and the NAK goes out there.

The client cannot see a close behind data it has not read yet, such as the `close_notify` a TLS server sends
ahead of its close (the client's documented limit; not measured here). There the ACK of a handled message is still
taken by the socket and lost, and the retry copy times out as with client 2.27, while the NAK of a failed message
in nats mode is still saved by its PING. A retry copy that went out there, or that the server took and could not
answer before it went away, is sent again on the recovered connection only with
[`resend_on_reconnect`](#automatic-reconnect); without it, it times out. Whether such a copy was stored
is unknown (see [Duplicate Protection](#duplicate-protection)): if it was, and the message delivered again is then
handled, the message is handled twice, once from the original and once from the copy, and if the message
delivered again fails once more, Symfony sends the same copy again. So, on a cluster whose servers restart while
workers run:

- set `deduplicate: true` with a `stream_duplicate_window` longer than `ack_wait` plus the handler's run, so
  that JetStream drops that second copy;
- keep handlers idempotent, for a message handled twice after a lost ACK, or a stored copy next to an original
  that succeeds, which no id can catch.

Measured on the test cluster (nats-server 2.15.1, client 2.28.0, Symfony Messenger 8.1.10, PHP 8.5) with
Symfony's `Worker` and retry listener and FrameworkBundle's default retry strategy. The worker's DSN named the
server that leads a stream with three replicas, and the handler stopped that server with `docker stop` on the
message's first delivery, then failed or returned; `request_timeout` 10, `ack_wait` 30, `nak_delay` 1,
`deduplicate: true`, each worker run for up to 40 s:

| | `reconnect: false` | `reconnect: true` |
|---|---|---|
| `retry_handler: symfony`, the handler fails | the worker exits at once, the retry send fails with `Reconnect is disabled`; a new worker gets the message again 30.0 s after its first delivery | the worker carries on: the retry copy is stored through another server and handled 0.3 s after the first delivery (client 2.27.2: the worker exited after 10.0 s, `TimeoutException`) |
| `retry_handler: nats`, the handler fails | the worker carries on through another server, and gets the message again 1.0 s after the failure | the worker carries on, and gets the message again 1.0 s after the failure |
| either mode, the handler succeeds (an ACK) | the worker exits at once, `ack()` fails with `Reconnect is disabled`; a new worker gets the message again 30.0 s after its first delivery and handles it again (client 2.27.2: the ACK was lost and the next pull failed) | the worker carries on, the ACK reaches the cluster, and the message is not delivered again (client 2.27.2: the ACK was lost, and the message was handled again 30.0 s after its first delivery) |

Nothing was left pending after any run, and with `reconnect: false` the retry copy was not stored. The
examples [`handler-failing-during-failover.php`](examples/handler-failing-during-failover.php) and
[`handler-succeeding-during-failover.php`](examples/handler-succeeding-during-failover.php) repeat the
`reconnect: true` column in both retry modes, and CI runs them; both fail with client 2.27.2.

> **Tested by:** `testTheNakOfAFailedDeliveryReachesTheServerThatReplacedOneWhichClosedTheConnectionDuringTheHandler` (the real client, against a connection the server closed without the client reading it, on a plain socket and behind unread bytes; `reject()`, and `send()` plus `ack()`), `testTheAckOfAHandledMessageReachesTheServerOnTheRecoveredConnectionWithNoCheckFirst`, `testTheAckOfAHandledMessageIsStillLostToACloseBehindUnreadBytes`, `testSymfonysRetryCopyAfterTheServerClosedTheConnectionDuringTheHandlerGoesOutOnTheRecoveredConnection`, `testSettlingAFailedDeliveryChecksTheConnectionFirst`, the examples `handler-failing-during-failover.php` and `handler-succeeding-during-failover.php`

### Streams on a Cluster

- **Replicas.** A stream with one replica lives on one server and is unavailable while that server is down.
  With `stream_replicas: 3` it outlives the loss of one server, with 5 the loss of two. The durable consumer
  the transport creates takes the stream's replica count. Left unset, the option gives a new stream one replica
  and leaves an existing stream's count alone (see [High Availability](#high-availability)). When `setup()`
  changes the count, it waits out the moment the consumer moves to the stream's new servers (up to 5 seconds).
- **Placement.** `stream_placement_tags` and `stream_placement_cluster` choose the servers, and in a
  super-cluster the cluster, that hold the replicas. A change of the replica count and of the placement has to
  be staged in two runs of `messenger:setup-transports`. See [Stream Placement](#stream-placement).
- **Provisioning.** `messenger:setup-transports` can run through any server of the cluster. In a super-cluster
  a stream without `stream_placement_cluster` is created in the cluster that server belongs to, or in one of
  its alternates.
- **Leader changes.** A pull that ends because the consumer's leader moved (`409 Leadership Change`) is an
  empty batch in either mode, and the worker pulls on.

### TLS on a Cluster

The `nats-jetstream+tls://` scheme turns TLS on for the server the DSN names. The servers the client learns
from the cluster are dialled with TLS only when `tls_required: true` is set as well. Without it, a server that
requires TLS refuses the client (`TLS upgrade requested but no TLS context was configured at connect time`), so
no failover succeeds, in either mode, and a server that also accepts plain connections would receive the
credentials unencrypted. Set both, as the example above does.

Each dial checks the server's certificate against the host it dialled: the DSN's host for the first dial, the
address a learned server advertises (`client_advertise`) for the others. Issue each server's certificate for
those names, or set `tls_peer_name` to a name every server's certificate carries.

> **Checked by hand** on a two-server TLS cluster (nats-server 2.15.1, client 2.27.2): with the `+tls` scheme
> alone, every dial of the second server failed once the first one stopped, with `reconnect` off and on; with
> `tls_required: true` the next dial reached it. A server advertising a name its certificate does not carry was
> refused (`Peer certificate CN=... did not match expected CN=...`) until `tls_peer_name` named one it carries.

## JetStream Domains and Leaf Nodes

A NATS leaf node takes a hub's subjects to a site, a store or an edge service. When the hub runs JetStream under a
domain and the leaf node has no JetStream of its own, the hub's JetStream answers a client on the leaf node only under
`$JS.<domain>.API.>`. By default the transport sends its JetStream API requests to `$JS.API.`, where nothing answers on
such a leaf node. With `jetstream_domain` set to the hub's domain every JetStream API request of the transport (the
stream and consumer requests of `messenger:setup-transports` and `messenger:stats`, and a worker's pulls) goes to
`$JS.<domain>.API.`, which the leaf node forwards to the hub. The stream and its consumer live on the hub.
Publishes and acknowledgements keep their own subjects either way.

The hub names its domain, and the leaf node connects to the hub's leaf node port and has no `jetstream` block:

```text
# The hub
jetstream {
    domain: hub
}
leafnodes {
    port: 7422
}

# The leaf node
leafnodes {
    remotes: [
        { url: "nats-leaf://hub.internal:7422" }
    ]
}
```

```yaml
framework:
  messenger:
    transports:
      orders:
        # The leaf node of this site, with the hub's JetStream.
        dsn: 'nats-jetstream://leaf.store.internal:4222/orders/orders.created'
        options:
          jetstream_domain: 'hub'
      invoices:
        # An account that imports another account's JetStream API under JS.from-a.API.
        dsn: 'nats-jetstream://nats.internal:4222/invoices/invoices.created'
        options:
          jetstream_api_prefix: 'JS.from-a.API'
```

- **`jetstream_domain`** is the `domain` of the hub's `jetstream` block, one subject token. A domain with a `.`, `*`,
  `>` or whitespace is refused when the transport is built, as the NATS client would refuse it at the first request.
- **`jetstream_api_prefix`** is the prefix an account imports another account's JetStream API under (an import of
  `$JS.API.>` with `to: "JS.from-a.API.>"`), with or without its trailing dot. A prefix with an empty token, a
  wildcard or whitespace is refused. The prefix alone is not enough for that account: it needs what the client's
  README lists under [Account imports](https://github.com/ideaconnect/php-nats-jetstream-client#account-imports),
  among it the export of `$JS.API.>` with `response: stream`, an import of `$JS.ACK.>`, without which
  acknowledgements, NAKs and TERMs reach nobody, and the subjects of the stream the transport publishes to, under
  their own names. The transport needs no stream export of its inboxes through the import, with or without
  `inbox_prefix`: the replies of its requests and its pulls come back as responses of the `$JS.API.>` import, and the
  client's `_INBOX.*` stream exports are for calls the transport does not make.
- **One or the other:** a domain stands for the prefix `$JS.<domain>.API.`, so the two options together are refused.
- **Without the option**, on a leaf node without JetStream, `messenger:setup-transports` fails with
  `No JetStream responder for subject $JS.API.STREAM.INFO.<stream>`, a worker's first pull fails with
  `JetStream pull request ended with status 503`, and `messenger:stats` shows 0 while the hub's stream holds the
  messages, as it does for a server it cannot ask. Only `send()` works, and only to a stream that exists already,
  because a publish goes out on its own subject, which the leaf node forwards like any other.

A worker's user on the leaf node needs the subjects of
[Permissions a Worker Needs](#permissions-a-worker-needs) under `$JS.<domain>.API.` instead of `$JS.API.`, as here
for the stream `orders` and its consumer `worker` with `jetstream_domain: hub`:

```text
# The leaf node: a worker's user for the stream "orders" and its consumer "worker" (jetstream_domain: hub)
authorization {
    users: [
        { user: worker, password: "change-me", permissions: {
            publish: { allow: [
                "$JS.hub.API.CONSUMER.MSG.NEXT.orders.worker",
                "$JS.hub.API.CONSUMER.INFO.orders.worker",
                "$JS.ACK.orders.worker.>",
                "orders.created"
            ] }
            subscribe: { allow: ["_INBOX.>"] }
        } }
    ]
}
```

With `jetstream_api_prefix`, the same list with the prefix (`JS.from-a.API.`) in place of `$JS.hub.API.`, besides
the imports the client's [Account imports](https://github.com/ideaconnect/php-nats-jetstream-client#account-imports)
lists. These grants, on a leaf node and through an import, were measured end to end on nats-server 2.10.29, 2.11.17,
2.12.15, 2.14.10 and 2.15.3. `scheduled_messages` and `auto_setup` need what
[Permissions a Worker Needs](#permissions-a-worker-needs) lists for them, under the same domain or prefix. With
`inbox_prefix`, the subscribe grant is `<inbox_prefix>.>` in place of `_INBOX.>` (see
[A User Limited to Its Own Inbox Prefix](#a-user-limited-to-its-own-inbox-prefix)).

The account's imports must cover the pull subject, `$JS.API.CONSUMER.MSG.NEXT.<stream>.<consumer>` (under the
prefix, `JS.from-a.API.CONSUMER.MSG.NEXT.<stream>.<consumer>`), as well as consumer info. An import that leaves the
pull subject out gets every pull answered with no responders (503), while the question the transport then asks finds
the consumer. The transport reads such a pull as an empty batch, as during a change of the consumer's leader, so the
worker logs a warning at the first one and, once they have lasted three times `request_timeout`, stops with a
`TransportException` that names the subject (#216; see [Troubleshooting](#troubleshooting)). Measured on nats-server
2.10.29, 2.11.17, 2.12.15, 2.14.10 and 2.15.3.

What is different on a leaf node, measured on nats-server 2.10.29, 2.11.17, 2.12.15, 2.14.10 and 2.15.3 (and, for
`additional_subjects`, with hubs and leaf nodes of 2.9.25 as well):

- **A missing consumer does not fail a pull.** On the hub a pull for a consumer that does not exist ends at once with
  status 503: `get()` throws, or with `auto_setup` the transport creates the consumer and pulls again. Through a leaf
  node the hub drops such a pull, which ends at the client's own deadline, `max_batch_timeout` plus a second, as an
  empty batch: a worker whose consumer is missing gets empty pulls and no error. Create the stream and the consumer
  before the workers start, with `messenger:setup-transports` or with `auto_setup` (which creates them at the first
  use), and run `messenger:setup-transports` again after a consumer was deleted: with `auto_setup` a consumer deleted
  while a worker runs is not created again. Through an account import the 503 comes as on the hub, and `auto_setup`
  creates the consumer again.
- **`scheduled_messages` follows the hub, nats mode's warning the leaf node.** With `scheduled_messages` the
  transport asks the hub's JetStream for its API level, under the domain, and goes by that (#193): a leaf node before
  2.12 in front of a hub of 2.12 or later sets up and sends delayed messages, and a leaf node of 2.12 or later in
  front of an older hub is refused before the setup writes anything (`but the JetStream of this account reports API
  level 1`). Only for a user who may not ask (`$JS.<domain>.API.INFO`) does the leaf node's release decide, as up to
  5.12.2: on a leaf node of 2.12 or later in front of an older hub, that user's setup fails only after it has written
  the stream, and the delayed messages it sends are stored on the hub and never delivered. Nats mode's warning about
  a stream that loses what `max_deliver` stops still reads the release of the leaf node, not of the hub: for that
  warning, run the leaf node on the hub's release.
- **`stream_metadata` follows the hub where the level can tell** (#204): a leaf node before 2.10 asks the hub's
  JetStream for its API level and sets the stream up when it is 1 or more (a hub of 2.11 or later), and a hub before
  2.10 behind a newer leaf node fails the setup after the write, as it drops the entries. A leaf node of 2.9 in front
  of a hub of 2.10 is refused, as neither reports a level (see [Stream Metadata](#stream-metadata)).
- **`additional_subjects` follows the hub's JetStream** (#212): `setup()` reads the stream the hub returns, whose
  config has a `compression` setting from NATS 2.10 on, not the leaf node's release and not the API level, which
  neither 2.9 nor 2.10 reports. A leaf node of 2.9 in front of a hub of 2.10 or later sets up, and a leaf node of 2.10
  or later in front of a hub before 2.10 is refused before the consumer is touched. The same answer decides whether
  an existing consumer keeps its filters, with the option or without (see
  [Per-Message Subjects](#per-message-subjects)).

> **Tested by:** `testBuildAcceptsAJetStreamDomainOrApiPrefixFromTheOptionsAndTheDsnQuery`, `testBuildRefusesAJetStreamDomainOrApiPrefixTheClientWouldRefuse`, `testTheContextOfARealConnectHasTheApiPrefixOfTheDomainOrThePrefix`, `testSetupGetAndTheMessageCountSendTheirRequestsUnderTheDomainOrThePrefix`, `testReadmeLeafNodeOptionsAreAccepted`, the Behat scenarios `A transport on the leaf node with the hub's JetStream domain sets up, sends, counts and consumes` and `A transport on the leaf node without a JetStream domain meets no JetStream responder` (`nats_leaf_node.feature`), the example `leaf-node.php` (on the test hub and leaf node, `tests/nats/nats-hub.conf` and `nats-leaf.conf`); for `scheduled_messages` on a leaf node older than its hub, `testScheduledMessagesAskForTheApiLevelUnderTheDomainOrThePrefix` and the Behat scenario `A transport with scheduled messages on a leaf node older than 2.12 sets up and its delayed messages arrive through the hub` (on a second leaf node of the test hub, pinned to NATS 2.11); for `additional_subjects` behind a leaf node, the unit tests `testSetupGoesOnWithAdditionalSubjectsWhenTheStreamShowsNats210ThoughTheConnectedServerIsOlder`, `testSetupKeepsTheFiltersOfAnExistingConsumerWhenTheStreamShowsNats210ThoughTheConnectedServerIsOlder`, `testSetupRefusesAdditionalSubjectsWhenTheCreatedStreamShowsAJetStreamBeforeNats210`, `testSetupRefusesAdditionalSubjectsBeforeItUpdatesTheExistingStreamOfAJetStreamBeforeNats210` and `testSetupSendsTheTopicAloneToAJetStreamBeforeNats210` (the test stack has no NATS 2.9, so the pairs with a 2.9 hub or leaf node were measured by hand in #212). The first difference on a leaf node, nats mode's warning there and the account import are measured, not tested.

## Testing

### Unit Tests

```bash
# Install dependencies
composer install

# Run static analysis and the fast unit suite after every modification
composer test

# Run NATS
composer nats:start

# Run all unit tests with coverage (recommended)
composer test:unit

# Or run tests manually
./vendor/bin/phpunit

# Stopped at random moments, which fails a test that depends on how fast its process runs
composer test:unit:paused
```

The target is to have at least 90% of code coverage.

**What's tested:**
- DSN parsing and validation
- Configuration option handling
- Authentication: every combination of credentials is refused when the transport is built, or goes through the real
  client as a CONNECT that carries it (the real logins are in the functional tests below)
- Port configuration
- Error handling
- Interface compliance

### Mutation Tests

The unit suite is mutation-tested with [Infection](https://infection.github.io/) to ensure the tests
actually detect behavioral changes (not just execute lines):

```bash
# Requires a coverage driver (xdebug or pcov)
composer test:mutation:canary     # mutants that change nothing must all escape
composer test:mutation
composer test:mutation:check-log  # no mutant may be killed by the test harness instead of a test
```

Configuration lives in `infection.json5`. It enforces a minimum MSI of 90% and a minimum covered MSI of
95%. [docs/TESTS.md](docs/TESTS.md#mutation-testing) gives the score of the run it names, and lists the mutants
that survive with the reason for each: most are equivalent, the others make no difference with the real client,
need a moment no test can reach, or are caught by tests in a child process, which a mutant does not reach.
CI runs all three commands on the PHP 8.5 job and
every day. Scores published before, 100% among them, were not
real: in Infection's mutant processes the client's final classes could not be doubled, so every mutant their
tests covered counted as killed.

### Functional Tests

Functional tests require a running NATS server with JetStream enabled:

```bash
# Set up functional test dependencies
composer test:functional:setup

# Start the NATS test servers in Docker, with the three-server cluster the examples use (generates the test
# TLS certificates first, which needs openssl, and the test NKey and JWT credentials)
composer nats:start

# Run functional tests
composer test:functional

# Stop NATS server
composer nats:stop
```

**Manual approach:**
```bash
# Generate the test TLS certificates, and the NKey and JWT credentials, the servers use (never committed)
bash tests/nats/certs/generate.sh
bash tests/nats/auth/generate.sh

# Set up NATS in Docker (optional)
cd tests/nats
docker-compose up -d

# Run functional tests
cd ../functional
./vendor/bin/behat features/

# Stop NATS
cd ../nats
docker-compose down
```

**What's tested:**
- Message publishing
- Message consumption
- Message acknowledgment
- Consumer setup
- Stream persistence

**See also:** `tests/functional/README.md`

## Advanced Usage

### Multiple Transports

Set up multiple independent transports for different use cases:

```yaml
framework:
  messenger:
    transports:
      # High-priority, low-latency messages
      nats_fast:
        dsn: 'nats-jetstream://localhost/fast-stream/fast-topic'
        options:
          consumer: 'fast-consumer'
          batching: 1

      # Bulk processing, high throughput
      nats_bulk:
        dsn: 'nats-jetstream://localhost/bulk-stream/bulk-topic'
        options:
          consumer: 'bulk-consumer'
          batching: 50

      # Audit logging
      nats_audit:
        dsn: 'nats-jetstream://localhost/audit-stream/audit-topic'
        options:
          consumer: 'audit-consumer'
          stream_max_age: 2592000  # 30 days
          stream_replicas: 3
```

> **Tested by:** `testReadmeDsnExamplesParseSuccessfully[README: fast transport]`, `testReadmeDsnExamplesParseSuccessfully[README: bulk transport]`, `testReadmeDsnExamplesParseSuccessfully[README: audit transport]`, `testReadmeAuditTransportOptionsAreAccepted`, `testReadmeBatchingExamplesAreAccepted`

### Multi-Subject Streams

Multiple transports can share the same NATS stream with different subjects. When `messenger:setup-transports` runs, each transport adds its subject to the existing stream rather than overwriting it:

```yaml
framework:
  messenger:
    transports:
      # Both transports share the "events" stream
      nats_orders:
        dsn: 'nats-jetstream://localhost/events/orders'
        options:
          consumer: 'order-consumer'
          batching: 1
          stream_max_age: 300

      nats_payments:
        dsn: 'nats-jetstream://localhost/events/payments'
        options:
          consumer: 'payment-consumer'
          batching: 2
```

The `events` stream will have both `orders` and `payments` as subjects.

> **Tested by:** `testReadmeDsnExamplesParseSuccessfully[README: multi-subject orders]`, `testReadmeDsnExamplesParseSuccessfully[README: multi-subject payments]`, `testReadmeMultiSubjectOptionsAreAccepted`, `testSetupUpdatesExistingStreamMergesSubjectsAndPreservesServerConfig`, `testSetupLeavesOutADesiredSubjectAWildcardOnTheStreamAlreadyCovers`, `testSetupStillRefusesWhenADesiredPatternCoversAnExistingSubject`, Behat scenarios `Setup command merges subjects for transports sharing one stream`, `Setup leaves the topic out of a stream whose wildcard subject already covers it, and still sets up and consumes`

> **Note:** When a stream already exists, setup reads the current JetStream configuration, merges in any new subjects, and then overlays the stream settings managed by this transport. Existing subjects are preserved, duplicate subjects are not added, and the existing storage backend is kept for already-created streams. A subject that a pattern already on the stream covers, such as `orders.created` on a stream with `orders.>`, is not added either: the stream already stores it, and JetStream refuses a stream whose subjects overlap. A transport whose own pattern covers a subject already on the stream is still refused the same way (`subject "orders.created" overlaps with "orders.>"`): set up the transport with the covering pattern first, or create the stream with it, and once the covered subject is removed by hand ("Removing a pattern" below), the transport with the literal subject no longer adds it back.

### Per-Message Subjects

The topic in the DSN is the subject a message is published to by default. To publish one message to a subject of
its own, such as one per entity, stamp it with `NatsSubjectStamp`, and list the patterns those subjects fall under
in `additional_subjects`. The stream stores them, and the transport's one durable consumer reads them next to the
topic, so every message of the transport still goes through one consumer, in stream order:

```yaml
framework:
  messenger:
    transports:
      nats_orders:
        dsn: 'nats-jetstream://localhost/events/orders?consumer=order-consumer&additional_subjects=orders.updated.>'
```

```php
use IDCT\NatsMessenger\Stamp\NatsSubjectStamp;
use Symfony\Component\Messenger\Envelope;

$bus->dispatch(new Envelope(new OrderUpdated($orderId), [
    new NatsSubjectStamp('orders.updated.' . $orderId),
]));
```

- **Stream and consumer.** `setup()` adds the patterns to the stream's subjects. The consumer filters on the topic
  and the patterns with `filter_subjects`, which needs NATS 2.10 or later. Without `additional_subjects` a new
  consumer gets the single `filter_subject` it always had; one that exists keeps its filters (see "Existing
  consumers" below). A transport uses the stamp only for a subject its
  consumer reads, the topic or one a pattern matches, and publishes any other stamped message to its topic, so a
  message routed to several transports reaches each of them once.
- **A JetStream before NATS 2.10 has no `filter_subjects`**: it ignores the field and leaves the consumer reading the
  whole stream. `setup()` tells by the stream the JetStream returns, the create's reply or, for a stream that exists,
  the stream before the update: from 2.10 on its config has a `compression` setting, before 2.10 it has none. On
  such a JetStream `messenger:setup-transports`, and with `auto_setup` the first send or get, fail with `The
  'additional_subjects' option requires NATS Server >= 2.10, but the stream '<stream>' ...` before the setup touches
  the consumer. A stream that exists is not changed; a new stream is created, with the patterns, and has no consumer.
  On a leaf node with `jetstream_domain` this is the hub's JetStream, not the leaf node's release, which decided up
  to 5.16.0: a leaf node before 2.10 in front of a newer hub sets up, and a newer leaf node in front of a hub before
  2.10 is refused. A reply without a config, which none of the measured releases gives, is let through, and the
  NATS client's check of the consumer's reply refuses filters the JetStream dropped.
- **The stamp checks its subject.** A subject a message cannot be published to, one that is empty, contains
  whitespace or an empty token, or has a `*` or `>` in a token, is refused with an `InvalidArgumentException` when
  the stamp is made, at dispatch, instead of breaking the connection's protocol frame later.
- **The entries are checked when the transport is built.** JetStream refuses a stream whose subjects overlap each
  other, so an entry that overlaps the topic, another entry or, with `scheduled_messages`, the subjects scheduled
  messages wait on (`orders.delayed.{uuid}`, which a pattern such as `orders.>` matches) is refused with an
  `InvalidArgumentException` that names it, and so is one that is not a subject pattern. List the subjects under
  their own token instead, such as `orders.updated.>`.
- **Retries.** The stamp is not sent with the message. Symfony's retry of a received message goes back to the
  subject the message arrived on, which the transport records in a `NatsReceivedSubjectStamp`. The consumer
  delivered the message from that subject, so it reads the retry there too. With `retry_handler=nats`, NATS
  redelivers the original on its own subject.
- **Failure transport.** A failed message sent to a failure transport goes to that transport's topic.
- **Delayed messages.** A delayed stamped message waits under the topic (`{topic}.delayed.{uuid}`) and is delivered
  to the stamped subject when it is due.
- **Existing consumers.** `setup()` adds the patterns to a durable consumer that already exists and keeps the
  filters it finds there, as it keeps the stream's subjects. A new pattern therefore applies on the next
  `messenger:setup-transports`, or with `auto_setup` on the next worker's first pull or the next sender's first
  send, and a process whose configuration lacks a pattern does not narrow the consumer. The consumer keeps its
  position in the stream, so a pattern added later covers what is published from then on; messages the stream
  already held on that pattern are not replayed once the consumer has moved past them.
  This holds for every transport, with `additional_subjects` or without: a topic renamed in the DSN, with the
  stream and the consumer name kept, is added beside the old one, where 5.14.0 replaced it, and the old one stays
  until you remove it (see "Removing a pattern"). A JetStream before NATS 2.10, told by the stream it returns (above),
  is the exception, on a leaf node too: its consumer has one filter at most, so `setup()` writes the topic there, as
  5.14.0 did.
- **Rolling it out and back.** A release without `additional_subjects` (5.14.0 or older) writes the topic as the
  consumer's only filter whenever it runs `setup()`: from `messenger:setup-transports`, or with `auto_setup` on each
  process's first send or pull, which under PHP-FPM is every request that dispatches a message. While the consumer
  is narrowed, its position moves past the stamped messages, and they are never delivered, without any error. So
  roll out in two steps: deploy this release with `additional_subjects` everywhere and make sure nothing older runs
  `setup()`, then deploy the code that stamps messages. Back out in reverse: stop stamping, let the workers drain
  the patterns, and only then roll back.
- **Removing a pattern.** Drain it first: stop publishing to the pattern, let the workers empty it, then remove it
  from the configuration. The pattern stays on the consumer and on the stream: `setup()` removes no filter and no
  subject it cannot derive from its own configuration, so whatever is still published to the pattern is stored and
  delivered. Remove it yourself, from the consumer with `nats consumer edit` and from the stream with
  `nats stream edit`, which takes the full list of the subjects the stream keeps (those of every transport sharing
  it). Messages still stored on the pattern when it leaves the consumer are neither delivered nor counted by
  `getMessageCount()`. The transport cannot remove the pattern for you: on a stream that several transports share,
  or one an operator edited, it cannot tell its own old pattern from a subject someone else needs. The same goes
  for the old topic after a rename. A new pattern that overlaps one the stream still has, such as `orders.eu.>` in
  place of `orders.*.updated`, is refused by the server at the stream update (`subject "orders.*.updated" overlaps
  with "orders.eu.>"`), and `setup()` changes nothing: remove the old pattern this way first, then add the new one.

> **Tested by:** `testAcceptsASubjectAMessageCanBePublishedTo`, `testRefusesASubjectAMessageCannotBePublishedTo`, `testSendPublishesToTheStampedSubject`, `testSendPublishesToAStampedSubjectTheConsumerReads`, `testSendPublishesToTheTopicWhenTheConsumerDoesNotReadTheStampedSubject`, `testAStampedMessageRoutedToTwoTransportsGoesToItsSubjectFromOneAndToTheTopicFromTheOther`, `testSendPublishesARetryToTheSubjectTheMessageArrivedOn`, `testSendPublishesAFailureTransportCopyToTheTopic`, `testSendPublishesARetryOnTheFailureTransportToTheSubjectItArrivedOn`, `testSendIgnoresTheReceivedSubjectWithoutAReceivedStamp`, `testSendPublishesARetryToTheReceivedSubjectEvenWhenTheOptionsDoNotListIt`, `testSendSchedulesADelayedStampedMessageUnderTheTopicForTheStampedSubject`, `testSendSchedulesADelayedMessageForTheTopicWhenTheConsumerDoesNotReadTheStampedSubject`, `testGetStampsTheSubjectTheMessageArrivedOn`, `testGetAddsNoReceivedSubjectStampWithoutAdditionalSubjects`, `testSetupCreatesTheStreamAndConsumerWithTheAdditionalSubjects`, `testSetupAddsTheAdditionalSubjectsToAnExistingStream`, `testSetupRefusesAdditionalSubjectsWhenTheCreatedStreamShowsAJetStreamBeforeNats210`, `testSetupRefusesAdditionalSubjectsBeforeItUpdatesTheExistingStreamOfAJetStreamBeforeNats210`, `testTheFirstSetupOfATransportThatHasNotConnectedRefusesAdditionalSubjectsOnAJetStreamBeforeNats210`, `testSetupGoesOnWithAdditionalSubjectsWhenTheStreamShowsNats210ThoughTheConnectedServerIsOlder`, `testSetupLetsAStreamReplyThatCannotTellThroughWithAdditionalSubjects`, `testSetupDescribesAFilterSubjectsRefusalOfTheClientWithoutBlamingTheConnectedServer`, `testSetupKeepsTheScheduledMessagesRefusalWithAdditionalSubjects`, `testBuildRefusesAnAdditionalSubjectSetupCouldNotUse`, `testSetupKeepsTheFiltersOfAnExistingConsumer`, `testSetupKeepsTheFiltersOfAnExistingConsumerWhenTheStreamShowsNats210ThoughTheConnectedServerIsOlder`, `testSetupAddsARenamedTopicBesideTheOldOneOnAnExistingConsumer`, `testSetupSendsTheTopicAloneToAJetStreamBeforeNats210`, `testSetupRejectsAConsumerTheServerCreatedWithoutTheFilterSubjects`, `testSetupComparesTheFilterSubjectsAsStrings`, Behat scenarios `One consumer reads messages published to the topic and to a stamped subject`, `A delayed stamped message is delivered once, to its subject, after the scheduled time`, `Symfony's retry of a stamped message keeps its subject`, `A stamped message routed to two transports is handled once by each`, `Setup widens the filters of an existing consumer when a pattern is added`, `Setup keeps the filters of an existing consumer when its configuration lacks a pattern` and `A pattern added after the consumer moved past its stored messages does not replay them`, the example `per-message-subjects.php`

### Provisioning the Stream & Consumer

The stream and its durable pull consumer must exist before messages flow. There are two ways to
provision them.

**Explicit (default, recommended for production).** Provision once via the Symfony command:

```yaml
framework:
  messenger:
    transports:
      nats_transport:
        dsn: 'nats-jetstream://localhost/my-stream/my-topic'
        options:
          consumer: 'my-consumer'
```

```bash
symfony console messenger:setup-transports nats_transport
```

This will:
1. Create the stream with the configured settings, or update an existing one (merging subjects and keeping
   the server's own fields)
2. Create the consumer with an explicit ACK policy
3. Verify that the consumer matches the configuration

**Automatic (`auto_setup`).** Set `auto_setup=true` to have the transport provision the stream and
consumer itself, lazily, on the first `send()`/`get()`. Setup then runs once per transport instance, and
again only if JetStream reports the stream or consumer as missing during a pull (for example after NATS
removed an idle consumer that hit `inactive_threshold`), after `close()`, or after the transport dialled
again because the connection was lost (see [Losing the Connection](#losing-the-connection)). It defaults
to **`false`**, so unless you opt in, provisioning stays explicit (no hidden stream/consumer creation on
the hot path). An application that only sends to a transport another application consumes keeps it off: see
[An Application That Only Sends](#an-application-that-only-sends).

> ⚠️ **Re-provisioning replays the stream.** A durable consumer holds the acknowledgement state, so when
> one is lost that state is gone with it. The replacement is created with `deliver_policy=all` and will
> therefore redeliver every message the stream still retains, including messages that were already
> acknowledged. Under the default `limits` retention that means the whole stream, so make your handlers
> idempotent before combining `auto_setup` with a short `inactive_threshold`. `workqueue` retention does
> not have this problem, because acknowledged messages are removed from the stream. This is inherent to
> losing a durable consumer, not to `auto_setup`: a restarted worker rebuilds the consumer the same way.

```yaml
framework:
  messenger:
    transports:
      nats_transport:
        dsn: 'nats-jetstream://localhost/my-stream/my-topic?auto_setup=true'
```

> **Note on retention & storage:** `stream_retention` and `stream_storage` are fixed when the stream is
> created - NATS rejects changing either on an existing stream. On the update path the transport
> preserves the live server values, so changing these options on an already-created stream is a no-op.
> To change retention or storage, recreate the stream: delete it, then re-run
> `messenger:setup-transports`. With `auto_setup=true` a running worker recreates it on its next pull:
> deleting the stream deletes its consumers with it, so the pull fails with status 503 (nothing is left
> to answer it), which is one of the statuses that trigger re-provisioning.

> **Note on a server that stops:** a pull the server ended for its own shutdown (`409 Server Shutdown`) or
> for a leadership change (`409 Leadership Change`) is an empty batch, in either mode, and not one of the
> statuses that trigger re-provisioning: with `auto_setup` the transport does not run `setup()` against a
> server that is going away. After a shutdown the next operation checks the connection first. Every other
> 409, `Consumer Deleted` among them, still triggers one re-provisioning attempt, and the 409s that report
> configuration (`Consumer is push based`, `Exceeded MaxRequestBatch`) still propagate.
> A pull written while a server released before nats-server 2.14.10 and 2.15.3 is going away gets 503, as the
> server has stopped the consumer and not yet closed the connection: in the last moments of a graceful stop (NATS
> 2.15 stops each durable consumer on a file stream in about 10 ms), and for the whole grace period of lame duck
> mode, in which such a server stops JetStream at once and keeps the connections open (10 s by default). nats-server
> 2.14.10 and 2.15.3 close the client connections before they stop JetStream, and keep JetStream running in lame
> duck mode until they close the connections, so a pull there sees the connection close, or is answered as usual
> through the grace period, and gets no 503 from the stop. A missing consumer gives the same 503, so after a 503 the
> transport asks the client why (`JetStreamContext::diagnoseNoResponders()`, client 2.29), in either mode; the
> client asks for the consumer (CONSUMER.INFO). A server that stays usually answers at once. With 404 the 503 keeps
> the reading above: `auto_setup` provisions again, and without it the 503 propagates. With the consumer the pull is
> an empty batch: the consumer exists, nothing served its pulls for a moment, and `auto_setup` provisions nothing. A
> server that is going away drops the reply, and closes the connection or announces lame duck mode: that pull is an
> empty batch, and the next operation checks the connection first. The client stops waiting once the connection is
> closed, being recovered or replaced by a reconnect, or its server announced lame duck mode, where it would
> otherwise keep the question waiting until `request_timeout`; once the server has announced lame duck mode it asks
> nothing more. A question asked while the consumer's leader changes in a cluster goes unanswered on a connection that
> stays: a member of the consumer's group that is not its leader drops it, and the next question reaches the new leader.
> So after `request_timeout` without an answer on a connection that stays, the transport asks once more (#201): when
> that question finds the consumer, the pull is an empty batch, after up to `request_timeout`; one that arrives while
> the change still runs goes unanswered too. A question left unanswered twice keeps the 503's reading, after twice
> `request_timeout`: a missing consumer is not hidden behind empty pulls. So does the question of a user allowed to pull
> but not to ask for consumer info (`$JS.API.CONSUMER.INFO.<stream>.<consumer>`): the server refuses it at once, a
> server going away as well as one that stays, and the client then watches the connection until `request_timeout` all
> the same, so a server going away still makes that pull an empty batch, with `reconnect: true` while the client is
> still reconnecting (client 2.30.1, #131).
>
> **Tested by:** `testA503FromAServerGoingAwayIsAnEmptyBatch`, `testTheOperationAfterAServerGoingAwayChecksTheConnectionTheClientHas`, `testA503KeepsItsReadingWhenTheServerAnswers`, `testA503KeepsItsReadingWhenTheQuestionAskedAgainIsAnsweredWithoutTheConsumer`, `testA503WhoseQuestionFindsTheConsumerIsAnEmptyBatch`, `testA503KeepsItsReadingWhenNothingAnswersTwiceOnAConnectionThatStays`, `testWithTheRealClientAPullOnAStoppingServerIsAnEmptyBatchAndTheNextOneDialsAgain`, `testWithTheRealClientAndReconnectAPullOnAStoppingServerIsAnEmptyBatchWithoutWaitingForTheRequestTimeout`, `testWithTheRealClientAPullOnAServerInLameDuckModeIsAnEmptyBatchWhileTheConnectionStays`, `testWithTheRealClientA503WhoseQuestionAskedAgainFindsTheConsumerIsAnEmptyBatch`, `testWithTheRealClientARefusedQuestionOnAConnectionThatStaysReachesItsDeadlineAndThe503Propagates`, Behat scenarios `A worker keeps consuming across a server restart` and `A worker keeps consuming across a server that leaves in lame duck mode`

> **Note on `replay_policy`:** the replay policy of a durable consumer is fixed when the consumer is
> created. NATS rejects an update that changes it, in both directions: once a consumer exists as
> `original`, removing the option again does not restore `instant` either, because the server reads the
> omitted field as a change back to its default. The transport therefore always writes the existing
> consumer's own replay policy and applies the configured one only to a consumer that does not exist
> yet. Changing it on a running deployment is a no-op until you delete the consumer and let setup
> recreate it.

> **Note on the consumer's metadata and description:** NATS takes setup's request for a consumer that
> exists as an update that replaces the consumer's whole configuration. The transport has no option for
> the consumer's `metadata` or `description`, so it sends back what the live consumer has: an entry or
> a description another tool wrote, such as `nats consumer edit`, stays (measured on NATS 2.10.29 and
> 2.15.3, on one server and on a cluster). The metadata goes back whole, as the server reported it, its
> own `_nats.` entries included. An entry written while setup runs, between its
> lookup of the consumer and its update, is lost: NATS has no conditional update of a consumer. Up to
> 5.10.1 every setup cleared both fields.

> **Note on the deny flags:** `stream_deny_delete` and `stream_deny_purge` can be switched on but never
> off. NATS rejects an update that cancels either one, so on a stream that already denies deletes or
> purges the transport keeps the server's value and a `false` in your configuration is ignored. Recreate
> the stream to lift a deny. `stream_allow_direct` and `stream_allow_rollup_headers` are freely mutable
> in both directions.

> **Note on `stream_max_consumers`:** NATS servers up to and including 2.11 also refuse to change
> `max_consumers` on an existing stream. The transport therefore writes it only when you set the option
> explicitly; when you leave it unset, the stream keeps whatever value it already has. Setting it on an
> already-created stream works on NATS 2.12 and newer, and is rejected by the server on older versions -
> recreate the stream to change it there.

> **Note on placement:** `stream_placement_cluster` and `stream_placement_tags` follow the same rule as
> `stream_max_consumers`: they are written only when you set them, and unset options leave the stream's
> existing placement in place. A JetStream update that omits `placement` would clear it, so the transport
> echoes the live value back whenever the options are unset, and a set option replaces only its own field
> of the live placement. NATS rejects a placement change combined with a `stream_replicas` change on an
> existing stream, and with `auto_setup` every `send()` and `get()` repeats that rejected update until the
> two are staged. See [Stream Placement](#stream-placement) for the steps.

> **Tested by:** `testSetupCreatesStreamAndConsumer`, `testSetupPassesConfiguredStreamOptions`, `testSetupPassesNewStreamPolicyOptions`, `testSetupPassesNewConsumerOptions`, `testSetupPassesStreamPlacementOnCreate`, `testSetupUpdateAppliesConfiguredStreamPlacementToAnExistingStream`, `testSetupUpdatePreservesServerStreamPlacementWhenNotConfigured`, `testAutoSetupProvisionsOnFirstSendOnce`, `testAutoSetupProvisionsOnFirstGet`, `testAutoSetupDisabledByDefaultDoesNotProvisionOnSend`, `testSetupUpdatesExistingStreamMergesSubjectsAndPreservesServerConfig`, `testSetupSendsTheLiveConsumerMetadataBackWithTheServersEntries`, `testSetupSendsNoConsumerMetadataWhenTheLiveConsumerHasNone`, `testSetupSendsConsumerMetadataNamedZeroAndOneAsAMap`, `testSetupSendsAConsumerMetadataNameThatStartsWithANulByte`, `testSetupSendsNoConsumerMetadataOrDescriptionWithoutAConsumer`, `testSetupSendsTheConsumerMetadataOfTheLookupThatAnswered`, `testSetupSendsTheLiveConsumerDescriptionBack`, `testSetupSendsNoConsumerDescriptionWhenTheLiveConsumerHasNone`, Behat scenarios `Setup NATS stream with max age configuration`, `Setup command handles existing streams gracefully`, `Custom consumer name is registered in JetStream`, and `Setup again keeps the consumer metadata and the consumer description another client wrote`

#### An Application That Only Sends

When an application only sends messages to a transport that another application consumes, which Symfony Messenger
8.3 marks with `consumable: false` ([symfony/symfony#67688](https://github.com/symfony/symfony/pull/67688)), leave
`auto_setup` off for that transport (the default) and do not run `messenger:setup-transports` for it. The application
that consumes sets the stream and its consumer up. Symfony's `consumable` setting does not reach the transport, so the
transport cannot tell such an application from a worker by itself.

```yaml
# The application that only sends: auto_setup stays off, and messenger:setup-transports does not run for it.
framework:
  messenger:
    transports:
      orders:
        dsn: 'nats-jetstream://localhost/orders/orders.created'
```

```yaml
# The application that consumes: it sets the stream and its consumer up.
framework:
  messenger:
    transports:
      orders:
        dsn: 'nats-jetstream://localhost/orders/orders.created?auto_setup=true'
        options:
          consumer: 'orders-worker'
          stream_retention: 'workqueue'
```

Until the consuming application has set the stream up, a send with `auto_setup` off fails and stores nothing:
`send()` throws the client's `IDCT\NATS\Exception\JetStreamException` with code 503, `No JetStream responder for
subject orders.created (the subject is not bound to a stream, or JetStream is not enabled)` (measured on NATS 2.10.29
and 2.15.4). Set the consuming application up first.

**With `auto_setup` on**, the first `send()` of the sending application runs the same `setup()` as a worker. Besides
the stream, it creates that transport's durable consumer, named by `consumer` (`client` by default), and nothing reads
from it. Measured on NATS 2.10.29 and 2.15.4, with the consuming application's consumer named `worker` and a sending
transport without a `consumer` option:

| Retention | What happens |
|---|---|
| `workqueue` | A work-queue stream lets only one consumer read a subject. When `worker` exists, NATS refuses `client` (err_code 10100), so every `send()` fails and nothing is published. When the sender comes first, `client` takes the subjects: the worker's `setup()` and every `get()` with `auto_setup` fail with the same refusal, and the messages wait in `client`. The refusal names the consumer that reads the subjects and the ways out. Deleting a `client` that a sending application created is safe: its undelivered messages stay in the stream, and `worker` reads them. |
| `interest` | NATS accepts `client`, and nothing acknowledges on it: the stream keeps every message after `worker` has acknowledged it, until the stream's limits remove it. |
| `limits` | `client` stays, with every message pending on it. |

An application that both sends and consumes on its own consumer, as in
[Strategy B](#-strategy-b-different-consumers-any-batching), keeps `auto_setup` as it is: on an interest stream, the
consumer its first send creates is what keeps its messages until its worker first runs. A stream with interest
retention stores nothing for a consumer that does not exist yet.

The setup of a send also writes the sending transport's configuration over what the consuming application set up
(measured on NATS 2.10.29 and 2.15.4):

- **The stream's limits.** An existing stream is updated with the sending transport's stream options, and
  `stream_max_age`, `stream_max_bytes`, `stream_max_messages` and `stream_max_messages_per_subject` are always written:
  the ones the sending transport leaves unset are lifted to unlimited. After a worker's setup with `stream_max_age:
  86400`, `stream_max_messages: 1000`, `stream_max_bytes: 1048576` and `stream_max_messages_per_subject: 100`, the
  first send of a transport without them left `max_age` 0 and the other three -1.
- **The consumer's options, under a shared consumer name.** NATS takes setup's request for a consumer that exists as
  an update that replaces its options with the sending transport's. A sender with the worker's `consumer` name and
  without its consumer options turned the worker's `max_deliver` 5, `ack_wait` 60 s and `max_ack_pending` 7 into -1,
  30 s and 1000.

> **Tested by:** `testSetupNamesTheConsumerThatReadsTheWorkQueueSubjects`, `testSendWithAutoSetupNamesTheConsumerThatReadsTheWorkQueueSubjects`, `testGetWithAutoSetupNamesTheConsumerThatReadsTheWorkQueueSubjects`, `testTheWorkQueueRefusalNamesAConsumerThatReadsAnAdditionalSubject`, `testTheWorkQueueRefusalNamesAConsumerWithoutAFilterOnce`, `testTheWorkQueueRefusalNamesNeitherTheOwnConsumerNorOneOnAnotherSubject`, `testAWorkQueueRefusalWhoseConsumerListFailsNamesNoConsumer`, `testAnotherConsumerRefusalThanTheWorkQueueOneReadsNoConsumerList`, `testAMoveAndScaleRejectionReadsNoConsumerListUnlikeTheWorkQueueRefusal`, Behat scenarios `A send with auto setup next to the worker's consumer on a work-queue stream fails naming it` and `An application that only sends with auto setup off leaves the <retention> stream to the worker's consumer`

### Delayed / Scheduled Messages

**Requires NATS Server >= 2.12** with JetStream enabled, on the servers whose JetStream holds the stream. An older
server has no message schedules and ignores the setting without a word, so the transport asks that JetStream for its
API level ([ADR-44](https://github.com/nats-io/nats-architecture-and-design/blob/main/adr/ADR-44.md)), once per
connection and under `jetstream_domain` or `jetstream_api_prefix` when one is set: 2.12 reports level 2 or more,
2.11 level 1, and an older server none. Below 2, `messenger:setup-transports` fails, before it creates anything,
and so does the send of a delayed message, which that JetStream would store and never deliver. A message without a
delay is sent as always. On a leaf node the level is the hub's, whatever the leaf node's release (see
[JetStream Domains and Leaf Nodes](#jetstream-domains-and-leaf-nodes)); in a cluster the meta leader answers, with
its own level.

```text
The 'scheduled_messages' option requires NATS Server >= 2.12, but the JetStream of this account reports no API level, and message schedules need API level 2. Disable scheduled_messages or upgrade NATS.
```

When the level cannot be read, the version the connected server gave when the connection opened decides, as up to
5.12.2, and the message says why. A user who may not publish to `$JS.API.INFO` is refused at once: the client logs
an error line for the refusal, and the level is not asked again on that connection. A read that fails on the
connection, gets no answer within `request_timeout` or gets a JetStream error decides that call alone, and the next
setup or delayed send asks again. A server that gave no version, or one the transport cannot read, is then let
through, for the server to decide. Measured with a user without that permission on a NATS 2.11.17 leaf node:

```text
The 'scheduled_messages' option requires NATS Server >= 2.12, but the connected server reports 2.11.17, and the JetStream API level could not be read (The server refused the request to "$JS.hub.API.INFO": Permissions Violation for Publish to "$JS.hub.API.INFO". No responder received it. Grant this connection's user permission to publish to "$JS.hub.API.INFO"). Disable scheduled_messages or upgrade NATS.
```

> **Tested by:** `testSetupRefusesScheduledMessagesOnAServerWithoutSchedules`, `testSendRefusesToScheduleOnAServerWithoutSchedules`, `testSetupWithScheduledMessagesGoesOnWhenTheServerMaySchedule`, `testSendSchedulesOnAServerThatMaySchedule`, `testSetupWithoutScheduledMessagesDoesNotLookAtTheServersVersion`, `testSendWithoutAScheduleDoesNotLookAtTheServersVersion`, `testSetupConnectsBeforeItLooksAtTheServersVersion`, `testTheFirstDelayedSendConnectsBeforeItLooksAtTheServersVersion`, `testSetupAndADelayedSendGoOnWhenTheJetStreamHasSchedulesThoughTheConnectedServerIsOlder`, `testSetupAndADelayedSendAreRefusedWhenTheJetStreamHasNoSchedules`, `testTheApiLevelIsReadOncePerConnection`, `testARefusedReadOfTheLevelLeavesItToTheVersionOfAnOlderServer`, `testARefusedReadOfTheLevelLeavesItToTheVersionOfANewerServer`, `testALevelReadThatGetsNoAnswerLeavesThisCallToTheVersionAndIsAskedAgain`, `testALevelReadThatFailsOtherwisePropagates`, `testScheduledMessagesAskForTheApiLevelUnderTheDomainOrThePrefix`, the Behat scenario `A transport with scheduled messages on a leaf node older than 2.12 sets up and its delayed messages arrive through the hub` (`nats_leaf_node.feature`), the example `delayed-messages.php`, which CI runs on the latest and on the oldest supported server

**Not on a stream with interest retention that nothing listens on.** Such a stream stores nothing published to a
subject no consumer has interest in, and the transport's consumer reads the topic alone, so a delayed message,
published to `{topic}.delayed.{uuid}`, was dropped at once though its publish was acknowledged: with `retry_via:
copy`, a message that failed once ran once and was gone, with no failure-transport copy. NATS calls this intended
([ADR-51](https://github.com/nats-io/nats-architecture-and-design/blob/main/adr/ADR-51.md#stream-retention-interaction)).
Since 5.9.1 `messenger:setup-transports` refuses it before it creates or changes the stream, since NATS never turns
a stream's schedules off once a write turned them on, and a worker's first pull refuses it too:

```text
scheduled_messages on stream "my-stream": the stream has interest retention and no consumer has interest in "my-topic.delayed.>", so NATS would store none of the delayed messages this transport publishes there, Symfony's delayed retries included, and each would be lost. Turn scheduled_messages off (with retry_via: nak, retries wait through a NAK instead), use a stream with limits or work-queue retention, or add a durable consumer filtered on "my-topic.delayed.>" that nobody pulls from, which keeps the delayed messages until they are due.
```

A durable consumer on `{topic}.delayed.>` that nobody pulls from gives the delayed messages interest, and the
transport then goes on. Create the stream yourself first, with interest retention and the subjects `{topic}` and
`{topic}.delayed.>`, then that consumer, then run the setup, which turns the stream's schedules on. ADR-51
calls it a pinning consumer and prefers a separate work-queue stream for the schedules: the pinning consumer costs
work on a replicated stream, and the delayed messages are lost again if it is deleted. With `auto_setup: false`, a
process that only publishes does not check the stream; with `auto_setup`, its first `send()` runs the setup, which
checks it. Without `auto_setup`, the check before the first pull lets a stream or consumer list the transport's user
may not read through with one warning. The setup of `auto_setup` reads the stream before it writes it, so there a
stream the user may not read fails the setup, and with it the `get()` or `send()` that ran it, while a consumer list
the user may not read is let through with the warning (see [Permissions a Worker Needs](#permissions-a-worker-needs)).
A stream that does not exist yet is checked at the next pull, and a read that fails on the connection makes the pull
fail, as the pull's own failure would.

> **Tested by:** `testSetupRefusesScheduledMessagesOnAnInterestStreamNothingHasInterestIn`, `testSetupRefusesScheduledMessagesOnAnInterestStreamItWouldCreateWithoutCreatingIt`, `testSetupKeepsScheduledMessagesOnAnInterestStreamWithAConsumerOnTheDelayedSubjects`, `testSetupAsksForNoConsumersOnAStreamThatKeepsDelayedMessages`, `testTheFirstPullRefusesScheduledMessagesOnAnInterestStreamNothingHasInterestIn`, `testTheStreamIsCheckedOnceForAWorkerWhosePullsGoOn`, `testAStreamThatCannotBeReadIsLetThroughWithOneWarning`, `testWithAutoSetupAStreamThatCannotBeReadFailsTheSetupBeforeThePull`, `testWithAutoSetupTheFirstSendFailsTheSetupOnAStreamThatCannotBeRead`, `testWithAutoSetupAConsumerListThatCannotBeReadIsLetThroughWithOneWarning`, `testWithoutAutoSetupASendChecksNoStream`, `testWithoutScheduledMessagesAPullChecksNothing`, the Behat scenarios `scheduled_messages on an interest stream nothing has interest in the delayed subjects of is refused` and `Delayed messages on an interest stream are delivered while a consumer has interest in the delayed subjects` (`nats_delayed.feature`), the example `delayed-messages.php`

Enable `scheduled_messages` in the DSN to use Symfony's `DelayStamp` for deferred delivery:

```yaml
framework:
  messenger:
    transports:
      nats_transport:
        dsn: 'nats-jetstream://localhost/my-stream/my-topic?scheduled_messages=true'
```

Then dispatch messages with a delay:

```php
use Symfony\Component\Messenger\Stamp\DelayStamp;

// Deliver after 30 seconds
$bus->dispatch(new MyMessage(), [new DelayStamp(30000)]);
```

> **Tested by:** `testSendWithDelayStampPublishesToDelayedSubjectWithScheduleHeaders`, `testSendDelayedMessageSchedulesAtRequestedDelay`, `testSendDelayedMessageNeverSchedulesBeforeRequestedDelay`, `testReadmeScheduledMessagesDsnEnablesFeature`, Behat scenarios `Delayed messages are delivered after the scheduled time` and `Delayed messages are not available to the consumer before the scheduled time`

When `scheduled_messages` is enabled and a `DelayStamp` is present:
- The message is published to a `{topic}.delayed.{uuid}` subject with `Nats-Schedule` and `Nats-Schedule-Target` headers
- The stream is created with an additional `{topic}.delayed.>` subject and `allow_msg_schedules` enabled
- NATS holds the message and delivers it to the original topic at the scheduled time
- The consumer processes it like any other message

The `DelayStamp` delay (milliseconds) maps onto a NATS `@at` schedule, which has **whole-second
resolution**. The delay is rounded **up** to the next whole second, so a message is never delivered
*before* the requested delay elapses (it may arrive up to ~1 second later); a sub-second delay therefore
schedules at the next whole second rather than firing immediately.

**A delay must stay at least a second below `stream_max_age`.** A waiting delayed message is a message of the
stream, so the stream's limits apply to it as to any other: once it is `stream_max_age` old the server removes it,
and a schedule due later never fires
([ADR-51](https://github.com/nats-io/nats-architecture-and-design/blob/main/adr/ADR-51.md#stream-retention-interaction)).
Its publish was acknowledged, so up to 5.18.1 such a message was lost without an error or a log line. As the delay is
rounded up to a whole second, the transport compares the delay itself with `stream_max_age` less a second (with
`stream_max_age: 3`, 2000 ms fits and 2001 ms does not), and the send of an application's own delayed message that
does not fit throws, before anything is published:

```text
Stream "my-stream", subject "my-topic": the delayed message was not sent, as its delay of 172800000 ms does not fit stream_max_age (86400 s). A delayed message waits in the stream, which removes it once it is 86400 s old, before it is due. The longest delay that fits is 86399000 ms (stream_max_age less a second, as the delay is rounded up to a whole second). Send it with a shorter delay or set a longer stream_max_age.
```

Symfony's retry copy is not refused: the worker would stop with the delivery unsettled, and NATS would redeliver it
with a higher retry count, so a longer delay, refused again. It waits `stream_max_age` less a second instead, as a
retry strategy's `max_delay` of that value would make it, and the first such retry of a worker logs a warning. Give
the strategy that `max_delay` (86399000 with `stream_max_age: 86400`). With `stream_max_age: 1` no delay fits, and the
copy is published at once.

```text
Stream "my-stream", subject "my-topic": Symfony's retry asked for a delay of 172800000 ms, longer than a delayed message can wait with stream_max_age (86400 s): the stream removes it once it is 86400 s old, before it is due. The retry waits 86399000 ms instead (stream_max_age less a second). Give the retry strategy a max_delay of at most 86399000 ms.
```

The check reads the `stream_max_age` option, not the live stream. `setup()` writes the option to the stream, but a
stream another configuration set up, or one changed by hand, may keep its messages for another time. The other
limits can remove a waiting delayed message before it is due too: `stream_max_messages`, and `stream_max_bytes` with
`stream_discard: old`; nothing checks for them. The due time is read from the sending machine's clock, so a clock
ahead of the server's makes the wait that much longer.

> **Tested by:** `testAnApplicationsDelayedMessageTheStreamWouldNotKeepIsRefused`, `testADelayedMessageTheStreamKeepsIsScheduledAsAsked`, `testWithoutAMaxAgeOrWithoutSchedulesADelayIsSentAsBefore`, `testRetriesTheStreamWouldNotKeepAreCutToTheLongestDelayThatFitsWithOneWarning`, `testWithAMaxAgeOfOneSecondARetryIsPublishedAtOnceWithOneWarning`, `testARetryTheStreamKeepsIsScheduledAsAskedWithoutAWarning`, `testWithoutALoggerARetryTheStreamWouldNotKeepIsStillCut`, the Behat scenarios `A delayed message longer than the stream keeps it is refused, and nothing is stored`, `Delayed messages at the longest delay the stream keeps arrive` (`nats_delayed.feature`) and `With scheduled_messages a retry copy longer than stream_max_age waits stream_max_age less a second` (`nats_retry_copy.feature`), the example `delayed-messages.php`

When `scheduled_messages` is disabled (the default), any `DelayStamp` on the envelope is silently ignored and messages are published immediately. That includes the `DelayStamp` Symfony's retry adds, so retries run back to back, unless the transport has `retry_via: nak` (see [Retry Handler Behavior](#retry-handler-behavior)).

### Stream Monitoring

View stream and consumer information:

```bash
# List streams
nats stream list

# View stream info
nats stream info my-stream

# List consumers
nats consumer list my-stream

# View consumer info
nats consumer info my-stream my-consumer

# View message count, as messenger:stats shows it: num_pending (not delivered to a worker yet) plus
# num_ack_pending (delivered, not acknowledged yet)
nats consumer info my-stream my-consumer --json | jq '.num_pending + .num_ack_pending'
```

### Manual Message Operations

```php
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

// Get message count
$count = $transport->getMessageCount();

// Check if messages are pending
if ($count > 0) {
    echo "Pending messages: $count";
}
```

`getMessageCount()`, which `messenger:stats` shows, returns 0 when NATS cannot be reached or refuses the login, the
same as for an empty queue, so during an outage, or with a wrong password or seed, the queue reads as empty there, where
`send()` and `get()` raise the error. Without `reconnect: true` it gives up after a single connection attempt (about 6
seconds for a refused connection, see [Connection Timeout](#connection-timeout)). With it the client's attempt loop runs
first: about 109 seconds for a refused connection at the default attempts, and about 43 seconds for a seed on a server that
sends no nonce. A login the server itself refuses returns at once in both modes. Monitor the connection itself, or the
stream with the `nats` CLI, rather than reading a 0 as "nothing to do".

Nothing waits for a plain ACK, so for a moment after `ack()` returned the count can still include that message. With
`ack_sync` the server has applied the acknowledgement when `ack()` returns.

> **Tested by:** `testGetMessageCountReturnsConsumerPendingMessages`, `testGetMessageCountFallsBackToStreamState`, `testGetMessageCountReturnsZeroWhenLookupsFail`, `testGetMessageCountSumsAckPendingAndPending`, `testMessageCountThatCannotConnectDialsOnceAndReturnsZero`, `testMessageCountOfALoginTheServerRefusesDialsOnceAndReturnsZero`, the Behat scenarios `A seed the server does not know is refused by the server` and `A JWT with another user's seed is refused by the server`. The timings were measured by hand.

## Troubleshooting

### Connection Issues

**Error: "Connection refused"**
```bash
# Check NATS is running
nats-server --js

# Verify host and port
nats-jetstream://localhost:4222/stream/topic
```

> **Tested by:** Behat scenario `Setup command fails gracefully when NATS is unavailable`

**Error: "Stream not found"**
```bash
# Run setup command to create stream
symfony console messenger:setup-transports nats_transport
```

> **Tested by:** `testSetupCreatesStreamAndConsumer`, `testSetupUpdatesStreamWhenItAlreadyExists`, Behat scenarios `Setup NATS stream with max age configuration` and `Setup command handles existing streams gracefully`

**Error: "Cannot pull from NATS stream ...: the subscription limit was exceeded"**

The connection may hold only one subscription, and the transport needs two. Raise the server's `max_subscriptions`,
or the account's or user's subscription limit, to at least two (see [Subscription Limits](#subscription-limits)).

> **Tested by:** `testAtALimitOfOneThePullFailsWithATransportExceptionNamingTheLimit`, `testAtALimitOfTwoPullsDeliverAndAcknowledge`

**Error: "Cannot pull from NATS stream ... Grant the worker permission to publish to ..."**

The worker's NATS user may not pull from the consumer: let it publish to the subject the message names,
`$JS.API.CONSUMER.MSG.NEXT.<stream>.<consumer>` (see [Permissions a Worker Needs](#permissions-a-worker-needs)).

> **Tested by:** `testPullRefusedForLackOfPermissionFailsWithATransportExceptionAndLeavesTheUsualIdleCheck`, Behat scenario `A worker whose user may not pull stops with the permission it needs`

**Error: "Cannot pull from NATS stream ...: for ... s every pull got no responders (503), though consumer info finds the consumer, so nothing serves ..."**

Every pull of the worker met no responders for three times `request_timeout`, while consumer info found the
consumer: nothing serves the pull subject the message names, though the consumer exists. The cause measured is an
account import of the JetStream API (`jetstream_api_prefix`) that covers consumer info but not `CONSUMER.MSG.NEXT`:
import that subject too (see [JetStream Domains and Leaf Nodes](#jetstream-domains-and-leaf-nodes)). A subject
mapping or a partial export on the account that holds the stream may give the same answers. A change of the
consumer's leader gives the same 503 for a moment, which is why the worker waits that long before it stops (#216).

> **Tested by:** `testPullsWhoseQuestionFindsTheConsumerStopTheWorkerOnceTheyLastThreeTimesTheRequestTimeout`, Behat scenario `A worker whose account imports the JetStream API without the pull subject stops naming that subject`

**Error: "Reconnect attempts exhausted"**

With [`reconnect: true`](#automatic-reconnect) the client's recovery of a lost connection gave up after
`max_reconnect_attempts`, and the operation that reports it ran the client's attempt loop inside the call. The
outage outlasted one recovery cycle: raise `max_reconnect_attempts` for longer outages (the client's default of
10 covers about 109 s against a server that refuses connections), or leave the option off to fail fast and let
the process supervisor restart the worker. The logger shows the attempts at warning level and, when
acknowledgements were buffered during the outage, the discard at error level (see [Logging](#logging)).

With a seed on a server that sends no nonce it is not an outage, and raising the option only makes it take longer: the client
retried a login that cannot work, and the cause is the previous exception, `NKey authentication requires server nonce from
INFO`. See [NKey Authentication](#nkey-authentication).

> **Tested by:** `testAReconnectThatGivesUpWithABufferedAcknowledgementIsReportedToTheLoggerAndTheNextOperationFails`

**Error: "TLS upgrade requested but no TLS context was configured at connect time"**

On a cluster that requires TLS, the client dialled a server it learned from the cluster without TLS, because
only the `nats-jetstream+tls://` scheme asked for it. Set `tls_required: true` as well (see
[TLS on a Cluster](#tls-on-a-cluster)).

**Error: "replicas > 1 not supported in non-clustered mode"**

`stream_replicas` above 1 needs a JetStream cluster; on a standalone server leave it at 1 (see
[High Availability](#high-availability)).

### Message Processing Issues

**Messages not being consumed**
```bash
# Check consumer exists
nats consumer list my-stream

# View consumer status
nats consumer info my-stream my-consumer

# See what the consumer is doing: run it twice, a few seconds apart
nats consumer info my-stream my-consumer --json | jq '{num_pending, num_ack_pending, num_redelivered, num_waiting, delivered, ack_floor}'
```

How to read the last command:

- `num_pending` above 0, `num_waiting` 0 and `delivered` the same in both runs: no worker is running, or each one is
  still in a handler.
- `num_waiting` 0 alone is no fault: it is also 0 while healthy workers go through a backlog.
- `num_pending` and `num_waiting` both above 0 and `delivered` standing still: workers pull and NATS holds the messages
  back. Either `num_ack_pending` has reached the consumer's `max_ack_pending`, or the consumer is paused
  (`nats consumer pause`, NATS 2.11 and later).
- `num_redelivered` counts messages delivered more than once and not acknowledged yet. They come from a NAK
  (`retry_via: nak`, `retry_handler: nats`), a handler that outlasts `ack_wait`, or a worker that died. With the default
  retries it stays 0 when a handler fails: look in the worker's log and the failure transport.

> **Tested by:** `testNoConsumerInfoCommandReadsAStateKey` (no `jq` filter of a consumer command reads a `state` key).
> The readings were measured by hand on nats-server 2.15.3 and 2.10.29, the paused consumer on 2.15.3 only.

**Messages stuck in pending**
```bash
# Check handler is not throwing exceptions
# Verify handler implementation
# Check application logs for errors
```

## Architecture

The bridge consists of two main components, wired into the framework by a thin bundle:

### IDCTNatsMessengerBundle
- Registers `NatsTransportFactory` and the `IgbinarySerializer` service in the application container
- Hands the application's `logger` service to the factory, under Monolog's `messenger` channel
- Registers `AddUnrecoverableFailureStampListener`, which tells nats mode whether every handler of a failed message
  failed for good
- Auto-enabled by Symfony Flex; no semantic configuration

### NatsTransportFactory
- Handles DSN scheme detection (`nats-jetstream://`)
- Creates `NatsTransport` instances, handing them its optional PSR-3 logger for the NATS client and the transport's warning in nats mode
- Validates configuration

### NatsTransport
- Implements Symfony's `TransportInterface`, `MessageCountAwareInterface`, `SetupableTransportInterface`, `KeepaliveReceiverInterface`, `CloseableTransportInterface` and `ListableReceiverInterface`
- Manages stream and consumer connections: dials again itself after a lost connection, or leaves the recovery to
  the NATS client with `reconnect: true`
- Handles message serialization via a pluggable `SerializerInterface` (igbinary when constructed directly without one)
- Supports batching and explicit acknowledgment

## Performance Tips

1. **Choose appropriate batching**
   - Start with `batching: 5` for balanced performance
   - Increase to 20+ for high throughput workloads
   - Use 1 for strict low-latency requirements

2. **Set reasonable timeouts**
   - `max_batch_timeout: 0.5` for responsive systems
   - `max_batch_timeout: 2.0` for background jobs
   - `connection_timeout: 1.0` for local/regional deployments
   - `connection_timeout: 3.0+` for cross-region or high-latency networks

3. **Use appropriate replicas**
   - `stream_replicas: 1` for development
   - `stream_replicas: 3` for production, on a JetStream cluster (see [Using a NATS Cluster](#using-a-nats-cluster))

4. **Monitor performance**
   - Use `getMessageCount()` to track queue depth
   - Monitor handler execution time
   - Watch for stuck messages

## Security Considerations

### ⚠️ Deserialization of Untrusted Data

The default `IgbinarySerializer` (and any serializer extending `AbstractEnveloperSerializer`) deserializes raw message payloads from NATS into PHP objects. PHP object unserialization is a [well-known attack vector](https://owasp.org/Top10/A08_2021-Software_and_Data_Integrity_Failures/) - a crafted payload can trigger arbitrary code execution via magic methods (`__wakeup`, `__destruct`, etc.).

> **⚠️ PhpSerializer fallback:** when no serializer is configured **and `ext-igbinary` is not installed**, the transport automatically falls back to Symfony's `PhpSerializer`, which uses native `unserialize()` - the **same** untrusted-deserialization (object injection) risk as igbinary, not a safer alternative. The transport emits an `E_USER_WARNING` when this happens. Do not rely on the fallback in production: either install `ext-igbinary` or explicitly configure a serializer (ideally a safe-format one, per below).

**If your NATS topics are not fully trusted** (e.g. shared infrastructure, external publishers), you should:
- Implement a custom serializer that uses a safe format (JSON, Protobuf) instead of PHP object serialization
- Add message-level authentication (e.g. HMAC signatures) to verify publisher identity before deserializing
- Restrict NATS topic publish permissions via ACLs so only trusted services can publish

The type check (`instanceof Envelope`) happens *after* deserialization, which is too late to prevent exploitation.

### Stream-Exists Detection During Setup

During `setup()`, if `createStream` fails the transport detects a pre-existing stream **deterministically** by querying JetStream stream info: a `404` means the stream is absent (so the creation error was genuine and is rethrown), while a successful lookup means the stream exists (so it is updated, reusing the fetched configuration). This relies on the JetStream stream-info API rather than matching server-specific conflict strings (`"already in use"` / `"already exists"`), whose wording varies across NATS versions.

If you experience unexpected behavior during stream setup, confirm the stream can be queried via JetStream stream-info APIs and review the exact error returned by your NATS server version.

### Publish Response Validation

On `send()`, the transport awaits the JetStream publish acknowledgement returned by the client's `publish()` call. The client validates that acknowledgement and raises a `JetStreamException` if JetStream reports an error or returns an empty/malformed response, so a proxy or protocol misconfiguration fails closed instead of silently accepting an invalid publish acknowledgement.

### General Recommendations

1. **Authentication**
   - Prefer environment variables or explicit options for credentials over hard-coded DSNs
   - If you use credentials in a DSN, avoid logging the full DSN because it may expose secrets
   - Store credentials in environment variables
   - Never commit credentials to version control

2. **Message Encryption**
   - Encrypt sensitive data before dispatching
   - NATS can be configured with TLS for transit encryption
   - Implement application-level encryption for sensitive payloads

3. **Access Control**
   - Restrict stream/consumer creation to authorized users
   - Use NATS access control lists (ACLs) for fine-grained permissions
   - Audit stream operations

## Contributing

Contributions are welcome! Please ensure:
- Every modification runs the relevant verification commands before it is considered done
- Minimum verification for PHP changes: `composer test`
- All tests pass: `composer test:unit`
- Code coverage remains above 90%
- New features include corresponding tests
- Documentation is updated
- Functional tests pass: `composer test:functional` (if applicable)
- `docs/TESTS.md` is kept up to date when tests are added, removed, or renamed
- Each release has an entry in `docs/CHANGELOG.md` following [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) format
- When a contributor's PR is merged or its features are adapted, a description is added to `docs/PRs/`

### Quick Development Workflow

```bash
# 1. Run static analysis and the default unit suite after each modification
composer test

# 2. Set up functional tests (first time only)
composer test:functional:setup

# 3. Start NATS for functional tests
composer nats:start

# 4. Run functional tests
composer test:functional

# 5. Clean up
composer nats:stop
```

## License

MIT License - see LICENSE file for details

## Support

For issues, questions, or suggestions:
1. Check the [troubleshooting](#troubleshooting) section
2. Check existing issues on GitHub
3. Create a new issue with detailed information
