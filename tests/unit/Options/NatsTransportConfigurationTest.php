<?php

namespace IDCT\NatsMessenger\Tests\Unit\Options;

use IDCT\NATS\Core\NatsClient;
use IDCT\NATS\JetStream\Enum\DiscardPolicy;
use IDCT\NATS\JetStream\Enum\ReplayPolicy;
use IDCT\NATS\JetStream\Enum\RetentionPolicy;
use IDCT\NATS\JetStream\Enum\StorageBackend;
use IDCT\NatsMessenger\Options\NatsTransportConfiguration;
use IDCT\NatsMessenger\Options\StreamCompression;
use PHPUnit\Framework\TestCase;

final class NatsTransportConfigurationTest extends TestCase
{
    public function testTypedAccessorsNormalizeScalarValues(): void
    {
        $configuration = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [
                'consumer' => 123,
                'batching' => '0',
                'max_batch_timeout' => '0.001',
                'stream_max_age' => '-5',
                'stream_max_bytes' => '1024',
                'stream_max_messages' => '500',
                'stream_max_messages_per_subject' => '25',
                'stream_storage' => 'memory',
                'stream_replicas' => '-1',
                'nak_delay' => '-2',
                'backoff' => ['-1', 0, '1.5'],
            ],
            natsRetryHandlerEnabled: true,
        );

        self::assertSame('123', $configuration->consumer());
        self::assertSame(1, $configuration->batching());
        self::assertSame(1, $configuration->maxBatchTimeoutMs());
        self::assertSame(0, $configuration->streamMaxAgeSeconds());
        self::assertSame(1024, $configuration->streamMaxBytes());
        self::assertSame(500, $configuration->streamMaxMessages());
        self::assertSame(25, $configuration->streamMaxMessagesPerSubject());
        self::assertSame(StorageBackend::Memory, $configuration->streamStorage());
        self::assertSame(1, $configuration->streamReplicas());
        self::assertTrue($configuration->isNatsRetryHandlerEnabled());
        // Delays never read below 0 ms, and a backoff entry of 0 stays 0.
        self::assertSame(0, $configuration->nakDelayMs());
        self::assertSame([0, 0, 1500], $configuration->backoffMs());
    }

    public function testTypedAccessorsProvideDefaults(): void
    {
        $configuration = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
        );

        self::assertSame('client', $configuration->consumer());
        self::assertSame(1, $configuration->batching());
        self::assertSame(1000, $configuration->maxBatchTimeoutMs());
        self::assertSame(0, $configuration->streamMaxAgeSeconds());
        self::assertNull($configuration->streamMaxBytes());
        self::assertNull($configuration->streamMaxMessages());
        self::assertNull($configuration->streamMaxMessagesPerSubject());
        self::assertSame(StorageBackend::File, $configuration->streamStorage());
        self::assertSame(1, $configuration->streamReplicas());
        self::assertFalse($configuration->isNatsRetryHandlerEnabled());
        self::assertSame(1.0, $configuration->connectionTimeoutSeconds());
        self::assertSame(0, $configuration->nakDelayMs());
    }

    public function testTypedAccessorsTruncateFloatValues(): void
    {
        $configuration = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [
                'batching' => 3.7,
                'stream_max_bytes' => 2048.9,
                'stream_max_messages' => 100.1,
                'stream_max_messages_per_subject' => 7.9,
                'stream_replicas' => 2.5,
            ],
            natsRetryHandlerEnabled: false,
        );

        self::assertSame(3, $configuration->batching());
        self::assertSame(2048, $configuration->streamMaxBytes());
        self::assertSame(100, $configuration->streamMaxMessages());
        self::assertSame(7, $configuration->streamMaxMessagesPerSubject());
        self::assertSame(2, $configuration->streamReplicas());
    }

    public function testScheduledMessagesAccessorReturnsConstructorValue(): void
    {
        $enabled = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
            scheduledMessagesEnabled: true,
        );

        $disabled = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
            scheduledMessagesEnabled: false,
        );

        self::assertTrue($enabled->isScheduledMessagesEnabled());
        self::assertFalse($disabled->isScheduledMessagesEnabled());
    }

    public function testDeduplicationAccessorReturnsConstructorValueAndDefaultsToFalse(): void
    {
        $enabled = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
            deduplicationEnabled: true,
        );

        $default = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
        );

        self::assertTrue($enabled->isDeduplicationEnabled());
        self::assertFalse($default->isDeduplicationEnabled());
    }

    public function testAckSyncAccessorReturnsConstructorValueAndDefaultsToFalse(): void
    {
        $enabled = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
            ackSyncEnabled: true,
        );

        $default = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
        );

        self::assertTrue($enabled->isAckSyncEnabled());
        self::assertFalse($default->isAckSyncEnabled());
    }

    public function testScheduledMessagesDefaultsToFalse(): void
    {
        $configuration = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
        );

        self::assertFalse($configuration->isScheduledMessagesEnabled());
    }

    public function testNewStreamAndConsumerAccessorsReturnConfiguredValues(): void
    {
        $configuration = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [
                'stream_retention' => 'workqueue',
                'stream_discard' => 'new',
                'stream_duplicate_window' => '30',
                'stream_max_message_size' => '1048576',
                'stream_max_consumers' => '4',
                'stream_compression' => 's2',
                'stream_description' => 'demo stream',
                'stream_deny_delete' => true,
                'stream_deny_purge' => '1',
                'stream_allow_direct' => 'true',
                'stream_allow_rollup_headers' => false,
                'max_ack_pending' => '256',
                'inactive_threshold' => '2',
                'replay_policy' => 'original',
            ],
            natsRetryHandlerEnabled: false,
        );

        self::assertSame(RetentionPolicy::WorkQueue, $configuration->streamRetention());
        self::assertSame(DiscardPolicy::New, $configuration->streamDiscard());
        self::assertSame(30, $configuration->streamDuplicateWindowSeconds());
        self::assertSame(1048576, $configuration->streamMaxMessageSize());
        self::assertSame(4, $configuration->streamMaxConsumers());
        self::assertSame(StreamCompression::S2, $configuration->streamCompression());
        self::assertSame('demo stream', $configuration->streamDescription());
        self::assertTrue($configuration->streamDenyDelete());
        self::assertTrue($configuration->streamDenyPurge());
        self::assertTrue($configuration->streamAllowDirect());
        self::assertFalse($configuration->streamAllowRollupHeaders());
        self::assertSame(256, $configuration->maxAckPending());
        self::assertSame(2000, $configuration->inactiveThresholdMs());
        self::assertSame(ReplayPolicy::Original, $configuration->replayPolicy());
    }

    public function testNewStreamAndConsumerAccessorsDefaultToNull(): void
    {
        $configuration = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
        );

        self::assertNull($configuration->streamRetention());
        self::assertNull($configuration->streamDiscard());
        self::assertNull($configuration->streamDuplicateWindowSeconds());
        self::assertNull($configuration->streamMaxMessageSize());
        self::assertNull($configuration->streamMaxConsumers());
        self::assertNull($configuration->streamCompression());
        self::assertNull($configuration->streamDescription());
        self::assertNull($configuration->streamDenyDelete());
        self::assertNull($configuration->streamDenyPurge());
        self::assertNull($configuration->streamAllowDirect());
        self::assertNull($configuration->streamAllowRollupHeaders());
        self::assertNull($configuration->maxAckPending());
        self::assertNull($configuration->inactiveThresholdMs());
        self::assertNull($configuration->replayPolicy());
    }

    public function testInactiveThresholdIsClampedToAtLeastOneMillisecond(): void
    {
        $configuration = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: ['inactive_threshold' => '0.0001'],
            natsRetryHandlerEnabled: false,
        );

        self::assertSame(1, $configuration->inactiveThresholdMs());
    }

    /**
     * The PING to an idle connection waits connection_timeout, the same seconds the dial gets, with the same
     * 1 ms floor; ping_after_idle never reads below 0.
     */
    public function testConnectionTimeoutAndPingAfterIdleAccessors(): void
    {
        $configuration = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: ['connection_timeout' => '2.5', 'ping_after_idle' => '-3'],
            natsRetryHandlerEnabled: false,
        );
        self::assertSame(2.5, $configuration->connectionTimeoutSeconds());
        self::assertSame(0.0, $configuration->pingAfterIdleSeconds());

        $defaults = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: ['connection_timeout' => 0.0001],
            natsRetryHandlerEnabled: false,
        );
        self::assertSame(0.001, $defaults->connectionTimeoutSeconds());
        self::assertSame(30.0, $defaults->pingAfterIdleSeconds());
    }

    /** A configuration built without the argument has a consumer: the default of without_consumer is false. */
    public function testWithoutConsumerAccessorReturnsConstructorValue(): void
    {
        $without = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
            withoutConsumer: true,
        );

        $default = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
        );

        self::assertTrue($without->isWithoutConsumer());
        self::assertFalse($default->isWithoutConsumer());
    }

    public function testAutoSetupAccessorReturnsConstructorValue(): void
    {
        $enabled = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
            autoSetupEnabled: true,
        );

        $disabled = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
        );

        self::assertTrue($enabled->isAutoSetupEnabled());
        self::assertFalse($disabled->isAutoSetupEnabled());
    }

    public function testStreamPlacementAccessorsBuildThePlacementBlock(): void
    {
        $both = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: ['stream_placement_cluster' => 'east', 'stream_placement_tags' => ['ssd', 'fast']],
            natsRetryHandlerEnabled: false,
        );
        $tagsOnly = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: ['stream_placement_tags' => 'ssd, fast'],
            natsRetryHandlerEnabled: false,
        );
        $clusterOnly = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: ['stream_placement_cluster' => ' east '],
            natsRetryHandlerEnabled: false,
        );

        self::assertSame('east', $both->streamPlacementCluster());
        self::assertSame(['ssd', 'fast'], $both->streamPlacementTags());
        self::assertSame(['cluster' => 'east', 'tags' => ['ssd', 'fast']], $both->streamPlacement());
        self::assertSame(['tags' => ['ssd', 'fast']], $tagsOnly->streamPlacement());
        self::assertSame(['cluster' => 'east'], $clusterOnly->streamPlacement());
    }

    public function testStreamPlacementAccessorsTreatBlankAndMissingValuesAsUnset(): void
    {
        $blank = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: ['stream_placement_cluster' => '   ', 'stream_placement_tags' => ['', '  ']],
            natsRetryHandlerEnabled: false,
        );
        $missing = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
        );
        // Types the builder rejects read as unset here too, instead of becoming the cluster "1".
        $wrongType = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: ['stream_placement_cluster' => true],
            natsRetryHandlerEnabled: false,
        );

        self::assertNull($blank->streamPlacementCluster());
        self::assertNull($blank->streamPlacementTags());
        self::assertNull($blank->streamPlacement());
        self::assertNull($missing->streamPlacementCluster());
        self::assertNull($missing->streamPlacementTags());
        self::assertNull($missing->streamPlacement());
        self::assertNull($wrongType->streamPlacementCluster());
        self::assertNull($wrongType->streamPlacement());
    }

    public function testReconnectAccessorsReadTheOptions(): void
    {
        $configured = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: ['reconnect' => 'yes', 'max_reconnect_attempts' => '7'],
            natsRetryHandlerEnabled: false,
        );
        $defaults = new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: [],
            natsRetryHandlerEnabled: false,
        );

        self::assertTrue($configured->isReconnectEnabled());
        self::assertSame(7, $configured->maxReconnectAttempts());
        self::assertFalse($defaults->isReconnectEnabled());
        self::assertNull($defaults->maxReconnectAttempts());
    }

    /**
     * The accessor reads the map as the builder stores it, and a raw one the same way: names trimmed, integer
     * values as strings. Missing, empty, or of a type the builder rejects, it is null: the metadata stays untouched.
     */
    public function testStreamMetadataAccessorReadsTheMapAndTreatsAnythingElseAsUnset(): void
    {
        $configuration = static fn (array $options): NatsTransportConfiguration => new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: $options,
            natsRetryHandlerEnabled: false,
        );

        self::assertSame(['group' => 'odds', 'shard' => '7'], $configuration(['stream_metadata' => [' group ' => 'odds', 'shard' => 7]])->streamMetadata());
        self::assertNull($configuration([])->streamMetadata());
        self::assertNull($configuration(['stream_metadata' => null])->streamMetadata());
        self::assertNull($configuration(['stream_metadata' => []])->streamMetadata());
        self::assertNull($configuration(['stream_metadata' => ['  ' => 'x']])->streamMetadata());
        self::assertNull($configuration(['stream_metadata' => 'group:odds'])->streamMetadata());
    }

    /**
     * A null value names an entry to remove: the accessor of the entries to set leaves it out, and the one of the
     * removals has its name, trimmed, and nothing else. A raw option of another type has none.
     */
    public function testStreamMetadataRemovalsAccessorReadsTheNamesGivenNull(): void
    {
        $configuration = static fn (array $options): NatsTransportConfiguration => new NatsTransportConfiguration(
            topic: 'topic',
            streamName: 'stream',
            client: new NatsClient(),
            options: $options,
            natsRetryHandlerEnabled: false,
        );

        $mixed = $configuration(['stream_metadata' => ['group' => 'odds', ' team ' => null, 7 => null, '  ' => null, 'note' => '']]);
        self::assertSame(['group' => 'odds', 'note' => ''], $mixed->streamMetadata());
        self::assertSame(['team', '7'], $mixed->streamMetadataRemovals());

        self::assertSame([], $configuration([])->streamMetadataRemovals());
        self::assertSame([], $configuration(['stream_metadata' => ['group' => 'odds']])->streamMetadataRemovals());
        self::assertSame([], $configuration(['stream_metadata' => 'team'])->streamMetadataRemovals());
        self::assertNull($configuration(['stream_metadata' => ['team' => null]])->streamMetadata());
    }
}
