Feature: A transport on a leaf node
  Tests a transport connected to a NATS leaf node without JetStream of its
  own, whose hub runs JetStream under a domain. With jetstream_domain the
  transport's JetStream API requests go to $JS.hub.API., which the leaf node
  forwards to the hub. Verification: setup, sending, the message count and a
  worker all work through the leaf node, and without the option the setup
  meets no JetStream responder.

  Background:
    Given the NATS hub with a JetStream domain and its leaf node are running

  @leafnode
  Scenario: A transport on the leaf node with the hub's JetStream domain sets up, sends, counts and consumes
    Given I have a messenger transport on the leaf node with the hub's JetStream domain
    And the NATS stream is set up
    And the test files directory is clean
    When I send 3 messages to the transport
    Then the messenger stats should show 3 messages waiting
    When I start a messenger consumer
    And I wait for messages to be consumed
    Then all 3 messages should be consumed
    And the messenger stats should show 0 messages waiting

  @leafnode
  Scenario: A transport on the leaf node without a JetStream domain meets no JetStream responder
    Given I have a messenger transport on the leaf node without a JetStream domain
    When I run the messenger setup command
    Then the setup should fail saying "No JetStream responder for subject $JS.API.STREAM.INFO.stream"

  # The leaf node runs 2.11, which has no message schedules, and its hub a release that has them. The transport goes by
  # the API level of the hub's JetStream, which it asks under the domain, not by the leaf node's release: up to 5.12.2
  # it refused the setup and every delayed send here. The oldest-server job skips @delayed: its hub runs 2.10.
  @leafnode @delayed
  Scenario: A transport with scheduled messages on a leaf node older than 2.12 sets up and its delayed messages arrive through the hub
    Given the leaf node older than message schedules is running
    And I have a messenger transport with scheduled messages on the older leaf node with the hub's JetStream domain
    And the NATS stream is set up
    And the stream on the hub should allow message schedules
    And the test files directory is clean
    When I send 3 messages with 2000 milliseconds delay to the transport
    Then the messenger stats should show 0 messages waiting
    When I start 1 consumer that processes 3 messages
    And I wait for the consumers to finish
    Then 3 messages should have been processed by the consumers
    And the test files directory should contain exactly 3 files
