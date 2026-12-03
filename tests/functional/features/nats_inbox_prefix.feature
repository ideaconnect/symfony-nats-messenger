Feature: A worker whose user may subscribe only under its own inbox prefix
  Tests a transport whose NATS user may subscribe only under an inbox prefix of
  its own ("own_inbox.>"), not under "_INBOX.>", where every other client of the
  account that keeps the default prefix gets its replies. The client subscribes
  its request inbox and its pull inbox under the inbox_prefix option (#195).
  Verification: with inbox_prefix that user sets up the stream, sends, a worker
  consumes and acknowledges the message, and messenger:stats shows it waiting,
  then gone; without the option the send fails naming the reply-inbox wildcard
  "_INBOX.>".

  Background:
    Given NATS server is running

  @permissions
  Scenario: With inbox_prefix, a user who may subscribe only under its own prefix sets up, sends, consumes and counts
    Given I have a messenger transport whose user may subscribe only under its own inbox prefix, with inbox_prefix set to it
    And the test files directory is clean
    When I run the messenger setup command
    Then the NATS stream should be created successfully
    When I send 1 messages to the transport
    Then the messenger stats should show 1 messages waiting
    When I start a messenger consumer
    And I wait for messages to be consumed
    Then all 1 messages should be consumed
    And the messenger stats should show 0 messages waiting

  @permissions
  Scenario: Without inbox_prefix, the send of a user who may subscribe only under its own prefix fails naming _INBOX.>
    Given I have a messenger transport configured with consumer name "worker"
    And the NATS stream is set up
    And I have a messenger transport whose user may subscribe only under its own inbox prefix, without inbox_prefix
    Then sending a message should fail naming the reply-inbox wildcard "_INBOX.>"
