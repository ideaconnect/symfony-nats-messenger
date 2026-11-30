Feature: Symfony failure transport via TERM
  Tests the Symfony retry handler path: when retry_handler=symfony (default),
  permanently failed messages are TERM'd and routed to the configured failure
  transport. Verification: messenger:stats confirms the failure transport
  received the expected number of messages.

  @term
  Scenario: Failed message routed to Symfony failure transport via TERM
    Given NATS server is running
    And I have a messenger transport with failure transport configured
    And the NATS stream is set up
    And the failure stream is set up
    When I send 1 always-failing message
    And I start a messenger consumer with high limit
    And I wait for the consumer to finish or timeout
    Then the failure transport should contain 1 message
    And the always-failing message should have been attempted 2 times
    And the NATS stream should hold 2 messages
    And the consumer should have warned once that Symfony's retry was published without its delay

  # A failure transport with credentials of its own, which the admin set up (auto_setup off), as the README's
  # "Permissions a Worker Needs" lists them: publish to its topic, and subscribe to the reply inboxes, where JetStream's
  # acknowledgement of the publish arrives. Without the subscribe grant the send fails with a ConnectionException and
  # the worker stops with the original still pending. JetStream may already have stored the copy when the send fails.
  # Redelivery can then produce another copy (#130).
  @term @permissions
  Scenario: A failure transport whose own user may publish to its topic and receive its replies takes one copy and the original is settled
    Given NATS server is running
    And I have a messenger transport with failure transport configured
    And the NATS stream is set up
    And the failure stream is set up
    And the failure transport logs in as its own user, who may only publish to its topic and receive its replies
    When I send 1 always-failing message
    And I start a messenger consumer that stops after 2 deliveries
    And I wait for the consumer to finish or timeout
    Then the failure stream should hold 1 message
    And the transport's consumer should have no delivery pending

  # The README's recommended IgbinarySerializer on both transports. A worker adds a stamp holding a closure
  # to every message it handles; the serializer used to serialize it with the retry and the send to the
  # failure transport, which failed and stopped the consumer before the message reached either (#46).
  @term
  Scenario: Failed message routed to Symfony failure transport via TERM with the igbinary serializer
    Given NATS server is running
    And I have a messenger transport with failure transport configured using the "IDCT\NatsMessenger\Serializer\IgbinarySerializer" serializer
    And the NATS stream is set up
    And the failure stream is set up
    When I send 1 always-failing message
    And I start a messenger consumer with high limit
    And I wait for the consumer to finish or timeout
    Then the failure transport should contain 1 message

  # A message the igbinary serializer cannot decode, in symfony mode with a failure transport, handled as Symfony's own
  # transports handle it. Before Symfony Messenger 8.1 the transport TERMs it and throws the decode error, which stops
  # the worker that pulled it. From 8.1 on the worker fails it as the decoding failure and Symfony's retry strategy and
  # failure transport deal with it: 8.1.11 and later fail it once, as unrecoverable, and 8.1.0 to 8.1.10 retry it.
  @term
  Scenario: A message that cannot be decoded is settled in symfony mode
    Given NATS server is running
    And I have a messenger transport with failure transport configured using the "IDCT\NatsMessenger\Serializer\IgbinarySerializer" serializer
    And the NATS stream is set up
    And the failure stream is set up
    And a message the transport cannot decode is published to its subject
    When two messenger consumers run one after the other for 3 seconds each
    Then the message that could not be decoded should have been settled
    And only a consumer before Symfony Messenger 8.1 should have stopped, on the decode error

  # A message whose __wakeup() raises a warning it suppresses, as legacy code looking for a cache file does, through the
  # igbinary serializer, in symfony mode with a failure transport. The warning is the application's: the message is
  # handled and acknowledged. 5.10.0 made it a decode failure: the handler never ran, the message was TERMed and a copy
  # went to the failure transport (#122).
  @term
  Scenario: A message whose __wakeup raises a suppressed warning is handled and acknowledged in symfony mode
    Given NATS server is running
    And I have a messenger transport with failure transport configured using the "IDCT\NatsMessenger\Serializer\IgbinarySerializer" serializer
    And the NATS stream is set up
    And the failure stream is set up
    And the test files directory is clean
    And I listen for the TERMs of the transport's consumer
    When I send 1 message whose __wakeup raises a suppressed warning
    And I start a messenger consumer
    And I wait for messages to be consumed
    Then the message whose __wakeup raised a warning should have been handled once
    And its one delivery should have been acknowledged, not TERMed
    And the failure transport should contain 0 messages

  # A serializer of the application's own whose decode() throws something other than a MessageDecodingFailedException,
  # as a schema registry or another service it depends on being away would. What settles it depends on the installed
  # Symfony Messenger release: through FrameworkBundle, 8.1 and later put a SigningSerializer around every transport
  # serializer whenever a message type requires a signature (Symfony's own RedispatchMessage, RunCommandMessage and
  # RunProcessMessage do), and that wrapper turns any exception of decode() into a MessageDecodingFailedException
  # before the transport sees it, so the first consumer settles it as a decoding failure, with one delivery, and the
  # second, which never meets it, runs to its time limit too. Before 8.1, nothing settles the message: the worker
  # stops with the exception, and NATS redelivers the message after ack_wait to whichever worker pulls next, which
  # stops too, for ever without max_deliver. In this suite, which builds its transport through the bundle, only the
  # installed release decides which of the two happens; examples/serializer-exception.php covers a transport built
  # by hand. The same in either retry mode, since the exception never reaches Symfony's retry strategy (#126).
  @term
  Scenario Outline: An exception of the serializer other than a decoding failure is handled as this Symfony Messenger release handles it
    Given NATS server is running
    And I have a messenger transport configured with retry handler <handler>, an ack wait of 1 second and a serializer whose decode always fails
    And the NATS stream is set up
    And I listen for the advisories of the transport's consumer
    When I send 1 messages to the transport
    And two messenger consumers run one after the other for 3 seconds each
    Then both consumers' exit codes should match what this Symfony Messenger release does with the serializer's exception
    And the message the serializer could not decode should have been delivered as this Symfony Messenger release delivers it
    And the transport's consumer should have published the advisories this Symfony Messenger release publishes for the serializer's exception without max_deliver
    And the NATS stream should hold 1 message

    Examples:
      | handler |
      | symfony |
      | nats    |

  # max_deliver 1, not 2: before Symfony Messenger 8.1, with two consumers and max_deliver 2 both would still stop on
  # the exception, since the second delivery is only the consumer's second attempt, not past max_deliver. The
  # MAX_DELIVERIES advisory itself is published once the delivery's ack_wait expires, with nobody pulling; measured
  # on 2.15.3, 2.14.10 and 2.10.29. num_redelivered of that delivery is not asserted: 0 on NATS 2.15.3, 1 on 2.10.29.
  # From Symfony Messenger 8.1 on, through FrameworkBundle's SigningSerializer wrapper (see the outline above), the
  # first consumer settles the exception as a decoding failure at once, with one delivery, so max_deliver plays no
  # part there; the second, which never meets it, runs to its time limit.
  @term
  Scenario: An exception of the serializer other than a decoding failure is handled as this Symfony Messenger release handles it, with max_deliver: 1
    Given NATS server is running
    And I have a messenger transport configured with retry handler symfony, an ack wait of 1 second, max deliver of 1 and a serializer whose decode always fails
    And the NATS stream is set up
    And I listen for the advisories of the transport's consumer
    When I send 1 messages to the transport
    And two messenger consumers run one after the other for 3 seconds each
    Then the two consumers' exit codes should match what this Symfony Messenger release does with the serializer's exception at max_deliver
    And the transport's consumer should have published the advisories this Symfony Messenger release publishes for the serializer's exception with max_deliver
    And the NATS stream should hold 1 message
