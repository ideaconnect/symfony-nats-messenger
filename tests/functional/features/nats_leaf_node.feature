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
