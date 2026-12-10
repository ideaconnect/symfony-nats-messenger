Feature: A worker whose account imports the JetStream API without the pull subject
  Tests a worker in an account that reaches another account's JetStream
  through an import (jetstream_api_prefix) of the account info, stream info
  and consumer info, but not of the pull subject,
  $JS.API.CONSUMER.MSG.NEXT.<stream>.<consumer>. Every pull then meets no
  responders (503), while the question the transport asks after it finds the
  consumer. Since 5.13.0 the worker read each such pull as an empty one and
  polled for ever without an error (#216). Verification: the worker exits
  nonzero with the error naming the pull subject nothing serves, about three
  times request_timeout after its first pull, and the message still waits.

  Background:
    Given the NATS server whose second account imports the first one's JetStream API without the pull subject is running

  @permissions
  Scenario: A worker whose account imports the JetStream API without the pull subject stops naming that subject
    Given I have a messenger transport configured with consumer name "worker" in the account that holds the stream
    And the NATS stream is set up
    And the test files directory is clean
    When I send 1 messages to the transport
    And I have a messenger transport configured with consumer name "worker" in the account that imports the JetStream API without the pull subject
    Then a messenger consumer should fail naming the pull subject nothing serves "JS.origin.API.CONSUMER.MSG.NEXT.stream.worker"
    And the messenger stats should show 1 messages waiting
