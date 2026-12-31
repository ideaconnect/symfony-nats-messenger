Feature: Keepalive for long-running handlers (messenger:consume --keepalive)
  Tests that `messenger:consume --keepalive` keeps NATS from redelivering a message to another
  consumer while its handler is still working on it past the consumer's ack_wait. Symfony sends the
  keepalive from a SIGALRM handler, where the transport queues the in-progress acknowledgement instead
  of waiting for it: waiting there stopped the worker, or failed the message being handled, at the
  first alarm (#48). The queued acknowledgement goes out the next time the event loop runs. The slow
  handler here waits on the loop once, for all of its 7 seconds: where the PHP extension `event` is
  loaded, only the transport's timer then lets the alarm's handler run before the wait is over (#251).
  A batch handler leaves every message of its batch unacknowledged until the batch is processed, so the
  keepalive has to cover all of them: the worker's pull that finds no more messages stays open for longer
  than ack_wait, and NATS would put the redeliveries into it (#255).

  Background:
    Given NATS server is running

  @keepalive
  Scenario: A message handled for longer than ack_wait is not redelivered while keepalive runs
    Given I have a messenger transport configured with an ack wait of 3 seconds
    And the NATS stream is set up
    And the retry state directory is clean
    And the test files directory is clean
    When I send a slow message that takes 7 seconds to handle
    And I start a messenger consumer with a keepalive every 1 second
    And I wait until the slow message is being handled
    And I start another messenger consumer for 8 seconds
    And I wait for the consumers to finish
    Then the slow message should have been handled 1 time

  @keepalive
  Scenario: Messages a batch handler holds past ack_wait are not redelivered while keepalive runs
    Given I have a messenger transport for batched messages with an ack wait of 3 seconds and a max batch timeout of 8 seconds
    And the NATS stream is set up
    And the test files directory is clean
    When I send 3 messages to the batch handler
    And I start a messenger consumer with a keepalive every 1 second that runs for 6 seconds
    And I wait for the consumers to finish
    Then the batch handler should have processed one batch with each of the 3 messages once
