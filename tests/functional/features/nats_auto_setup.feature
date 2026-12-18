Feature: NATS Auto Setup
  Tests the auto_setup option, which makes the transport provision the stream
  and its durable pull consumer itself instead of requiring
  messenger:setup-transports. These scenarios cover the two things unit tests
  with mocked JetStream cannot prove: that a real NATS server ends up with the
  stream and consumer without the setup command ever running, and that a
  consumer removed from the server (as NATS itself does after
  inactive_threshold) is recreated on the next pull instead of leaving the
  worker polling a consumer that no longer exists.

  Background:
    Given NATS server is running

  @auto-setup
  Scenario: Auto setup provisions the stream and consumer on the first send
    Given I have a messenger transport configured with auto setup enabled
    When I send 3 messages to the transport
    Then the NATS stream should exist
    And the NATS stream should have a consumer named "client"

  # This covers the worker-restart path: messenger:consume starts a fresh process, so a new transport
  # instance provisions on its first pull. The in-process recovery path, where the SAME instance sees
  # the 503 that a deleted consumer produces and re-provisions, is covered by the unit tests
  # (testAutoSetupReprovisionsForEveryMissingResourceStatus) because Behat drives the transport through
  # a separate console process and cannot observe a single instance across the deletion.
  @auto-setup
  Scenario: A worker started after the consumer was removed re-provisions it
    Given I have a messenger transport configured with auto setup enabled
    When I send 3 messages to the transport
    And the durable consumer "client" is deleted from JetStream
    And I start a messenger consumer
    And I wait for messages to be consumed
    Then all 3 messages should be consumed
    And the NATS stream should have a consumer named "client"

  @auto-setup
  Scenario: Without auto setup the stream is not provisioned implicitly
    Given I have a messenger transport configured with auto setup disabled
    Then the NATS stream should not exist

  # An application that only sends, with auto setup on, next to the consuming application's consumer "worker" on a
  # work-queue stream (#237): the send's setup creates the transport's own consumer "client", which NATS refuses
  # (err_code 10100) since a work-queue stream lets one consumer read a subject. The send fails naming "worker" and
  # auto_setup, and publishes nothing.
  @auto-setup
  Scenario: A send with auto setup next to the worker's consumer on a work-queue stream fails naming it
    Given I have a messenger transport configured with the DSN query "stream_retention=workqueue&consumer=worker"
    And I run the messenger setup command
    And the NATS stream should have a consumer named "worker"
    When I have a messenger transport configured with the DSN query "stream_retention=workqueue&auto_setup=true"
    Then sending a message should fail naming the consumer "worker" that reads the work-queue stream
    And the NATS stream should have only the consumer "worker"
    And the NATS stream should hold 0 messages

  # The way out the refusal names first: auto setup off for the application that only sends. Its sends create no
  # consumer, the consuming application's consumer reads and acknowledges them, and the stream keeps nothing after.
  @auto-setup
  Scenario Outline: An application that only sends with auto setup off leaves the <retention> stream to the worker's consumer
    Given the test files directory is clean
    And I have a messenger transport configured with the DSN query "stream_retention=<retention>&consumer=worker"
    And I run the messenger setup command
    And the NATS stream should have a consumer named "worker"
    When I have a messenger transport configured with the DSN query "stream_retention=<retention>"
    And I send 2 messages to the transport
    And I have a messenger transport configured with the DSN query "stream_retention=<retention>&consumer=worker"
    And I start a messenger consumer
    And I wait for messages to be consumed
    Then all 2 messages should be consumed
    And the NATS stream should have only the consumer "worker"
    And the NATS stream should hold 0 messages

    Examples:
      | retention |
      | workqueue |
      | interest  |
