<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Options;

use IDCT\NATS\Auth\NkeySeedSigner;
use IDCT\NATS\Auth\NonceSignerInterface;
use IDCT\NATS\Connection\NatsOptions;
use IDCT\NATS\Core\NatsClient;
use IDCT\NATS\Exception\JetStreamException;
use IDCT\NATS\Exception\NatsException;
use IDCT\NATS\JetStream\Enum\DiscardPolicy;
use IDCT\NATS\JetStream\Enum\ReplayPolicy;
use IDCT\NATS\JetStream\Enum\RetentionPolicy;
use IDCT\NATS\JetStream\Enum\StorageBackend;
use IDCT\NATS\JetStream\JetStreamApi;
use IDCT\NatsMessenger\TypeCoercion;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Parses a NATS JetStream DSN and merges transport options to produce an immutable
 * {@see NatsTransportConfiguration}.
 *
 * Responsible for:
 * - Parsing the DSN into host, port, path (stream/topic), query params, and credentials.
 * - Merging options with precedence: method params > DSN query params > defaults.
 * - Validating all option values (positive numbers, non-empty strings, etc.).
 * - Creating a pre-configured {@see NatsClient} with TLS and auth settings.
 *
 * DSN format: nats-jetstream://[user:pass@]host[:port]/stream/topic[?option=value&...]
 */
final class NatsTransportConfigurationBuilder
{
    /** Default NATS server port when not specified in DSN. */
    private const DEFAULT_NATS_PORT = 4222;

    /** Longest stream description NATS accepts. */
    private const MAX_STREAM_DESCRIPTION_LENGTH = 4096;

    /** The prefix of the metadata names NATS writes itself, such as `_nats.ver` (JSServerVersionMetadataKey). */
    private const RESERVED_METADATA_PREFIX = '_nats.';

    /** The most a stream's metadata may take, its names and values together (nats-server's JSMaxMetadataLen). */
    private const MAX_METADATA_SIZE = 131072;

    /** Added by Symfony's FrameworkBundle to the options of every transport it creates. */
    private const TRANSPORT_NAME_OPTION = 'transport_name';

    /**
     * The tag of the services the nonce_signer option can name. The bundle gives it to every service that implements
     * {@see NonceSignerInterface} and hands the transport factory a locator of the services that have it.
     */
    public const NONCE_SIGNER_TAG = 'idct_nats_messenger.nonce_signer';

    /** The refusal of a signer from nkey_seed next to a username, a password or a token. */
    private const NKEY_SEED_STANDS_ALONE = 'The nkey_seed option cannot be combined with a username, password or token, from the '
        . 'DSN or the options: a server with NKey users would log the connection in with the NKey and ignore them, even wrong '
        . 'ones, and on a server that sends no nonce the client would refuse the login, as there is nothing to sign. Remove '
        . 'them, or remove the seed.';

    /** The refusal of a signer from nonce_signer next to a seed, a username, a password or a token. */
    private const NONCE_SIGNER_STANDS_ALONE = 'The nonce_signer option cannot be combined with nkey_seed, a username, password '
        . 'or token, from the DSN or the options: nkey_seed would be a second signer, and a server with NKey users would log '
        . 'the connection in with the NKey and ignore a username, password or token, even wrong ones. Remove them, or remove '
        . 'nonce_signer.';

    /**
     * Default option values.
     *
     * Every recognized {@see TransportOption} must have an entry here. These defaults
     * are the lowest-priority layer in the merge: method options > DSN query > these defaults.
     *
     * @var array<string, mixed>
     */
    private const DEFAULT_OPTIONS = [
        TransportOption::CONSUMER->value => 'client',
        TransportOption::WITHOUT_CONSUMER->value => false,
        TransportOption::BATCHING->value => 1,
        TransportOption::MAX_BATCH_TIMEOUT->value => 1,
        TransportOption::CONNECTION_TIMEOUT->value => 1,
        TransportOption::PING_AFTER_IDLE->value => 30,
        // The client's own default, so a transport that does not set it behaves as before the option existed.
        TransportOption::REQUEST_TIMEOUT->value => 10,
        TransportOption::RECONNECT->value => false,
        TransportOption::MAX_RECONNECT_ATTEMPTS->value => null,
        TransportOption::RESEND_ON_RECONNECT->value => false,
        // null for both: the JetStream API of the connection's own account, under $JS.API.
        TransportOption::JETSTREAM_DOMAIN->value => null,
        TransportOption::JETSTREAM_API_PREFIX->value => null,
        // null keeps the client's own inbox prefix, _INBOX.
        TransportOption::INBOX_PREFIX->value => null,
        TransportOption::MAX_ACK_PENDING->value => null,
        TransportOption::INACTIVE_THRESHOLD->value => null,
        TransportOption::REPLAY_POLICY->value => null,
        TransportOption::STREAM_MAX_AGE->value => 0,
        TransportOption::STREAM_MAX_BYTES->value => null,
        TransportOption::STREAM_MAX_MESSAGES->value => null,
        TransportOption::STREAM_MAX_MESSAGES_PER_SUBJECT->value => null,
        TransportOption::STREAM_MAX_MESSAGE_SIZE->value => null,
        TransportOption::STREAM_MAX_CONSUMERS->value => null,
        TransportOption::STREAM_STORAGE->value => StorageBackend::File->value,
        TransportOption::STREAM_REPLICAS->value => null,
        TransportOption::STREAM_RETENTION->value => null,
        TransportOption::STREAM_DISCARD->value => null,
        TransportOption::STREAM_DUPLICATE_WINDOW->value => null,
        TransportOption::STREAM_COMPRESSION->value => null,
        TransportOption::STREAM_DESCRIPTION->value => null,
        TransportOption::STREAM_DENY_DELETE->value => null,
        TransportOption::STREAM_DENY_PURGE->value => null,
        TransportOption::STREAM_ALLOW_DIRECT->value => null,
        TransportOption::STREAM_ALLOW_ROLLUP_HEADERS->value => null,
        TransportOption::STREAM_PLACEMENT_CLUSTER->value => null,
        TransportOption::STREAM_PLACEMENT_TAGS->value => null,
        TransportOption::STREAM_METADATA->value => null,
        TransportOption::ADDITIONAL_SUBJECTS->value => null,
        TransportOption::RETRY_HANDLER->value => RetryHandler::SYMFONY->value,
        // null reads as 'copy' in symfony mode, and lets the builder tell a value someone set from the default.
        TransportOption::RETRY_VIA->value => null,
        TransportOption::NAK_DELAY->value => 0,
        TransportOption::ACK_WAIT->value => null,
        TransportOption::MAX_DELIVER->value => null,
        TransportOption::BACKOFF->value => null,
        TransportOption::SCHEDULED_MESSAGES->value => false,
        TransportOption::ACK_SYNC->value => false,
        TransportOption::DEDUPLICATE->value => false,
        TransportOption::AUTO_SETUP->value => false,
        TransportOption::TLS_REQUIRED->value => false,
        TransportOption::TLS_HANDSHAKE_FIRST->value => false,
        TransportOption::TLS_CA_FILE->value => null,
        TransportOption::TLS_CERT_FILE->value => null,
        TransportOption::TLS_KEY_FILE->value => null,
        TransportOption::TLS_KEY_PASSPHRASE->value => null,
        TransportOption::TLS_PEER_NAME->value => null,
        TransportOption::TLS_VERIFY_PEER->value => true,
        TransportOption::TOKEN->value => null,
        TransportOption::JWT->value => null,
        TransportOption::NKEY->value => null,
        TransportOption::NKEY_SEED->value => null,
        TransportOption::CREDS_FILE->value => null,
        TransportOption::USERNAME->value => null,
        TransportOption::PASSWORD->value => null,
        TransportOption::NONCE_SIGNER->value => null,
    ];

    /**
     * Builds an immutable transport configuration from a DSN and option overrides.
     *
     * Option precedence is: method options > DSN query params > defaults.
     *
     * The logger, when given, is the client's: it writes the connection's lifecycle at info level and its errors at
     * error level, among them the report of acknowledgements buffered during an outage that a reconnect which gave
     * up discarded. Without one those go nowhere.
     *
     * The nonce signers, when given, are the services the nonce_signer option can name, by their ids: the bundle hands
     * the factory a locator of the services tagged {@see self::NONCE_SIGNER_TAG}. Without them a transport that names
     * one is refused.
     *
     * @param array<string, mixed> $options
     */
    public function build(#[\SensitiveParameter] string $dsn, #[\SensitiveParameter] array $options = [], ?LoggerInterface $logger = null, ?ContainerInterface $nonceSigners = null): NatsTransportConfiguration
    {
        $components = $this->parseDsn($dsn);
        $configuration = $this->buildConfiguration($components, $options);

        [$streamName, $topic] = $this->parseStreamAndTopic($components);
        $this->assertAdditionalSubjectsAreUsable($topic, $configuration);

        $scheme = $this->resolveTransportScheme(TypeCoercion::stringValue($components['scheme'] ?? 'nats', 'nats'));
        $host = $this->requiredString($components, 'host');
        $port = TypeCoercion::intValue($components['port'] ?? self::DEFAULT_NATS_PORT, self::DEFAULT_NATS_PORT);
        $server = sprintf('%s://%s:%d', $scheme, $host, $port);

        // max_reconnect_attempts and inbox_prefix are forwarded only when configured so that the client's own
        // defaults apply otherwise; repeating those defaults here would silently diverge from the client over time.
        $clientArguments = [
            'reconnectEnabled' => $this->toBool($configuration[TransportOption::RECONNECT->value]),
            // A send() with a Nats-Msg-Id writes its frame once more on the connection the client's recovery made
            // when the server that took it went away before its PubAck (client 2.28.0, #249). Validated to come
            // with reconnect: true.
            'resendJetStreamPublishOnReconnect' => $this->toBool($configuration[TransportOption::RESEND_ON_RECONNECT->value]),
        ];
        $maxReconnectAttempts = $configuration[TransportOption::MAX_RECONNECT_ATTEMPTS->value] ?? null;
        if ($maxReconnectAttempts !== null) {
            $clientArguments['maxReconnectAttempts'] = TypeCoercion::intValue($maxReconnectAttempts);
        }

        // The prefix of every inbox the client subscribes to: the request inbox and, from client 2.39.1, the pull inbox
        // (#195). Checked and trimmed by assertInboxPrefix().
        $inboxPrefix = $configuration[TransportOption::INBOX_PREFIX->value] ?? null;
        if ($inboxPrefix !== null) {
            $clientArguments['inboxPrefix'] = TypeCoercion::stringValue($inboxPrefix);
        }

        $nkeySigner = $this->resolveNonceSigner($configuration, $nonceSigners) ?? $this->resolveNkeySigner($configuration);
        // Nothing reads the seed after this, and the option map stays with the transport for its lifetime, where a dump would
        // print it as text.
        unset($configuration[TransportOption::NKEY_SEED->value]);
        $token = $this->toNullableString($configuration[TransportOption::TOKEN->value]);
        $username = $this->resolveCredential($components, $configuration, TransportOption::USERNAME, 'user');
        $password = $this->resolveCredential($components, $configuration, TransportOption::PASSWORD, 'pass');
        $this->assertSeedStandsAlone($nkeySigner, $username, $password, $token);
        $credentialsFile = $this->resolveCredentialsFile($configuration, $nkeySigner, $username, $password, $token);

        $client = new NatsClient(new NatsOptions(
            ...$clientArguments,
            servers: [$server],
            connectTimeoutMs: max(1, TypeCoercion::secondsToMs($configuration[TransportOption::CONNECTION_TIMEOUT->value] ?? null, 1.0)),
            // How long a request waits for the server's reply: the publish acknowledgement of send(), an
            // ack_sync ACK, and the JetStream API calls of setup() and getMessageCount().
            requestTimeoutMs: max(1, TypeCoercion::secondsToMs($configuration[TransportOption::REQUEST_TIMEOUT->value] ?? null, 10.0)),
            pedantic: false,
            tlsRequired: $this->toBool($configuration[TransportOption::TLS_REQUIRED->value]),
            tlsHandshakeFirst: $this->toBool($configuration[TransportOption::TLS_HANDSHAKE_FIRST->value]),
            tlsCaFile: $this->toNullableString($configuration[TransportOption::TLS_CA_FILE->value]),
            tlsCertFile: $this->toNullableString($configuration[TransportOption::TLS_CERT_FILE->value]),
            tlsKeyFile: $this->toNullableString($configuration[TransportOption::TLS_KEY_FILE->value]),
            tlsKeyPassphrase: $this->toNullableString($configuration[TransportOption::TLS_KEY_PASSPHRASE->value]),
            tlsPeerName: $this->toNullableString($configuration[TransportOption::TLS_PEER_NAME->value]),
            // Unlike the other boolean options, this one defaults to true, so a value the coercion does not
            // recognize has to keep it on: only false, 0, no or off turns peer verification off. Any other
            // value, an empty one included, used to turn it off without a word (#42).
            tlsVerifyPeer: TypeCoercion::boolValue($configuration[TransportOption::TLS_VERIFY_PEER->value], true),
            token: $token,
            username: $username,
            password: $password,
            jwt: $this->resolveJwt($configuration, $nkeySigner),
            nkey: $this->resolveNkey($configuration, $nkeySigner),
            // With creds_file the client asks the file for the JWT on every connect, and signs with the seed of that read.
            nonceSigner: $credentialsFile ?? $nkeySigner,
            jwtProvider: $credentialsFile === null ? null : $credentialsFile->jwt(...),
            logger: $logger,
        ));

        return new NatsTransportConfiguration(
            topic: $topic,
            streamName: $streamName,
            client: $client,
            options: $configuration,
            natsRetryHandlerEnabled: $configuration[TransportOption::RETRY_HANDLER->value] === RetryHandler::NATS->value,
            scheduledMessagesEnabled: $this->toBool($configuration[TransportOption::SCHEDULED_MESSAGES->value]),
            ackSyncEnabled: $this->toBool($configuration[TransportOption::ACK_SYNC->value]),
            deduplicationEnabled: $this->toBool($configuration[TransportOption::DEDUPLICATE->value]),
            autoSetupEnabled: $this->toBool($configuration[TransportOption::AUTO_SETUP->value]),
            credentialsFile: $credentialsFile,
            withoutConsumer: $this->toBool($configuration[TransportOption::WITHOUT_CONSUMER->value]),
        );
    }

    /**
     * Parses and validates DSN structure.
     *
     * @return array<string, mixed>
     */
    private function parseDsn(#[\SensitiveParameter] string $dsn): array
    {
        // A single gate for both structural failures: parse_url() returns false on a seriously
        // malformed DSN, and a hostless URL (e.g. "nats:///stream/topic") has no 'host'. Both are
        // equally invalid, so they share one throw - splitting them into two guards with the identical
        // message would be redundant (each masks the other, leaving an undetectable equivalent mutant).
        $components = parse_url($dsn);
        if (!is_array($components) || !isset($components['host'])) {
            throw new InvalidArgumentException('The given NATS DSN is invalid.');
        }

        return $components;
    }

    /**
     * Extracts stream and topic from DSN path (/stream/topic).
     *
     * @param array<string, mixed> $components
     * @return array{0: string, 1: string}
     */
    private function parseStreamAndTopic(#[\SensitiveParameter] array $components): array
    {
        if (!isset($components['path'])) {
            throw new InvalidArgumentException('NATS Stream name not provided.');
        }

        // A valid path is exactly two non-empty slash-separated tokens (/stream/topic). Coercing a
        // non-string/empty path to '' lets this single check reject every malformed path - missing,
        // too few or too many segments, or an empty token: trim() takes the slashes off both ends, so
        // an empty token can only sit between two slashes, which makes a third segment.
        $path = is_string($components['path']) ? $components['path'] : '';
        $pathParts = explode('/', trim($path, '/'));
        if (count($pathParts) !== 2) {
            throw new InvalidArgumentException('NATS DSN must contain both stream name and topic name (format: /stream/topic).');
        }

        $this->validateNatsName($pathParts[0], 'stream');
        $this->validateNatsName($pathParts[1], 'topic');

        return [$pathParts[0], $pathParts[1]];
    }

    /**
     * Validates stream and topic path segments.
     *
     * Stream names remain strict identifiers. Topic names allow standard dotted NATS
     * subject tokens, but still reject wildcards, spaces, and empty tokens.
     *
     * @param string $name  The name to validate
     * @param string $label Human-readable label for error messages ('stream' or 'topic')
     *
     * @throws InvalidArgumentException If the name contains disallowed characters
     */
    private function validateNatsName(#[\SensitiveParameter] string $name, string $label): void
    {
        $pattern = $label === 'topic'
            ? '/^[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*$/'
            : '/^[a-zA-Z0-9_-]+$/';

        if (preg_match($pattern, $name) !== 1) {
            $allowedCharacters = $label === 'topic'
                ? 'Only dot-separated subject tokens containing alphanumeric characters, hyphens, and underscores are allowed.'
                : 'Only alphanumeric characters, hyphens, and underscores are allowed.';

            throw new InvalidArgumentException(sprintf(
                'NATS %s name%s contains invalid characters. %s',
                $label,
                $this->quotedIfPlain($name, '"'),
                $allowedCharacters,
            ));
        }
    }

    /**
     * Resolves retry_via: null when it is not set, which reads as {@see RetryVia::COPY} in symfony mode.
     *
     * Any value is refused with {@see RetryHandler::NATS}, 'copy' included: NATS redelivers every failed message there
     * and Symfony's retry strategy has no effect, so there is no Symfony retry for the option to route.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     *
     * @throws InvalidArgumentException When the value is unknown, or set with retry_handler 'nats'.
     */
    private function resolveRetryVia(#[\SensitiveParameter] array $configuration, RetryHandler $retryHandler): ?RetryVia
    {
        $value = $configuration[TransportOption::RETRY_VIA->value] ?? null;
        if ($value === null) {
            return null;
        }

        $retryVia = RetryVia::tryFrom(TypeCoercion::stringValue($value));
        if ($retryVia === null) {
            throw new InvalidArgumentException(sprintf(
                "Invalid retry_via option%s. Allowed values are 'copy' or 'nak'.",
                $this->quotedIfPlain(TypeCoercion::stringValue($value)),
            ));
        }

        if ($retryHandler === RetryHandler::NATS) {
            throw new InvalidArgumentException(
                "The retry_via option needs retry_handler 'symfony': with retry_handler 'nats', NATS redelivers every failed"
                . " message and Symfony's retry strategy has no effect."
            );
        }

        return $retryVia;
    }

    /**
     * Refuses, with retry_via 'nak', the two options that would change the delay Symfony's retry strategy computed.
     *
     * Only nats mode's NAKs read nak_delay, so it would never apply, although its name suggests it times the NAK
     * retries. backoff makes NATS lengthen every NAK that carries a delay by backoff[n] - backoff[0], where n counts
     * the deliveries before (measured on nats-server 2.10.29 and 2.15.1: 0.50, 1.50 and 2.50 s for a 0.5 s delay
     * with backoff 1, 2 and 3 s), and replaces ack_wait with backoff[0].
     *
     * @param array<string, mixed> $configuration Merged configuration array, nak_delay and backoff already validated
     *
     * @throws InvalidArgumentException When nak_delay is positive or backoff is set.
     */
    private function assertNoNatsRedeliveryTimingWithNakRetries(#[\SensitiveParameter] array $configuration): void
    {
        if (TypeCoercion::floatValue($configuration[TransportOption::NAK_DELAY->value] ?? null) > 0) {
            throw new InvalidArgumentException(
                "The nak_delay option has no effect with retry_via 'nak': each NAK carries the delay Symfony's retry"
                . ' strategy computed. Set the delay in the retry strategy (delay, multiplier, max_delay) instead.'
            );
        }

        if (($configuration[TransportOption::BACKOFF->value] ?? null) !== null) {
            throw new InvalidArgumentException(
                "The backoff option cannot be combined with retry_via 'nak': NATS would lengthen each NAK retry by the"
                . " difference between the backoff's current and first step and would replace ack_wait with the first"
                . " step, so the retries would not wait the delays Symfony's retry strategy computed."
            );
        }
    }

    /**
     * A name or value for an error message, in quotes and with a space before it, or nothing when it may hold more than a
     * plain mistake. A DSN query typed with & or ; instead of ?, or with a second ?, stays in the path or in the option
     * before it, credentials included, and a message reaches logs and consoles whatever zend.exception_ignore_args says.
     * None of those characters is allowed here, and a seed is longer than the limit.
     */
    private function quotedIfPlain(#[\SensitiveParameter] string $value, string $quote = "'"): string
    {
        return preg_match('/^[\w.*> -]{1,50}$/D', $value) === 1 ? ' ' . $quote . $value . $quote : '';
    }

    /**
     * Refuses a credential option typed after a second ? or a ; in the DSN query.
     *
     * By default parse_str() splits on & only, so such a credential stays in the value of the option before it, and goes
     * where that goes: into the TLS library's error for a file name, or to the server, which stores it, for a consumer name
     * or a stream description. That is never what was meant, and the login that was meant does not happen either. The value
     * is not repeated. An option in the options map is not checked, as nothing splits it.
     *
     * The query is read as parse_str() reads it, with + as a space, and a name may have a space next to it or be in another
     * case, as a mistake does not keep to the spelling. An encoded & or a double encoding, a name with brackets or a dot, a
     * literal control character, which parse_url() has already turned into _, and a space outside ASCII are not checked:
     * nobody types those by mistake, and they stay a part of the value.
     *
     * @throws InvalidArgumentException When the query holds such a credential.
     */
    private function assertNoCredentialAfterASecondQuery(#[\SensitiveParameter] string $query): void
    {
        $credentials = implode('|', array_map(static fn (TransportOption $option): string => preg_quote($option->value, '/'), TransportOption::credentials()));
        if (preg_match('/[?;]\s*(?:' . $credentials . ')\s*=/i', urldecode($query)) === 1) {
            throw new InvalidArgumentException(
                'The NATS DSN holds a credential after a second "?" or a ";" in its query, where it would be read as a part '
                . 'of the option before it. Separate the options with "&".'
            );
        }
    }

    /**
     * Refuses an option the transport does not know, in the options map or the DSN query (5.10.0). Up to 5.9.x such an
     * option was ignored without a word, so a mistyped name (`max_delivers`, `retry_handeler`, `RETRY_HANDLER`) left
     * the default in place: the setup it was meant to change did not happen, and nothing said so. `transport_name` is
     * known too, as Symfony's FrameworkBundle adds it to the options of every transport.
     *
     * The name is repeated, with the closest option when one is near, if it is plain, as a value is
     * ({@see quotedIfPlain()}). In the DSN query a name right after a credential, or after unknown names that follow
     * one, is never repeated: an & in a credential that was not encoded as %26 makes the rest of the credential such a
     * name.
     *
     * @param array<array-key, mixed> $options
     *
     * @throws InvalidArgumentException When an option is not one of the transport's.
     */
    private function assertKnownOptions(#[\SensitiveParameter] array $options, #[\SensitiveParameter] ?string $query): void
    {
        foreach (array_keys($options) as $name) {
            if (!$this->isKnownOption((string) $name)) {
                throw new InvalidArgumentException($this->unknownOptionMessage((string) $name, 'options'));
            }
        }

        if ($query === null) {
            return;
        }

        $afterACredential = false;
        foreach (explode('&', $query) as $parameter) {
            // Read as parse_str() reads the whole query, so that a name is the one the build would see.
            $one = [];
            parse_str($parameter, $one);
            $name = array_key_first($one);
            if ($name === null) {
                continue;
            }

            $name = (string) $name;
            if ($this->isKnownOption($name)) {
                $afterACredential = TransportOption::tryFrom($name)?->isCredential() === true;

                continue;
            }

            if ($afterACredential) {
                throw new InvalidArgumentException(
                    'The NATS DSN query holds an option the transport does not know right after a credential, which an'
                    . ' "&" in the credential makes of the rest of it. The name is not repeated. Encode an "&" in a'
                    . ' credential as "%26".'
                );
            }

            throw new InvalidArgumentException($this->unknownOptionMessage($name, 'DSN query'));
        }
    }

    private function isKnownOption(#[\SensitiveParameter] string $name): bool
    {
        return $name === self::TRANSPORT_NAME_OPTION || TransportOption::tryFrom($name) !== null;
    }

    /**
     * The message for an unknown option: its name when it is plain, and the closest option when one is near, by edit
     * distance (a name typed in another case, or with a letter more or less) or because one is the name with a word
     * before or after it (`retention` for `stream_retention`).
     */
    private function unknownOptionMessage(#[\SensitiveParameter] string $name, string $where): string
    {
        $typed = strtolower($name);
        $closest = null;
        $closestDistance = PHP_INT_MAX;
        foreach (TransportOption::cases() as $option) {
            $distance = levenshtein($typed, $option->value);
            $near = $distance <= max(2, intdiv(strlen($option->value), 4))
                || str_starts_with($option->value, $typed . '_')
                || str_ends_with($option->value, '_' . $typed);
            if ($near && $distance < $closestDistance) {
                $closest = $option->value;
                $closestDistance = $distance;
            }
        }

        return sprintf(
            'Unknown option%s in the %s of the NATS transport.%s',
            $this->quotedIfPlain($name),
            $where,
            $closest === null ? ' See "Configuration Options" in the README for the options it takes.' : sprintf(" Did you mean '%s'?", $closest),
        );
    }

    /**
     * Merges and validates final runtime options.
     *
     * Merge precedence: $options (method params) > $query (DSN query string) > DEFAULT_OPTIONS.
     * PHP's array union operator (+) keeps the first occurrence, so placing $options first
     * ensures method-level overrides win.
     *
     * @param array<string, mixed> $components Parsed DSN components from parse_url()
     * @param array<string, mixed> $options    Method-level option overrides
     * @return array<string, mixed>            Fully merged and validated configuration
     */
    private function buildConfiguration(#[\SensitiveParameter] array $components, #[\SensitiveParameter] array $options): array
    {
        $query = [];
        $rawQuery = isset($components['query']) && is_string($components['query']) ? $components['query'] : null;
        if ($rawQuery !== null) {
            $this->assertNoCredentialAfterASecondQuery($rawQuery);
            /** @var array<string, mixed> $query */
            parse_str($rawQuery, $query);
        }
        $this->assertKnownOptions($options, $rawQuery);

        /** @var array<string, mixed> $configuration */
        $configuration = $options + $query + self::DEFAULT_OPTIONS;

        $retryHandler = RetryHandler::tryFrom(TypeCoercion::stringValue($configuration[TransportOption::RETRY_HANDLER->value] ?? RetryHandler::SYMFONY->value));
        if ($retryHandler === null) {
            throw new InvalidArgumentException(sprintf(
                "Invalid retry_handler option%s. Allowed values are 'symfony' or 'nats'.",
                $this->quotedIfPlain(TypeCoercion::stringValue($configuration[TransportOption::RETRY_HANDLER->value] ?? null)),
            ));
        }

        $configuration[TransportOption::RETRY_HANDLER->value] = $retryHandler->value;

        $retryVia = $this->resolveRetryVia($configuration, $retryHandler);
        if ($retryVia !== null) {
            $configuration[TransportOption::RETRY_VIA->value] = $retryVia->value;
        }

        $consumer = trim(TypeCoercion::stringValue($configuration[TransportOption::CONSUMER->value] ?? null));
        if ($consumer === '') {
            throw new InvalidArgumentException('The consumer option must be a non-empty string.');
        }

        $configuration[TransportOption::CONSUMER->value] = $consumer;

        $this->assertPositiveNumber($configuration, TransportOption::BATCHING, true);
        $this->assertPositiveNumber($configuration, TransportOption::MAX_BATCH_TIMEOUT);
        $this->assertPositiveNumber($configuration, TransportOption::CONNECTION_TIMEOUT);
        $this->assertPositiveNumber($configuration, TransportOption::REQUEST_TIMEOUT);
        // 0 is meaningful here: it turns the check off.
        $this->assertNonNegativeNumber($configuration, TransportOption::PING_AFTER_IDLE);
        // null defers to the client's default; 0 would only spell "reconnect disabled" a second way.
        $this->assertPositiveNumber($configuration, TransportOption::MAX_RECONNECT_ATTEMPTS, true);
        $this->assertNumberFitsAnInt($configuration, TransportOption::MAX_RECONNECT_ATTEMPTS);
        $this->assertNonNegativeNumber($configuration, TransportOption::STREAM_MAX_AGE, true);
        $this->assertNonNegativeNumber($configuration, TransportOption::STREAM_MAX_BYTES, true);
        $this->assertNonNegativeNumber($configuration, TransportOption::STREAM_MAX_MESSAGES, true);
        $this->assertNonNegativeNumber($configuration, TransportOption::STREAM_MAX_MESSAGES_PER_SUBJECT, true);
        // These three default to null, and null already means "unlimited" / "server default", so an
        // explicit 0 has no meaning to express: NATS reads 0 as unlimited for max_msg_size and
        // substitutes its own 2-minute default for a 0 duplicate window, both of which look like the
        // option was ignored. Requiring a positive value keeps the whole null-defaulted family
        // consistent with stream_max_consumers, max_ack_pending and max_deliver. stream_max_age is the
        // deliberate exception: it defaults to 0 and documents 0 as unlimited.
        $this->assertPositiveNumber($configuration, TransportOption::STREAM_MAX_MESSAGE_SIZE, true);
        $this->assertPositiveNumber($configuration, TransportOption::STREAM_MAX_CONSUMERS, true);
        $this->assertPositiveNumber($configuration, TransportOption::STREAM_REPLICAS, true);
        $this->assertPositiveNumber($configuration, TransportOption::STREAM_DUPLICATE_WINDOW, true);
        // max_msg_size is an int32 on the server, so a larger value fails inside setup() with a raw Go
        // unmarshal error instead of a configuration error.
        $this->assertNotExceedingInt32($configuration, TransportOption::STREAM_MAX_MESSAGE_SIZE);
        $this->assertStreamDescriptionLength($configuration);
        $this->assertTriStateBooleans($configuration);
        $this->normalizeStreamPlacement($configuration);
        $this->normalizeStreamMetadata($configuration);
        $this->normalizeAdditionalSubjects($configuration);
        $this->assertNonNegativeNumber($configuration, TransportOption::NAK_DELAY);
        $this->assertPositiveNumber($configuration, TransportOption::ACK_WAIT);
        $this->assertPositiveNumber($configuration, TransportOption::MAX_DELIVER, true);
        $this->assertPositiveNumber($configuration, TransportOption::MAX_ACK_PENDING, true);
        $this->assertPositiveNumber($configuration, TransportOption::INACTIVE_THRESHOLD);
        $this->assertBackoff($configuration);
        $this->assertMaxDeliverExceedsBackoff($configuration);
        if ($retryVia === RetryVia::NAK) {
            $this->assertNoNatsRedeliveryTimingWithNakRetries($configuration);
        }
        $this->assertDuplicateWindowNotExceedingMaxAge($configuration);
        $this->assertResendOnReconnect($configuration);
        $this->assertJetStreamDomainOrApiPrefix($configuration);
        $this->assertInboxPrefix($configuration);
        $this->normalizeStorageBackend($configuration);
        $this->normalizeStreamRetention($configuration);
        $this->normalizeStreamDiscard($configuration);
        $this->normalizeStreamCompression($configuration);
        $this->normalizeReplayPolicy($configuration);

        $configuration[TransportOption::WITHOUT_CONSUMER->value] = $this->toBool($configuration[TransportOption::WITHOUT_CONSUMER->value]);
        if ($configuration[TransportOption::WITHOUT_CONSUMER->value]) {
            $consumerNamed = array_key_exists(TransportOption::CONSUMER->value, $options) || array_key_exists(TransportOption::CONSUMER->value, $query);
            $this->assertNothingIsSetForAConsumer($configuration, $consumerNamed);
        }

        return $configuration;
    }

    /**
     * Refuses, with without_consumer, what only a consumer of the transport would use, and the one stream that keeps
     * nothing without one.
     *
     * The transport's setup() then creates the stream alone, and get() refuses: nothing pulls from it. So a consumer's
     * name and settings (consumer, ack_wait, max_deliver, backoff, max_ack_pending, inactive_threshold, replay_policy),
     * the settling of its deliveries (retry_handler 'nats', retry_via, a positive nak_delay, ack_sync) would be read by
     * nothing, and one of them left in a copied configuration would suggest a consumer that is not there. batching and
     * max_batch_timeout have defaults of their own and stay unread.
     *
     * An interest stream keeps a message only for the consumers it has at that moment: without one it acknowledges the
     * publish and stores nothing, so every message sent would be lost without an error.
     *
     * @param array<string, mixed> $configuration Merged configuration array, every option already validated
     * @param bool                 $consumerNamed Whether the options or the DSN query hold the consumer option
     *
     * @throws InvalidArgumentException When one of them is set.
     */
    private function assertNothingIsSetForAConsumer(#[\SensitiveParameter] array $configuration, bool $consumerNamed): void
    {
        $set = $consumerNamed ? [TransportOption::CONSUMER->value] : [];
        if ($configuration[TransportOption::RETRY_HANDLER->value] === RetryHandler::NATS->value) {
            $set[] = TransportOption::RETRY_HANDLER->value;
        }

        foreach ([
            TransportOption::RETRY_VIA,
            TransportOption::ACK_WAIT,
            TransportOption::MAX_DELIVER,
            TransportOption::BACKOFF,
            TransportOption::MAX_ACK_PENDING,
            TransportOption::INACTIVE_THRESHOLD,
            TransportOption::REPLAY_POLICY,
        ] as $option) {
            if (($configuration[$option->value] ?? null) !== null) {
                $set[] = $option->value;
            }
        }

        if (TypeCoercion::floatValue($configuration[TransportOption::NAK_DELAY->value] ?? null) > 0) {
            $set[] = TransportOption::NAK_DELAY->value;
        }

        if ($this->toBool($configuration[TransportOption::ACK_SYNC->value])) {
            $set[] = TransportOption::ACK_SYNC->value;
        }

        if ($set !== []) {
            throw new InvalidArgumentException(sprintf(
                'The without_consumer option sets up a transport that nothing consumes: its stream gets no consumer, and'
                . ' get() refuses. Remove what only a consumer would use: %s.',
                implode(', ', $set),
            ));
        }

        if (($configuration[TransportOption::STREAM_RETENTION->value] ?? null) === RetentionPolicy::Interest->value) {
            throw new InvalidArgumentException(
                "The without_consumer option cannot be combined with stream_retention 'interest': an interest stream"
                . ' keeps a message only for the consumers it has, so without one it would store nothing of what is'
                . " sent. Use 'limits' or 'workqueue'."
            );
        }
    }

    /**
     * Validates and normalizes the configured stream storage backend.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function normalizeStorageBackend(#[\SensitiveParameter] array &$configuration): void
    {
        $storage = TypeCoercion::stringValue(
            $configuration[TransportOption::STREAM_STORAGE->value] ?? StorageBackend::File->value,
            StorageBackend::File->value,
        );

        $storageBackend = StorageBackend::tryFrom(strtolower($storage));
        if ($storageBackend === null) {
            throw new InvalidArgumentException(sprintf(
                "Invalid stream_storage option%s. Allowed values are 'file' or 'memory'.",
                $this->quotedIfPlain($storage),
            ));
        }

        $configuration[TransportOption::STREAM_STORAGE->value] = $storageBackend->value;
    }

    /**
     * Validates and normalizes the optional stream retention policy, leaving it untouched when unset.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function normalizeStreamRetention(#[\SensitiveParameter] array &$configuration): void
    {
        $this->normalizeEnumOption(
            $configuration,
            TransportOption::STREAM_RETENTION,
            static fn (string $value): ?RetentionPolicy => RetentionPolicy::tryFrom($value),
            array_column(RetentionPolicy::cases(), 'value'),
        );
    }

    /**
     * Validates and normalizes the optional stream discard policy, leaving it untouched when unset.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function normalizeStreamDiscard(#[\SensitiveParameter] array &$configuration): void
    {
        $this->normalizeEnumOption(
            $configuration,
            TransportOption::STREAM_DISCARD,
            static fn (string $value): ?DiscardPolicy => DiscardPolicy::tryFrom($value),
            array_column(DiscardPolicy::cases(), 'value'),
        );
    }

    /**
     * Validates and normalizes the optional consumer replay policy, leaving it untouched when unset.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function normalizeReplayPolicy(#[\SensitiveParameter] array &$configuration): void
    {
        $this->normalizeEnumOption(
            $configuration,
            TransportOption::REPLAY_POLICY,
            static fn (string $value): ?ReplayPolicy => ReplayPolicy::tryFrom($value),
            array_column(ReplayPolicy::cases(), 'value'),
        );
    }

    /**
     * Validates and normalizes an optional enum-backed string option (case-insensitive input).
     *
     * When the option is unset it is left untouched. Otherwise the (lower-cased) value must map to a
     * case of the backing enum via $tryFrom, or an InvalidArgumentException naming the allowed values
     * is thrown - turning a typo into a clear configuration error instead of a server rejection.
     *
     * @param array<string, mixed>           $configuration Merged configuration array
     * @param TransportOption                $option        The option key to validate and normalize
     * @param callable(string): ?\BackedEnum $tryFrom       Enum resolver (e.g. RetentionPolicy::tryFrom(...))
     * @param list<string>                   $allowed       Allowed values, for the error message
     */
    private function normalizeEnumOption(#[\SensitiveParameter] array &$configuration, TransportOption $option, callable $tryFrom, array $allowed): void
    {
        $value = $configuration[$option->value] ?? null;
        if ($value === null) {
            return;
        }

        $raw = TypeCoercion::stringValue($value);
        $enum = $tryFrom(strtolower($raw));
        if ($enum === null) {
            throw new InvalidArgumentException(sprintf(
                "Invalid %s option%s. Allowed values are '%s'.",
                $option->value,
                $this->quotedIfPlain($raw),
                implode("', '", $allowed),
            ));
        }

        $configuration[$option->value] = $enum->value;
    }

    /**
     * Validates and normalizes the optional stream compression algorithm, leaving it untouched when unset.
     *
     * The underlying client models compression as a plain string, so the allowed values live in the
     * local {@see StreamCompression} enum and validation goes through the same path as the client-backed
     * enums.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function normalizeStreamCompression(#[\SensitiveParameter] array &$configuration): void
    {
        $this->normalizeEnumOption(
            $configuration,
            TransportOption::STREAM_COMPRESSION,
            static fn (string $value): ?StreamCompression => StreamCompression::tryFrom($value),
            array_column(StreamCompression::cases(), 'value'),
        );
    }

    /**
     * Validates that an option is a positive number (and optionally an integer).
     *
     * @param array<string, mixed> $configuration Merged configuration array
     * @param TransportOption      $option        The option key to validate
     * @param bool                 $integerOnly   When true, also rejects non-integer values
     */
    private function assertPositiveNumber(#[\SensitiveParameter] array $configuration, TransportOption $option, bool $integerOnly = false): void
    {
        $value = $configuration[$option->value] ?? null;
        if ($value === null) {
            return;
        }

        $number = $this->toNumber($value, $option);
        if ($number <= 0 || ($integerOnly && floor($number) !== $number)) {
            throw new InvalidArgumentException(sprintf('The %s option must be a positive%s value.', $option->value, $integerOnly ? ' integer' : ''));
        }
    }

    /**
     * Validates that an option is a non-negative number (and optionally an integer).
     *
     * @param array<string, mixed> $configuration Merged configuration array
     * @param TransportOption      $option        The option key to validate
     * @param bool                 $integerOnly   When true, also rejects non-integer values
     */
    private function assertNonNegativeNumber(#[\SensitiveParameter] array $configuration, TransportOption $option, bool $integerOnly = false): void
    {
        $value = $configuration[$option->value] ?? null;
        if ($value === null) {
            return;
        }

        $number = $this->toNumber($value, $option);
        if ($number < 0 || ($integerOnly && floor($number) !== $number)) {
            throw new InvalidArgumentException(sprintf('The %s option must be a non-negative%s value.', $option->value, $integerOnly ? ' integer' : ''));
        }
    }

    /**
     * Validates that an option fits in a signed 32-bit integer.
     *
     * Some JetStream config fields are int32 on the server. A larger number is rejected by the Go JSON
     * decoder with "json: cannot unmarshal number ... into Go struct field ... of type int32", which
     * surfaces from setup() and says nothing about which option caused it.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     * @param TransportOption      $option        The option key to validate
     */
    private function assertNotExceedingInt32(#[\SensitiveParameter] array $configuration, TransportOption $option): void
    {
        $value = $configuration[$option->value] ?? null;
        if ($value === null) {
            return;
        }

        $number = $this->toNumber($value, $option);
        if ($number > 2147483647) {
            throw new InvalidArgumentException(sprintf(
                'The %s option must not exceed 2147483647: NATS stores it as a 32-bit integer.',
                $option->value,
            ));
        }
    }

    /**
     * Validates that a number survives the cast to an int.
     *
     * A float past the range of an int does not: 1e19 wraps around to a negative number, which the client's constructor
     * refuses with every credential in its frame, 2e19 to an unrelated huge number, and 1e300 or INF become 0. A numeric
     * string past the largest float, such as "1e400", becomes 0 too. An int of any size stays as it is, and any other numeric
     * string stops at the largest int, which is a fair reading of a huge number, so neither is refused here.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     * @param TransportOption      $option        The option key to validate
     */
    private function assertNumberFitsAnInt(#[\SensitiveParameter] array $configuration, TransportOption $option): void
    {
        $value = $configuration[$option->value] ?? null;
        // Next to a float PHP_INT_MAX reads as 2^63, the first float that does not fit.
        if ((is_float($value) && $value >= PHP_INT_MAX) || (is_string($value) && is_infinite((float) $value))) {
            throw new InvalidArgumentException(sprintf('The %s option is too large to be an integer.', $option->value));
        }
    }

    /**
     * Validates the stream description against the server's length limit.
     *
     * NATS caps a stream description at 4096 characters and rejects a longer one at setup time.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function assertStreamDescriptionLength(#[\SensitiveParameter] array $configuration): void
    {
        // An unset description reads as '', which is within the limit.
        $description = TypeCoercion::stringValue($configuration[TransportOption::STREAM_DESCRIPTION->value] ?? null);
        if (strlen($description) > self::MAX_STREAM_DESCRIPTION_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'The %s option must not exceed %d characters (got %d): NATS rejects longer descriptions.',
                TransportOption::STREAM_DESCRIPTION->value,
                self::MAX_STREAM_DESCRIPTION_LENGTH,
                strlen($description),
            ));
        }
    }

    /**
     * Validates and normalizes the two stream placement options.
     *
     * `stream_placement_cluster` must be a non-empty string when set. `stream_placement_tags` accepts a
     * list of non-empty strings (a YAML list, or `stream_placement_tags[]=a&stream_placement_tags[]=b`
     * in a DSN query string) or a single comma-separated string (`stream_placement_tags=a,b`); it is
     * stored back as the normalized list so every reader of the option sees one shape. Both default to
     * null, which leaves the stream's placement untouched.
     *
     * The normalization is {@see TypeCoercion::nonBlankStringValue()} and
     * {@see TypeCoercion::stringListValue()}, which the {@see NatsTransportConfiguration} accessors
     * apply as well: the configuration can be constructed directly with raw values, so the two sides
     * share the rules instead of each spelling out their own.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function normalizeStreamPlacement(#[\SensitiveParameter] array &$configuration): void
    {
        $cluster = $configuration[TransportOption::STREAM_PLACEMENT_CLUSTER->value] ?? null;
        if ($cluster !== null) {
            $normalizedCluster = TypeCoercion::nonBlankStringValue($cluster);
            if ($normalizedCluster === null) {
                throw new InvalidArgumentException(sprintf(
                    'The %s option must be a non-empty string.',
                    TransportOption::STREAM_PLACEMENT_CLUSTER->value,
                ));
            }

            $configuration[TransportOption::STREAM_PLACEMENT_CLUSTER->value] = $normalizedCluster;
        }

        $tags = $configuration[TransportOption::STREAM_PLACEMENT_TAGS->value] ?? null;
        if ($tags === null) {
            return;
        }

        // Reject loudly rather than silently dropping a malformed element: a tag that is quietly
        // ignored would place the stream somewhere other than where the operator asked. A value that is
        // neither a list nor a string or integer needs no check here: stringListValue() yields [] for it.
        $elementsAreScalar = !is_array($tags)
            || count(array_filter($tags, static fn (mixed $tag): bool => is_string($tag) || is_int($tag))) === count($tags);
        $normalizedTags = $elementsAreScalar ? TypeCoercion::stringListValue($tags) : [];
        if ($normalizedTags === []) {
            throw new InvalidArgumentException(sprintf(
                'The %s option must be a non-empty list of non-empty strings, or a comma-separated string of them.',
                TransportOption::STREAM_PLACEMENT_TAGS->value,
            ));
        }

        $configuration[TransportOption::STREAM_PLACEMENT_TAGS->value] = $normalizedTags;
    }

    /**
     * Validates and normalizes the stream_metadata option: the entries the transport sets in the stream's
     * `metadata`, a map of names to strings, and the ones it removes from it.
     *
     * It accepts a map (a YAML map, or `stream_metadata[name]=value` in a DSN query string) of non-empty names to
     * strings or integers, or to null for an entry to remove, and stores it back with every name trimmed and
     * every value a string or null. It defaults to null, which leaves the stream's metadata untouched. An empty
     * map is refused rather than read as "remove everything": the option only touches the entries it names (see
     * {@see \IDCT\NatsMessenger\NatsTransport::setup()}), as an empty stream_placement_tags is refused.
     *
     * A DSN has no null: `stream_metadata[name]=` is the empty string, which is a value NATS accepts, so an entry
     * is removed through the transport's options only.
     *
     * Each entry is checked, since one that is quietly dropped would leave the stream without a label something
     * else may select it by, or with one that was to go:
     *  - a name starting with `_nats.` is the server's own, to set and to remove: NATS writes `_nats.ver`,
     *    `_nats.level` and `_nats.req.level` there (2.11 and later) and keeps the prefix for itself;
     *  - the names and values to set may take 128 KiB together at most, which is the server's limit for the whole
     *    map.
     *
     * The normalization is {@see TypeCoercion::stringMapValue()}, which the {@see NatsTransportConfiguration}
     * accessors apply as well.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function normalizeStreamMetadata(#[\SensitiveParameter] array &$configuration): void
    {
        $metadata = $configuration[TransportOption::STREAM_METADATA->value] ?? null;
        if ($metadata === null) {
            return;
        }

        $entries = is_array($metadata) ? $metadata : [];
        // The entries to set, and after them the names to remove, each with a null value.
        $normalized = TypeCoercion::stringMapValue($entries);
        foreach ($entries as $name => $value) {
            $name = trim((string) $name);
            if ($value === null && $name !== '' && !array_key_exists($name, $normalized)) {
                $normalized[$name] = null;
            }
        }

        // Nothing usable, an entry that was dropped or named twice, or a list, which has no names:
        // `stream_metadata[]=x` in a DSN, or a YAML list, where a map was meant. PHP holds a map whose names are
        // exactly 0, 1, ... in that order as a list too, and cannot tell the two apart, so such a map is refused
        // with them, and the message says so.
        if ($normalized === [] || count($normalized) !== count($entries) || array_is_list($entries)) {
            throw new InvalidArgumentException(sprintf(
                'The %1$s option must be a non-empty map of non-empty names to strings, or to null for an entry to remove, as %1$s[name]=value in a DSN. A map whose names are exactly 0, 1, ... in that order is refused too: PHP cannot tell it from a list.',
                TransportOption::STREAM_METADATA->value,
            ));
        }

        $size = 0;
        foreach ($normalized as $name => $value) {
            // PHP holds a name that is a decimal integer, such as "7", as an integer key.
            $name = (string) $name;
            if (str_starts_with($name, self::RESERVED_METADATA_PREFIX)) {
                throw new InvalidArgumentException(sprintf(
                    'The %s option cannot %s "%s": NATS keeps the names starting with "%s" for itself.',
                    TransportOption::STREAM_METADATA->value,
                    $value === null ? 'remove' : 'set',
                    $name,
                    self::RESERVED_METADATA_PREFIX,
                ));
            }

            $size += $value === null ? 0 : strlen($name) + strlen($value);
        }

        if ($size > self::MAX_METADATA_SIZE) {
            throw new InvalidArgumentException(sprintf(
                'The %s option must not exceed %d bytes, its names and values together (got %d): NATS rejects a larger map.',
                TransportOption::STREAM_METADATA->value,
                self::MAX_METADATA_SIZE,
                $size,
            ));
        }

        $configuration[TransportOption::STREAM_METADATA->value] = $normalized;
    }

    /**
     * Validates the shape of `additional_subjects` and stores it back as a normalized list.
     *
     * The subjects are added to the stream and to the durable consumer's filters next to the topic, so a message
     * published to one of them with a {@see \IDCT\NatsMessenger\Stamp\NatsSubjectStamp} reaches the same consumer.
     * Accepts a list (a YAML list, or `additional_subjects[]=a&additional_subjects[]=b` in a DSN query string) or a
     * comma-separated string. Each entry is a subject pattern: wildcards are allowed, since the entries are only
     * stored and filtered on, never published to.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function normalizeAdditionalSubjects(#[\SensitiveParameter] array &$configuration): void
    {
        $subjects = $configuration[TransportOption::ADDITIONAL_SUBJECTS->value] ?? null;
        if ($subjects === null) {
            return;
        }

        $elementsAreStrings = !is_array($subjects)
            || count(array_filter($subjects, static fn (mixed $subject): bool => is_string($subject))) === count($subjects);
        $normalizedSubjects = $elementsAreStrings && (is_string($subjects) || is_array($subjects))
            ? TypeCoercion::stringListValue($subjects)
            : [];
        if ($normalizedSubjects === []) {
            throw new InvalidArgumentException(sprintf(
                'The %s option must be a non-empty list of subjects, or a comma-separated string of them.',
                TransportOption::ADDITIONAL_SUBJECTS->value,
            ));
        }

        $configuration[TransportOption::ADDITIONAL_SUBJECTS->value] = $normalizedSubjects;
    }

    /**
     * Refuses an `additional_subjects` entry that is not a subject pattern, or that overlaps the topic, another entry
     * or the subjects scheduled messages wait on: JetStream would refuse the stream in setup(), on every send and
     * pull with auto_setup.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function assertAdditionalSubjectsAreUsable(string $topic, #[\SensitiveParameter] array $configuration): void
    {
        $option = TransportOption::ADDITIONAL_SUBJECTS->value;
        $taken = [[$topic, 'the topic']];
        if ($this->toBool($configuration[TransportOption::SCHEDULED_MESSAGES->value])) {
            $taken[] = [$topic . '.delayed.>', sprintf('"%s.delayed.>", the subjects scheduled messages wait on', $topic)];
        }

        foreach (TypeCoercion::stringListValue($configuration[$option] ?? null) as $subject) {
            $tokens = explode('.', $subject);
            foreach ($tokens as $position => $token) {
                $isWildcard = $token === '*' || ($token === '>' && $position === count($tokens) - 1);
                if (!$isWildcard && ($token === '' || preg_match('/[\s*>]/', $token) === 1)) {
                    throw new InvalidArgumentException(sprintf(
                        'The %s entry%s is not a subject pattern: dot-separated tokens, none empty or with whitespace, with "*" only as a whole token and ">" only as the last one.',
                        $option,
                        $this->quotedIfPlain($subject, '"'),
                    ));
                }
            }

            foreach ($taken as [$other, $description]) {
                if (self::subjectsOverlap($subject, $other)) {
                    throw new InvalidArgumentException(sprintf('The %s entry%s overlaps %s.', $option, $this->quotedIfPlain($subject, '"'), $description));
                }
            }

            $taken[] = [$subject, 'the entry' . $this->quotedIfPlain($subject, '"')];
        }
    }

    /**
     * Whether some subject matches both patterns, which JetStream refuses between two subjects of a stream.
     */
    private static function subjectsOverlap(string $first, string $second): bool
    {
        $firstTokens = explode('.', $first);
        $secondTokens = explode('.', $second);

        foreach ($firstTokens as $position => $token) {
            if (!isset($secondTokens[$position])) {
                return false;
            }

            if ($token === '>' || $secondTokens[$position] === '>') {
                return true;
            }

            if ($token !== '*' && $secondTokens[$position] !== '*' && $token !== $secondTokens[$position]) {
                return false;
            }
        }

        return count($firstTokens) === count($secondTokens);
    }

    /**
     * Validates the four tri-state stream policy flags.
     *
     * These differ from the always-on boolean options (scheduled_messages, ack_sync, auto_setup) in
     * that an unset value means "leave the server alone" while a set value is written to the stream.
     * That makes silent coercion dangerous: without this check `stream_deny_delete=maybe` would coerce
     * to false and be sent to the server as an explicit false, which reads as a deliberate instruction
     * rather than a typo. Unrecognized values are rejected instead, matching how the enum-backed
     * options behave.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function assertTriStateBooleans(#[\SensitiveParameter] array $configuration): void
    {
        $flags = [
            TransportOption::STREAM_DENY_DELETE,
            TransportOption::STREAM_DENY_PURGE,
            TransportOption::STREAM_ALLOW_DIRECT,
            TransportOption::STREAM_ALLOW_ROLLUP_HEADERS,
        ];

        foreach ($flags as $flag) {
            $value = $configuration[$flag->value] ?? null;
            if ($value === null || is_bool($value)) {
                continue;
            }

            // Round-trip through both defaults: a value the coercion policy actually recognizes gives
            // the same answer either way, an unrecognized one does not.
            if (TypeCoercion::boolValue($value, false) !== TypeCoercion::boolValue($value, true)) {
                throw new InvalidArgumentException(sprintf(
                    "Invalid %s option%s. Expected a boolean: 'true'/'false', '1'/'0', 'yes'/'no' or 'on'/'off'.",
                    $flag->value,
                    $this->quotedIfPlain(TypeCoercion::stringValue($value)),
                ));
            }
        }
    }

    /**
     * Validates the backoff option: a non-empty list of non-negative numbers (seconds), when set.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function assertBackoff(#[\SensitiveParameter] array $configuration): void
    {
        $backoff = $configuration[TransportOption::BACKOFF->value] ?? null;
        if ($backoff === null) {
            return;
        }

        if (!is_array($backoff) || $backoff === []) {
            throw new InvalidArgumentException('The backoff option must be a non-empty list of non-negative numbers (seconds).');
        }

        foreach ($backoff as $value) {
            // is_numeric() is false for anything but an int, a float or a numeric string, and PHP compares a
            // numeric string with 0 as a number.
            if (!is_numeric($value) || $value < 0) {
                throw new InvalidArgumentException('The backoff option must be a list of non-negative numbers (seconds).');
            }
        }
    }

    /**
     * Validates that max_deliver leaves room for the backoff schedule.
     *
     * When both options are set, NATS requires max_deliver to be strictly greater than the number
     * of backoff entries (it must allow at least one delivery beyond the backoff schedule) and
     * rejects the consumer otherwise. Validating here turns that into a clear configuration error
     * instead of an opaque server failure at {@see \IDCT\NatsMessenger\NatsTransport::setup()} time.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function assertMaxDeliverExceedsBackoff(#[\SensitiveParameter] array $configuration): void
    {
        $backoff = $configuration[TransportOption::BACKOFF->value] ?? null;
        $maxDeliver = $configuration[TransportOption::MAX_DELIVER->value] ?? null;

        if (!is_array($backoff) || $backoff === [] || $maxDeliver === null) {
            return;
        }

        $maxDeliverValue = TypeCoercion::intValue($maxDeliver);
        $backoffCount = count($backoff);
        if ($maxDeliverValue <= $backoffCount) {
            throw new InvalidArgumentException(sprintf(
                'The max_deliver option (%d) must be greater than the number of backoff entries (%d): NATS requires room for at least one delivery beyond the backoff schedule.',
                $maxDeliverValue,
                $backoffCount,
            ));
        }
    }

    /**
     * Validates the two conditions under which resend_on_reconnect does what it says.
     *
     * Only the NATS client's own recovery replaces the connection under a send in flight, so without reconnect: true
     * the option would do nothing, silently. And the copy sent again goes out up to request_timeout after the first:
     * JetStream drops it only while the first is inside the stream's duplicate window, so a configured window that
     * is not longer than request_timeout could store the message twice. An unset window leaves the stream's own (2
     * minutes for a new stream), which cannot be checked here.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function assertResendOnReconnect(#[\SensitiveParameter] array $configuration): void
    {
        if (!$this->toBool($configuration[TransportOption::RESEND_ON_RECONNECT->value])) {
            return;
        }

        if (!$this->toBool($configuration[TransportOption::RECONNECT->value])) {
            throw new InvalidArgumentException('The resend_on_reconnect option needs reconnect: true: only the NATS client\'s own recovery sends a publish again on the new connection.');
        }

        $duplicateWindow = $configuration[TransportOption::STREAM_DUPLICATE_WINDOW->value];
        $requestTimeout = TypeCoercion::floatValue($configuration[TransportOption::REQUEST_TIMEOUT->value]);
        if ($duplicateWindow !== null && TypeCoercion::floatValue($duplicateWindow) <= $requestTimeout) {
            throw new InvalidArgumentException(sprintf(
                'The stream_duplicate_window option (%ss) must be longer than request_timeout (%ss) with resend_on_reconnect: a publish sent again after the window could be stored twice.',
                TypeCoercion::stringValue($duplicateWindow),
                TypeCoercion::stringValue($configuration[TransportOption::REQUEST_TIMEOUT->value]),
            ));
        }
    }

    /**
     * Validates the two options that send the transport's JetStream API requests somewhere other than `$JS.API.`:
     * jetstream_domain, for the JetStream of a hub that a leaf node without JetStream of its own reaches under
     * `$JS.<domain>.API.`, and jetstream_api_prefix, for the JetStream API of another account that the connection's
     * account imports under a prefix of its own. Both default to null, the JetStream of the connection's own account.
     *
     * A value must be a non-empty string; surrounding whitespace is ignored, as the configuration accessors trim it. The
     * rest is the client's own rule, {@see JetStreamApi::resolvePrefix()}, which {@see NatsClient::jetStream()} applies
     * when the transport connects: it refuses the two options together, a domain that is not a single subject token, and
     * a prefix with an empty token, a wildcard or whitespace. Asking it here makes a mistake fail when the transport is
     * built rather than as "no responders" at the first request. Its JetStreamException repeats the value as it was
     * typed, so it is replaced by an error of the builder's own, which repeats the value only when it is plain
     * ({@see quotedIfPlain()}) and chains nothing: a DSN query typed with a `;` puts more than the domain into it.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     *
     * @throws InvalidArgumentException When a value is not a non-empty string, both are set, or the client refuses one.
     */
    private function assertJetStreamDomainOrApiPrefix(#[\SensitiveParameter] array $configuration): void
    {
        $domain = $this->nonBlankStringOption($configuration, TransportOption::JETSTREAM_DOMAIN);
        $apiPrefix = $this->nonBlankStringOption($configuration, TransportOption::JETSTREAM_API_PREFIX);

        try {
            JetStreamApi::resolvePrefix($domain, $apiPrefix);
        } catch (JetStreamException) {
            throw new InvalidArgumentException(match (true) {
                $domain !== null && $apiPrefix !== null => sprintf(
                    'The %s and %s options cannot be combined: a JetStream domain stands for the API prefix $JS.<domain>.API. Set the one the server needs.',
                    TransportOption::JETSTREAM_DOMAIN->value,
                    TransportOption::JETSTREAM_API_PREFIX->value,
                ),
                $domain !== null => sprintf(
                    'Invalid %s option%s. A JetStream domain is a single subject token, without whitespace, control characters, ".", "*" or ">".',
                    TransportOption::JETSTREAM_DOMAIN->value,
                    $this->quotedIfPlain($domain),
                ),
                default => sprintf(
                    'Invalid %s option%s. A JetStream API prefix is a subject of non-empty tokens, without whitespace, control characters, "*" or ">".',
                    TransportOption::JETSTREAM_API_PREFIX->value,
                    $this->quotedIfPlain($apiPrefix ?? ''),
                ),
            });
        }
    }

    /**
     * Validates the inbox_prefix option, the prefix of every inbox the transport's client subscribes to (#195): the
     * request inbox `<prefix>.<id>.*`, and from client 2.39.1 the pull inbox `<prefix>.JS.FETCH.<id>`. It defaults to
     * null, the client's own `_INBOX`.
     *
     * A value must be a non-empty string; surrounding whitespace is ignored, and the trimmed value is stored back. The
     * rest must be a subject of non-empty tokens without whitespace, control characters, `*` or `>`, which also refuses
     * a leading, a trailing and a double dot. The client takes any string and refuses a bad prefix only at the first
     * request of each connection, so checking it here makes a mistake fail when the transport is built.
     * {@see JetStreamApi::resolvePrefix()} is not that rule: it strips a trailing dot, which the client's inboxes would
     * keep. The error repeats the value only when it is plain ({@see quotedIfPlain()}) and chains nothing.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     *
     * @throws InvalidArgumentException When the value is not a non-empty string, or not such a subject.
     */
    private function assertInboxPrefix(#[\SensitiveParameter] array &$configuration): void
    {
        $prefix = $this->nonBlankStringOption($configuration, TransportOption::INBOX_PREFIX);
        if ($prefix === null) {
            return;
        }

        if (preg_match('/^[^\x00-\x20\x7f*>.]+(?:\.[^\x00-\x20\x7f*>.]+)*$/D', $prefix) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Invalid %s option%s. An inbox prefix is a subject of non-empty tokens, without whitespace, control characters, "*" or ">".',
                TransportOption::INBOX_PREFIX->value,
                $this->quotedIfPlain($prefix),
            ));
        }

        $configuration[TransportOption::INBOX_PREFIX->value] = $prefix;
    }

    /**
     * The value of an optional string option, trimmed, or null when it is not set.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     *
     * @throws InvalidArgumentException When the option is set to anything but a string or an integer with a character
     *                                  other than whitespace.
     */
    private function nonBlankStringOption(#[\SensitiveParameter] array $configuration, TransportOption $option): ?string
    {
        $value = $configuration[$option->value] ?? null;
        if ($value === null) {
            return null;
        }

        $normalized = TypeCoercion::nonBlankStringValue($value);
        if ($normalized === null) {
            throw new InvalidArgumentException(sprintf('The %s option must be a non-empty string.', $option->value));
        }

        return $normalized;
    }

    /**
     * Validates that the de-duplication window does not exceed the stream's max age.
     *
     * NATS rejects a stream whose duplicate_window is larger than a finite max_age
     * ("duplicates window can not be larger then max age"). A max_age of 0 means unlimited, so any
     * window is valid then. Validating here turns that into a clear configuration error instead of an
     * opaque server failure at {@see \IDCT\NatsMessenger\NatsTransport::setup()} time.
     *
     * @param array<string, mixed> $configuration Merged configuration array
     */
    private function assertDuplicateWindowNotExceedingMaxAge(#[\SensitiveParameter] array $configuration): void
    {
        $maxAge = TypeCoercion::intValue($configuration[TransportOption::STREAM_MAX_AGE->value] ?? 0);
        if ($maxAge <= 0) {
            return;
        }

        // An unset window reads as 0, which never exceeds a positive max age.
        $duplicateWindowValue = TypeCoercion::intValue($configuration[TransportOption::STREAM_DUPLICATE_WINDOW->value] ?? null);
        if ($duplicateWindowValue > $maxAge) {
            throw new InvalidArgumentException(sprintf(
                'The stream_duplicate_window option (%ds) must not exceed stream_max_age (%ds): NATS rejects a duplicate window larger than the stream max age.',
                $duplicateWindowValue,
                $maxAge,
            ));
        }
    }

    /**
     * Converts a raw option value to float for numeric validation.
     *
     * @throws InvalidArgumentException If the value is not numeric
     */
    private function toNumber(#[\SensitiveParameter] mixed $value, TransportOption $option): float
    {
        // is_numeric() is the single sufficient gate: it returns false for every non-numeric input -
        // arrays, bools, null and objects included - so a separate is_int/is_float/is_string guard
        // would be redundant (it could only throw the identical error for the same inputs). It also
        // narrows the value to int|float|numeric-string for the cast below.
        if (!is_numeric($value)) {
            throw new InvalidArgumentException(sprintf('The %s option must be numeric.', $option->value));
        }

        return (float) $value;
    }

    /**
     * Resolves wire protocol for NATS client server URLs.
     *
     * Maps DSN scheme suffixes (+tls) to the "tls" protocol; everything else
     * uses plain "nats".
     */
    private function resolveTransportScheme(string $dsnScheme): string
    {
        $normalizedScheme = strtolower($dsnScheme);

        if ($normalizedScheme === 'tls' || str_ends_with($normalizedScheme, '+tls')) {
            return 'tls';
        }

        return 'nats';
    }

    /**
     * Converts a mixed value to boolean.
     *
     * Thin wrapper over {@see TypeCoercion::boolValue()} - kept so the numerous call sites in this
     * builder read fluently, while the coercion policy itself lives in one shared place.
     */
    private function toBool(#[\SensitiveParameter] mixed $value): bool
    {
        return TypeCoercion::boolValue($value);
    }

    /**
     * Converts a mixed value to a nullable string.
     *
     * Returns null for actual nulls, non-scalar types, and empty/whitespace-only strings.
     * Trims whitespace from valid string values.
     */
    private function toNullableString(#[\SensitiveParameter] mixed $value): ?string
    {
        // null is not a scalar either.
        if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    /**
     * The signer the nonce_signer option names: a service of the application that signs the server's nonce, so that the
     * seed can stay out of this process, in a KMS, an HSM, Vault or a sidecar. The option holds the service's id, and the
     * service comes from the nonce signers the transport was built with, the locator of the services tagged
     * {@see self::NONCE_SIGNER_TAG} that the bundle hands the factory. It is looked up here, when the transport is built,
     * so a name that leads to no signer fails before any connection, and the client gets the service itself.
     *
     * Only null means "no signer", as for nkey_seed. A signer needs nkey or jwt: the client signs the nonce only for one of
     * those two logins, and with neither it would send no credentials at all, so the connection would log in as the
     * server's no_auth_user or anonymously. A seed next to it would be a second signer, which is refused here, as only one
     * of them reaches the checks after this. Next to creds_file the check for nkey or jwt is left out: the file holds the
     * login, and resolveCredentialsFile() refuses the signer next to it with its own message.
     *
     * @param array<string, mixed> $configuration Merged option map
     *
     * @throws InvalidArgumentException When the option is not a non-empty string, comes with nkey_seed or, without
     *                                  creds_file, with neither nkey nor jwt, or names no service that implements
     *                                  NonceSignerInterface.
     */
    private function resolveNonceSigner(#[\SensitiveParameter] array $configuration, ?ContainerInterface $nonceSigners): ?NonceSignerInterface
    {
        $id = $configuration[TransportOption::NONCE_SIGNER->value];
        if ($id === null) {
            return null;
        }

        if (!is_string($id) || trim($id) === '') {
            throw new InvalidArgumentException(
                'The nonce_signer option must be the id of a service, a non-empty string, or null for no signer. For an '
                . 'optional signer from an environment variable use the default processor, as in %env(default::NATS_NONCE_SIGNER)%.'
            );
        }

        if ($configuration[TransportOption::NKEY_SEED->value] !== null) {
            throw new InvalidArgumentException(self::NONCE_SIGNER_STANDS_ALONE);
        }

        // The check for nkey or jwt is left out next to creds_file (see above).
        if ($configuration[TransportOption::CREDS_FILE->value] === null
            && $this->toNullableString($configuration[TransportOption::NKEY->value]) === null
            && $this->toNullableString($configuration[TransportOption::JWT->value]) === null
        ) {
            throw new InvalidArgumentException(
                'The nonce_signer option needs nkey or jwt: the client signs the server\'s nonce only for an NKey or a JWT '
                . 'login, so with neither it would send no credentials, and the connection would log in as the server\'s '
                . 'no_auth_user or anonymously. Put the public key of the signer\'s user (U...) in nkey, or the user\'s JWT in jwt.'
            );
        }

        $named = 'The nonce_signer option names the service' . $this->quotedServiceId($id);
        if ($nonceSigners === null) {
            throw new InvalidArgumentException(sprintf(
                '%s, but the transport was built without the services tagged %s to find it in. The bundle hands them to the '
                . 'transport factory. An application\'s own entry for the factory needs the argument $nonceSigners: '
                . '!tagged_locator %s, and a transport constructed directly takes them as its fifth argument.',
                $named,
                self::NONCE_SIGNER_TAG,
                self::NONCE_SIGNER_TAG,
            ));
        }

        if (!$nonceSigners->has($id)) {
            throw new InvalidArgumentException(sprintf(
                '%s, which is not one of the services tagged %s. A service that implements %s gets the tag when it is '
                . 'autoconfigured; give it the tag by hand otherwise.',
                $named,
                self::NONCE_SIGNER_TAG,
                NonceSignerInterface::class,
            ));
        }

        $signer = $nonceSigners->get($id);
        if (!$signer instanceof NonceSignerInterface) {
            throw new InvalidArgumentException(sprintf(
                '%s, which does not implement %s, so it cannot sign the server\'s nonce.',
                $named,
                NonceSignerInterface::class,
            ));
        }

        return $signer;
    }

    /**
     * A service id for an error message, in quotes and with a space before it, or nothing when it may be more than an id: up
     * to 100 word characters, dots, hyphens and backslashes, which a class name used as an id has, and not only the capital
     * letters and digits an NKey is made of, so that a seed or a public key put in the option by mistake is not repeated. A
     * value with other characters may be another credential, or the part of a DSN query after it.
     */
    private function quotedServiceId(#[\SensitiveParameter] string $id): string
    {
        return preg_match('/^[\w.\\\\-]{1,100}$/', $id) === 1 && preg_match('/^[A-Z2-7]+$/', $id) !== 1 ? " '" . $id . "'" : '';
    }

    /**
     * Builds the signer that answers the server's nonce challenge from the nkey_seed option.
     *
     * Only null means "no seed". Any other value that is not a seed is refused, an empty one included: reading it as no
     * seed would connect with whatever other credentials exist, as the server's no_auth_user or anonymously, without a word,
     * because a variable happens to be empty. %env(default::NATS_NKEY_SEED)% gives null for an optional seed.
     *
     * @param array<string, mixed> $configuration Merged option map
     *
     * @throws InvalidArgumentException When the seed is not a valid NKey user seed, or the sodium extension is missing.
     */
    private function resolveNkeySigner(#[\SensitiveParameter] array $configuration): ?NkeySeedSigner
    {
        $seed = $configuration[TransportOption::NKEY_SEED->value];
        if ($seed === null) {
            return null;
        }

        if (!is_string($seed) || trim($seed) === '') {
            throw new InvalidArgumentException(
                'The nkey_seed option must be a non-empty string, or null for no seed. For an optional seed from an environment '
                . 'variable use the default processor, as in %env(default::NATS_NKEY_SEED)%.'
            );
        }

        try {
            $signer = new NkeySeedSigner($seed);
        } catch (NatsException|\Error $invalid) {
            // Only the message goes on. The exception is not chained: its frames hold the whole seed as a string argument,
            // which the client does not mark, and one wrong character in it is easily repaired. An \Error comes from a sodium
            // function the client cannot call, such as a disabled one, and holds the seed in the same frames.
            //
            // The client says little about a seed that is not one, such as the public key or a whole .creds file, so the error
            // adds what one looks like. It does not when the fault is in sodium, as nothing is wrong with the seed then: the
            // extension is missing, a function is disabled, or sodium failed, as the polyfill's sodium_memzero() always does.
            throw new InvalidArgumentException(sprintf(
                'The NKey seed cannot be used: %s.%s',
                $invalid->getMessage(),
                $invalid instanceof NatsException && $invalid->getPrevious() === null && function_exists('sodium_crypto_sign_seed_keypair')
                    ? ' A user seed starts with SU, and a .creds file holds it under its BEGIN USER NKEY SEED line.'
                    : '',
            ));
        }

        // The client takes a seed of any key type. A server only knows users by a user key, and refuses the others in
        // its config, so such a seed could only ever get a bare Authorization Violation at connect, but for a bearer JWT,
        // whose signature the server does not check and which has no reason to come with such a seed.
        if (!str_starts_with($signer->publicKey(), 'U')) {
            throw new InvalidArgumentException(
                'The NKey seed cannot be used: it is not a user seed (SU...). A NATS user logs in with a user key, not with an '
                . 'account, operator, server, cluster or curve key.'
            );
        }

        return $signer;
    }

    /**
     * Refuses a signer next to a username, password or token, from the DSN or the options.
     *
     * The CONNECT would carry both, and a server with both kinds of users logs the connection in with the NKey and ignores
     * the rest, even a wrong password: the DSN says one user and the connection is another, in another account if the
     * server has more than one. On a server that sends no nonce the client refuses the login outright, though the password
     * alone would have worked, and a server in operator mode refuses it. A jwt stays allowed: it goes with the signer.
     *
     * The message names the option the signer came from: nkey_seed for the seed's, nonce_signer for any other.
     *
     * @throws InvalidArgumentException When a signer comes with a username, password or token.
     */
    private function assertSeedStandsAlone(
        #[\SensitiveParameter] ?NonceSignerInterface $signer,
        #[\SensitiveParameter] ?string $username,
        #[\SensitiveParameter] ?string $password,
        #[\SensitiveParameter] ?string $token,
    ): void {
        if ($signer !== null && ($username !== null || $password !== null || $token !== null)) {
            throw new InvalidArgumentException($signer instanceof NkeySeedSigner
                ? self::NKEY_SEED_STANDS_ALONE
                : self::NONCE_SIGNER_STANDS_ALONE);
        }
    }

    /**
     * The .creds file the creds_file option names, read on every connect for the JWT and the seed that signs the server's
     * nonce ({@see CredentialsFile}).
     *
     * Only null means no file. Any other value that is not a path is refused, an empty one included, as for nkey_seed:
     * %env(default::NATS_CREDS_FILE)% gives null for an optional file. The file is checked as a connect reads it, so that
     * a path that can never log in fails when the transport is built, and nothing of what was read is kept. A file
     * replaced later is read again at the next connect.
     *
     * The file holds the whole login, so no other credential may come with it, from the DSN or the options: a jwt, nkey,
     * nkey_seed or nonce_signer would contradict it, and a username, password or token would go to the server next to the
     * JWT. The signer is nkey_seed's or nonce_signer's, whichever was given: only whether there is one matters here.
     *
     * @param array<string, mixed> $configuration Merged option map
     *
     * @throws InvalidArgumentException When the value is not a path, comes with another credential, or the file cannot be
     *                                  used.
     */
    private function resolveCredentialsFile(
        #[\SensitiveParameter] array $configuration,
        #[\SensitiveParameter] ?NonceSignerInterface $signer,
        #[\SensitiveParameter] ?string $username,
        #[\SensitiveParameter] ?string $password,
        #[\SensitiveParameter] ?string $token,
    ): ?CredentialsFile {
        $path = $configuration[TransportOption::CREDS_FILE->value];
        if ($path === null) {
            return null;
        }

        if (!is_string($path) || trim($path) === '') {
            throw new InvalidArgumentException(
                'The creds_file option must be the path of a .creds file, or null for no file. For an optional file from an '
                . 'environment variable use the default processor, as in %env(default::NATS_CREDS_FILE)%.'
            );
        }

        $others = $signer !== null || $username !== null || $password !== null || $token !== null
            || $this->toNullableString($configuration[TransportOption::JWT->value]) !== null
            || $this->toNullableString($configuration[TransportOption::NKEY->value]) !== null;
        if ($others) {
            throw new InvalidArgumentException(
                'The creds_file option cannot be combined with jwt, nkey, nkey_seed, nonce_signer, a username, a password or '
                . 'a token, from the DSN or the options: the file holds the user\'s JWT and seed, and the transport logs in '
                . 'with those alone. Remove the others, or remove creds_file.'
            );
        }

        return CredentialsFile::checkedAt($path);
    }

    /**
     * The public NKey the CONNECT carries next to the signature. With a seed it is the seed's own, derived from it, which
     * the nkey option may repeat but not contradict. Another signer, from nonce_signer, cannot tell which key it signs
     * with, so there it is the nkey option as it is: a user's public key, or nothing next to a jwt. Without a signer nkey
     * is refused: the client throws before it writes the CONNECT when it has none, on every server, so that configuration
     * can never connect, and with reconnect: true it took 43 seconds to say so.
     *
     * @param array<string, mixed> $configuration Merged option map
     *
     * @throws InvalidArgumentException When nkey is set without a signer, is not the public key of the seed, or is not a
     *                                  user's public key next to another signer.
     */
    private function resolveNkey(#[\SensitiveParameter] array $configuration, #[\SensitiveParameter] ?NonceSignerInterface $signer): ?string
    {
        $configured = $this->toNullableString($configuration[TransportOption::NKEY->value]);
        if ($signer === null && $configured !== null) {
            throw new InvalidArgumentException(
                'The nkey option needs a signer, from nkey_seed or nonce_signer: the client must sign the server\'s nonce, '
                . 'so nkey alone can never connect. Put the seed (SU...) in nkey_seed and leave nkey unset, as the public '
                . 'key is derived from it, or name a service that signs the nonce in nonce_signer.'
            );
        }

        if (!$signer instanceof NkeySeedSigner) {
            // A signer from nonce_signer, or none, and then no nkey either: null. The CONNECT carries the value as it is,
            // and a tracing server logs it, so a seed put here by mistake stops here. The value is not repeated.
            if ($configured !== null && preg_match('/^U[A-Z2-7]{55}$/', $configured) !== 1) {
                throw new InvalidArgumentException(
                    'The nkey option is not the public key of a user, a U followed by 55 capital letters and digits from 2 to '
                    . '7. Next to nonce_signer it names the key the signer signs with: a seed (SU...) stays with the signer, '
                    . 'and the key of an account (A...) does not log a user in.'
                );
            }

            return $configured;
        }

        $derived = $signer->publicKey();
        if ($configured !== null && $configured !== $derived) {
            // The derived key is public. The configured value is not repeated: it may be a seed put here by mistake,
            // and an exception message reaches logs and consoles whatever zend.exception_ignore_args says.
            throw new InvalidArgumentException(sprintf(
                'The nkey option is not the public key of the configured NKey seed, which is "%s". Leave nkey unset: the '
                . 'transport derives the key from the seed.',
                $derived,
            ));
        }

        return $derived;
    }

    /**
     * The user JWT the CONNECT carries. It needs a signer: the client signs the server's nonce with it and throws before
     * it writes the CONNECT when it has none, on every server, so a JWT alone can never connect. The signer is the seed's
     * or the service nonce_signer names. For a bearer JWT the server does not check that signature, but the client asks
     * for the signer all the same.
     *
     * The CONNECT carries the value as it is, and a tracing server logs it, so one that cannot be a JWT stops here: a .creds
     * file holds a JWT and a seed, which makes the seed, or the whole file, an easy mistake. The value is not repeated.
     *
     * @param array<string, mixed> $configuration Merged option map
     *
     * @throws InvalidArgumentException When jwt is set without a signer, or does not have the three parts of a JWT.
     */
    private function resolveJwt(#[\SensitiveParameter] array $configuration, #[\SensitiveParameter] ?NonceSignerInterface $signer): ?string
    {
        $jwt = $this->toNullableString($configuration[TransportOption::JWT->value]);
        if ($jwt !== null && $signer === null) {
            throw new InvalidArgumentException(
                'The jwt option needs a signer, from nkey_seed or nonce_signer: the client signs the server\'s nonce with the '
                . 'key of the JWT\'s user and cannot connect without one. Put that user\'s seed (SU...) in nkey_seed, as a .creds '
                . 'file holds both values, or name a service that signs the nonce in nonce_signer.'
            );
        }

        // The value is trimmed, so the end of the pattern cannot be fooled by a last newline.
        if ($jwt !== null && preg_match('/^[\w-]+\.[\w-]+\.[\w-]+$/', $jwt) !== 1) {
            throw new InvalidArgumentException(
                'The jwt option is not a JWT, which has three parts separated by dots. A .creds file holds the JWT under its '
                . 'BEGIN NATS USER JWT line, and the seed, for nkey_seed, under its BEGIN USER NKEY SEED line.'
            );
        }

        return $jwt;
    }

    /**
     * Resolves a NATS credential (username or password) from an explicit option or the DSN.
     *
     * The explicit option takes precedence. The DSN component is decoded with rawurldecode()
     * (RFC 3986 userinfo semantics): %XX escapes are decoded (e.g. %40 → @, %2B → +) while a
     * literal '+' is preserved. urldecode() must NOT be used here - it would turn a literal '+'
     * in a username/password into a space and silently corrupt the credential.
     *
     * @param array<string, mixed> $components    Parsed DSN components
     * @param array<string, mixed> $configuration Merged option map
     * @param TransportOption       $option        Explicit-option key (USERNAME or PASSWORD)
     * @param string                $componentKey  DSN component key ('user' or 'pass')
     */
    private function resolveCredential(#[\SensitiveParameter] array $components, #[\SensitiveParameter] array $configuration, TransportOption $option, string $componentKey): ?string
    {
        $configured = $this->normalizeCredential($configuration[$option->value] ?? null);
        if ($configured !== null) {
            return $configured;
        }

        $value = $components[$componentKey] ?? null;

        return is_string($value) ? $this->normalizeCredential(rawurldecode($value)) : null;
    }

    /**
     * Normalizes a credential value: maps null, non-scalar, and the empty string to null.
     *
     * Unlike toNullableString() this does NOT trim, because leading or trailing whitespace can be a
     * significant part of a username or password and trimming it would silently corrupt the credential.
     */
    private function normalizeCredential(#[\SensitiveParameter] mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
            return null;
        }

        $string = (string) $value;

        return $string === '' ? null : $string;
    }

    /**
     * Extracts a required non-empty string from DSN components.
     *
     * @param array<string, mixed> $components Parsed DSN components
     * @param string               $key        Component key (e.g. 'host')
     *
     * @throws InvalidArgumentException If the key is missing or empty
     */
    private function requiredString(#[\SensitiveParameter] array $components, string $key): string
    {
        $value = $components[$key] ?? null;

        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException('The given NATS DSN is invalid.');
        }

        return $value;
    }
}
