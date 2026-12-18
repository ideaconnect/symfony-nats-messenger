<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Options;

/**
 * Enum of all recognized transport configuration option keys.
 *
 * Each case maps to a string key used in DSN query parameters, YAML transport config,
 * and the internal merged options array. Grouped by function:
 *
 * **Consumer & Batching:** CONSUMER, BATCHING, MAX_BATCH_TIMEOUT, CONNECTION_TIMEOUT,
 *                          MAX_ACK_PENDING, INACTIVE_THRESHOLD, REPLAY_POLICY
 * **Connection:** PING_AFTER_IDLE, REQUEST_TIMEOUT, RECONNECT, MAX_RECONNECT_ATTEMPTS, RESEND_ON_RECONNECT,
 *                 JETSTREAM_DOMAIN, JETSTREAM_API_PREFIX, INBOX_PREFIX
 * **Stream Limits:** STREAM_MAX_AGE, STREAM_MAX_BYTES, STREAM_MAX_MESSAGES,
 *                    STREAM_MAX_MESSAGES_PER_SUBJECT, STREAM_MAX_MESSAGE_SIZE, STREAM_MAX_CONSUMERS,
 *                    STREAM_STORAGE, STREAM_REPLICAS
 * **Stream Policy:** STREAM_RETENTION, STREAM_DISCARD, STREAM_DUPLICATE_WINDOW, STREAM_COMPRESSION,
 *                    STREAM_DESCRIPTION, STREAM_DENY_DELETE, STREAM_DENY_PURGE, STREAM_ALLOW_DIRECT,
 *                    STREAM_ALLOW_ROLLUP_HEADERS
 * **Stream Placement:** STREAM_PLACEMENT_CLUSTER, STREAM_PLACEMENT_TAGS
 * **Stream Metadata:** STREAM_METADATA
 * **Subjects:** ADDITIONAL_SUBJECTS
 * **Retry Strategy:** RETRY_HANDLER, RETRY_VIA, NAK_DELAY, ACK_WAIT, MAX_DELIVER, BACKOFF
 * **Acknowledgement:** ACK_SYNC
 * **Deduplication:** DEDUPLICATE
 * **Scheduling:** SCHEDULED_MESSAGES
 * **Provisioning:** AUTO_SETUP
 * **TLS:** TLS_REQUIRED, TLS_HANDSHAKE_FIRST, TLS_CA_FILE, TLS_CERT_FILE, TLS_KEY_FILE,
 *          TLS_KEY_PASSPHRASE, TLS_PEER_NAME, TLS_VERIFY_PEER
 * **Authentication:** TOKEN, JWT, NKEY, NKEY_SEED, CREDS_FILE, USERNAME, PASSWORD, NONCE_SIGNER
 */
enum TransportOption: string
{
    case CONSUMER = 'consumer';
    case WITHOUT_CONSUMER = 'without_consumer';
    case BATCHING = 'batching';
    case MAX_BATCH_TIMEOUT = 'max_batch_timeout';
    case CONNECTION_TIMEOUT = 'connection_timeout';
    case PING_AFTER_IDLE = 'ping_after_idle';
    case REQUEST_TIMEOUT = 'request_timeout';
    case RECONNECT = 'reconnect';
    case MAX_RECONNECT_ATTEMPTS = 'max_reconnect_attempts';
    case RESEND_ON_RECONNECT = 'resend_on_reconnect';
    case JETSTREAM_DOMAIN = 'jetstream_domain';
    case JETSTREAM_API_PREFIX = 'jetstream_api_prefix';
    case INBOX_PREFIX = 'inbox_prefix';
    case MAX_ACK_PENDING = 'max_ack_pending';
    case INACTIVE_THRESHOLD = 'inactive_threshold';
    case REPLAY_POLICY = 'replay_policy';
    case STREAM_MAX_AGE = 'stream_max_age';
    case STREAM_MAX_BYTES = 'stream_max_bytes';
    case STREAM_MAX_MESSAGES = 'stream_max_messages';
    case STREAM_MAX_MESSAGES_PER_SUBJECT = 'stream_max_messages_per_subject';
    case STREAM_MAX_MESSAGE_SIZE = 'stream_max_message_size';
    case STREAM_MAX_CONSUMERS = 'stream_max_consumers';
    case STREAM_STORAGE = 'stream_storage';
    case STREAM_REPLICAS = 'stream_replicas';
    case STREAM_RETENTION = 'stream_retention';
    case STREAM_DISCARD = 'stream_discard';
    case STREAM_DUPLICATE_WINDOW = 'stream_duplicate_window';
    case STREAM_COMPRESSION = 'stream_compression';
    case STREAM_DESCRIPTION = 'stream_description';
    case STREAM_DENY_DELETE = 'stream_deny_delete';
    case STREAM_DENY_PURGE = 'stream_deny_purge';
    case STREAM_ALLOW_DIRECT = 'stream_allow_direct';
    case STREAM_ALLOW_ROLLUP_HEADERS = 'stream_allow_rollup_headers';
    case STREAM_PLACEMENT_CLUSTER = 'stream_placement_cluster';
    case STREAM_PLACEMENT_TAGS = 'stream_placement_tags';
    case STREAM_METADATA = 'stream_metadata';
    case ADDITIONAL_SUBJECTS = 'additional_subjects';
    case RETRY_HANDLER = 'retry_handler';
    case RETRY_VIA = 'retry_via';
    case NAK_DELAY = 'nak_delay';
    case ACK_WAIT = 'ack_wait';
    case MAX_DELIVER = 'max_deliver';
    case BACKOFF = 'backoff';
    case SCHEDULED_MESSAGES = 'scheduled_messages';
    case ACK_SYNC = 'ack_sync';
    case DEDUPLICATE = 'deduplicate';
    case AUTO_SETUP = 'auto_setup';

    case TLS_REQUIRED = 'tls_required';
    case TLS_HANDSHAKE_FIRST = 'tls_handshake_first';
    case TLS_CA_FILE = 'tls_ca_file';
    case TLS_CERT_FILE = 'tls_cert_file';
    case TLS_KEY_FILE = 'tls_key_file';
    case TLS_KEY_PASSPHRASE = 'tls_key_passphrase';
    case TLS_PEER_NAME = 'tls_peer_name';
    case TLS_VERIFY_PEER = 'tls_verify_peer';

    case TOKEN = 'token';
    case JWT = 'jwt';
    case NKEY = 'nkey';
    case NKEY_SEED = 'nkey_seed';
    // The path of a .creds file, read on every connect. A path is no secret, so it is not a credential.
    case CREDS_FILE = 'creds_file';
    case USERNAME = 'username';
    case PASSWORD = 'password';
    case NONCE_SIGNER = 'nonce_signer';

    /**
     * Whether the option holds a credential: a value no error repeats, and that an "&" not encoded as "%26" would cut
     * into the name of another option in the DSN query.
     */
    public function isCredential(): bool
    {
        return match ($this) {
            self::TLS_KEY_PASSPHRASE, self::TOKEN, self::JWT, self::NKEY, self::NKEY_SEED, self::USERNAME, self::PASSWORD => true,
            default => false,
        };
    }

    /**
     * The options that hold a credential ({@see isCredential()}), in the order of the cases.
     *
     * @return list<self>
     */
    public static function credentials(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $option): bool => $option->isCredential()));
    }
}
