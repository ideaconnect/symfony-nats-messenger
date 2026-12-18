Feature: A NATS transport without a consumer
  With without_consumer the transport's setup creates the stream and no consumer. The transport is sent to, and its
  messages are listed, shown, retried and removed by their stream sequence, read from the stream itself. Nothing consumes
  it: messenger:consume is refused. It is for a failure transport that no worker consumes.

  # Two messages that always fail, each retried once on the transport, end in the failure transport as the stream
  # sequences 1 and 2. The failure stream never gets a consumer: not from its setup, not from the sends of the worker,
  # and not from the commands that read it.
  @failed_messages @without_consumer
  Scenario: The failed messages of a failure transport without a consumer are listed, shown, retried and removed
    Given NATS server is running
    And I have a messenger transport with a failure transport without a consumer configured
    And the NATS stream is set up
    And the failure stream is set up
    Then the failure stream should have no consumer
    When I send 2 always-failing messages
    And I start a messenger consumer that stops after 4 deliveries
    And I wait for the consumer to finish or timeout
    Then the failure stream should hold 2 messages
    And the failure stream should have no consumer
    When I list the failed messages
    Then the failed messages listed should be:
      | id | error                                   |
      | 1  | Message 1 is configured to always fail. |
      | 2  | Message 2 is configured to always fail. |
    When I show the failed message 2
    Then the failed message shown should have failed with "RuntimeException" saying "Message 2 is configured to always fail."
    When the failing message 1 is fixed
    And I retry the failed message 1
    Then the failing message 1 should have been handled on attempt 3
    And the failure stream should hold 1 message
    When I remove the failed message 2
    Then the failure stream should hold 0 messages
    And the failure stream should have no consumer

  @failed_messages @without_consumer
  Scenario: A transport without a consumer cannot be consumed
    Given NATS server is running
    And I have a messenger transport with a failure transport without a consumer configured
    And the failure stream is set up
    Then consuming the failure transport should be refused for its lack of a consumer
    And the failure stream should have no consumer
