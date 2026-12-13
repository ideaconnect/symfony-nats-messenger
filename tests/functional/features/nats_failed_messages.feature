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

  # With deduplicate: true on the transport, the copy that the skip of messenger:failed:retry sends back to the failure
  # transport had the Nats-Msg-Id of the failure copy it replaces, which the stream still held within its duplicate
  # window: JetStream dropped the copy, and the delete of the original lost the message (#230). The copy gets an id of
  # its own now, and is stored as the stream sequence 2.
  @failed_messages @deduplicate
  Scenario: With deduplicate a failed message skipped by messenger:failed:retry stays in the failure transport
    Given NATS server is running
    And I have a messenger transport with failure transport configured, whose transport deduplicates
    And the NATS stream is set up
    And the failure stream is set up
    When I send 1 always-failing message
    And I start a messenger consumer that stops after 2 deliveries
    And I wait for the consumer to finish or timeout
    Then the failure stream should hold 1 message
    When I skip the failed message 1
    Then the failure stream should hold 1 message
    When I list the failed messages
    Then the failed messages listed should be:
      | id | error                                   |
      | 2  | Message 1 is configured to always fail. |

  # A redispatch (Symfony Messenger 8.2) sends the message to its transport with the Nats-Msg-Id of its first send
  # there, which the stream still held: JetStream dropped it, and the delete of the original lost the message (#230). The
  # NATS stream holds the first send and its retry, then the copy as well. Before 8.2 the step checks that
  # messenger:failed:retry has no --redispatch.
  @failed_messages @deduplicate
  Scenario: With deduplicate a failed message redispatched by messenger:failed:retry is stored on its transport
    Given NATS server is running
    And I have a messenger transport with failure transport configured, whose transport deduplicates
    And the NATS stream is set up
    And the failure stream is set up
    When I send 1 always-failing message
    And I start a messenger consumer that stops after 2 deliveries
    And I wait for the consumer to finish or timeout
    Then the failure stream should hold 1 message
    And the NATS stream should hold 2 messages
    When I redispatch the failed message 1
    Then the failed message should have been redispatched to the NATS stream, which then holds 3 messages, from Symfony Messenger 8.2 on

  # A worker that lacks the message's class (a release deployed after the one that sends it) cannot decode the message:
  # from Symfony Messenger 8.1 on the transport delivers it as the decoding failure, which Symfony fails as
  # unrecoverable and keeps in the failure transport. The redispatch (8.2) runs where the class is deployed: Symfony
  # decodes the message there and sends it with the deduplication id and retry count of its first send, which the
  # listing of the failure could not see inside its payload. JetStream dropped it as a duplicate of the first send, and
  # the delete of the original lost the message (#232). The NATS stream holds the first send, then the copy as well.
  # Before 8.1 the transport TERMs the message and the worker stops on the decode error; before 8.2 the steps check
  # that messenger:failed:retry has no --redispatch.
  @failed_messages @deduplicate
  Scenario: With deduplicate a message the worker could not decode, redispatched by messenger:failed:retry, is stored on its transport
    Given NATS server is running
    And I have a messenger transport with failure transport configured, whose transport deduplicates and whose worker may lack the message class
    And the NATS stream is set up
    And the failure stream is set up
    When I send 1 always-failing message
    And I start a messenger consumer that lacks the message class and stops after 1 delivery
    And I wait for the consumer to finish or timeout
    Then the failure stream should hold the decoding failure of the message from Symfony Messenger 8.1 on, and the NATS stream the first send
    When I redispatch the failed message 1
    Then the message the worker could not decode should have been redispatched to the NATS stream, which then holds 2 messages, from Symfony Messenger 8.2 on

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
