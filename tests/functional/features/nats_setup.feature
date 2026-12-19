Feature: NATS Stream Setup
  Tests stream lifecycle management: creation with max_age, idempotent re-setup
  of existing streams, memory storage, per-subject limits, multi-subject merging,
  error handling when NATS is unavailable, and end-to-end message flow.
  Verification uses JetStream API queries, messenger:stats, console output parsing,
  and marker-file counting.

  Background:
    Given NATS server is running

  @maxage
  Scenario Outline: Setup NATS stream with max age configuration
    Given I have a messenger transport configured with max age of 15 minutes using "<serializer>"
    When I run the messenger setup command
    Then the NATS stream should be created successfully
    And the stream should have a max age of 15 minutes
    And the stream should be configured with the correct subject

    Examples:
      | serializer                                       |
      | messenger.transport.native_php_serializer        |
      | IDCT\NatsMessenger\Serializer\IgbinarySerializer |

  @existing
  Scenario Outline: Setup command handles existing streams gracefully
    Given I have a messenger transport configured with max age of 15 minutes using "<serializer>"
    And the NATS stream already exists
    When I run the messenger setup command
    Then the setup should complete successfully
    And the existing stream configuration should be preserved

    Examples:
      | serializer                                       |
      | messenger.transport.native_php_serializer        |
      | IDCT\NatsMessenger\Serializer\IgbinarySerializer |

  @storage
  Scenario: Setup NATS stream with memory storage
    Given I have a messenger transport configured with memory stream storage
    When I run the messenger setup command
    Then the NATS stream should be created successfully
    And the stream should use memory storage

  @per-subject-limit
  Scenario: Setup NATS stream with max messages per subject configuration
    Given I have a messenger transport configured with max messages per subject of 5
    When I run the messenger setup command
    Then the NATS stream should be created successfully
    And the stream should have max messages per subject of 5

  @shared-stream
  Scenario: Setup command merges subjects for transports sharing one stream
    Given I have two messenger transports sharing the same stream with subjects "orders.created" and "payments.created"
    When I run the messenger setup command for both shared transports
    Then the setup should complete successfully
    And the stream should include the shared subjects

  @shared-stream
  Scenario: Setup leaves the topic out of a stream whose wildcard subject already covers it, and still sets up and consumes
    Given I have a messenger transport configured with max age of 15 minutes
    And the NATS stream already exists with subjects "test.>"
    And the test files directory is clean
    When I run the messenger setup command
    Then the setup should complete successfully
    And the stream's subjects should be exactly "test.>"
    And the durable consumer "client" should filter on "test.messages"
    When I send 1 messages to the transport
    Then the messenger stats should show 1 messages waiting
    When I start a messenger consumer
    And I wait for messages to be consumed
    Then all 1 messages should be consumed

  Scenario: Setup command fails gracefully when NATS is unavailable
    Given NATS server is not running
    And I have a messenger transport configured with max age of 15 minutes using "IDCT\NatsMessenger\Serializer\IgbinarySerializer"
    When I run the messenger setup command
    Then the setup should fail with a connection error
    And the error message should be descriptive

  @flow
  Scenario Outline: Complete message flow - send, check stats, consume, verify
    Given I have a messenger transport configured with max age of 15 minutes using "<serializer>"
    And the NATS stream is set up

    When I send 10 messages to the transport
    Then the messenger stats should show 10 messages waiting
    When I start a messenger consumer
    And I wait for messages to be consumed
    Then all 10 messages should be consumed
    And the messenger stats should show 0 messages waiting

    Examples:
      | serializer                                       |
      | messenger.transport.native_php_serializer        |
      | IDCT\NatsMessenger\Serializer\IgbinarySerializer |

  @partial
  Scenario Outline: Partial message consumption with multiple consumers
    Given I have a messenger transport configured with max age of 15 minutes using "<serializer>"
    And the NATS stream is set up
    When I run the messenger setup command
    Then the setup should complete successfully
    When I send 10 messages to the transport
    Then the messenger stats should show 10 messages waiting
    When I start 2 consumers that each process 3 messages
    And I wait for the consumers to finish
    Then 6 messages should have been processed by the consumers

    Examples:
      | serializer                                       |
      | messenger.transport.native_php_serializer        |
      | IDCT\NatsMessenger\Serializer\IgbinarySerializer |

  @high
  Scenario Outline: High-volume message processing with file output verification
    Given I have a messenger transport configured with max age of 15 minutes using "<serializer>"
    And the NATS stream is set up
    And the test files directory is clean
    When I send 1000 messages to the transport
    Then the messenger stats should show 1000 messages waiting
    When I start 2 consumers that each process 200 messages
    And I wait for the consumers to finish
    Then the test files directory should contain exactly 400 files
    And the messenger stats should show exactly 600 messages waiting
    When I start 3 consumers that each process 200 messages
    And I wait for the consumers to finish
    Then the messenger stats should show exactly 0 messages waiting
    And the test files directory should contain exactly 1000 files

    Examples:
      | serializer                                       |
      | messenger.transport.native_php_serializer        |
      | IDCT\NatsMessenger\Serializer\IgbinarySerializer |