Feature: Listing, showing, retrying and removing messages on a NATS transport
  The transport implements Symfony Messenger's ListableReceiverInterface (#217): the id of a message is its stream
  sequence, a listing reads the stream from the consumer's ack floor on without consuming anything, and a message read
  so is deleted from the stream when Symfony is done with it. Symfony's messenger:failed:show, messenger:failed:retry and
  messenger:failed:remove work on a NATS failure transport, and messenger:show (Symfony Messenger 8.2) on any NATS
  transport.

  # Two messages that always fail, each retried once on the transport, end in the failure transport as the stream
  # sequences 1 and 2. The handler of the first is then fixed, as a fix deployed before a retry would be.
  @failed_messages
  Scenario: The failed messages of a NATS failure transport are listed, shown, retried and removed by id
    Given NATS server is running
    And I have a messenger transport with failure transport configured
    And the NATS stream is set up
    And the failure stream is set up
    When I send 2 always-failing messages
    And I start a messenger consumer that stops after 4 deliveries
    And I wait for the consumer to finish or timeout
    Then the failure stream should hold 2 messages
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
    When I list the failed messages
    Then the failed messages listed should be:
      | id | error                                   |
      | 2  | Message 2 is configured to always fail. |
    When I remove the failed message 2
    Then the failure stream should hold 0 messages

  # Without ids, messenger:failed:retry lists one message, handles it and lists again until nothing is left. It never
  # ended while the ack() or reject() of a listed message settled it as a delivery and left it stored.
  @failed_messages
  Scenario: Retrying every failed message of a NATS failure transport handles each once and ends
    Given NATS server is running
    And I have a messenger transport with failure transport configured
    And the NATS stream is set up
    And the failure stream is set up
    When I send 2 always-failing messages
    And I start a messenger consumer that stops after 4 deliveries
    And I wait for the consumer to finish or timeout
    Then the failure stream should hold 2 messages
    When the failing message 1 is fixed
    And the failing message 2 is fixed
    And I retry every failed message
    Then the failing message 1 should have been handled on attempt 3
    And the failing message 2 should have been handled on attempt 3
    And the failure stream should hold 0 messages

  # A message retried by id that fails again, on a failure transport that retries with retry_via: nak: the message was
  # read by its id, not delivered, so no NAK can carry its retry. The copy is published (stream sequence 2) and the
  # original deleted. Before the copy was published, the delete left nothing stored and the message was lost.
  @failed_messages @retry_via
  Scenario: A failed message retried by id that fails again keeps its copy on a failure transport with retry_via nak
    Given NATS server is running
    And I have a messenger transport with failure transport configured, whose failure transport retries with retry_via nak
    And the NATS stream is set up
    And the failure stream is set up
    When I send 1 always-failing message
    And I start a messenger consumer that stops after 2 deliveries
    And I wait for the consumer to finish or timeout
    Then the failure stream should hold 1 message
    When I retry the failed message 1
    Then the failure stream should hold 1 message
    When I list the failed messages
    Then the failed messages listed should be:
      | id | error                                   |
      | 2  | Message 1 is configured to always fail. |

  # messenger:show came with Symfony Messenger 8.2; on the lowest CI leg's 7.4 the steps check that it does not exist.
  @failed_messages
  Scenario: messenger:show lists and shows the pending messages of a transport without consuming them
    Given NATS server is running
    And I have a messenger transport configured with max age of 60 minutes
    And the NATS stream is set up
    When I send 3 messages to the transport
    And I show the pending messages of the transport
    Then the pending messages shown should be the test messages "1, 2, 3" from Symfony Messenger 8.2 on
    When I show the pending message 2 of the transport
    Then the pending message shown should be "Test message 2 of 3" from Symfony Messenger 8.2 on
    And the transport's consumer should still have 3 messages pending, none delivered
