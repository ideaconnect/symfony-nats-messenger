<?php

namespace IDCT\NatsMessenger\Tests\Unit\Options;

use IDCT\NATS\Auth\NkeySeedSigner;
use IDCT\NATS\Connection\NatsOptions;
use IDCT\NATS\Core\NatsClient;
use IDCT\NATS\JetStream\Enum\DiscardPolicy;
use IDCT\NATS\JetStream\Enum\ReplayPolicy;
use IDCT\NATS\JetStream\Enum\RetentionPolicy;
use IDCT\NatsMessenger\Options\NatsTransportConfiguration;
use IDCT\NatsMessenger\Options\NatsTransportConfigurationBuilder;
use IDCT\NatsMessenger\Tests\Support\RecordingLogger;
use IDCT\NatsMessenger\Options\RetryHandler;
use IDCT\NatsMessenger\Options\RetryVia;
use IDCT\NatsMessenger\Options\StreamCompression;
use IDCT\NatsMessenger\Options\TransportOption;
use IDCT\NatsMessenger\Tests\Support\PhpProcess;
use IDCT\NatsMessenger\Tests\Support\RecordingNonceSigner;
use IDCT\NatsMessenger\Tests\Support\TestNkeys;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class NatsTransportConfigurationBuilderTest extends TestCase
{
    private const VALID_DSN = 'nats://admin:password@localhost:4222/test-stream/test-topic';

    private const NKEY_SEED_MUST_BE_A_STRING = 'The nkey_seed option must be a non-empty string, or null for no seed. For an optional '
        . 'seed from an environment variable use the default processor, as in %env(default::NATS_NKEY_SEED)%.';

    public function testBuildWithValidDsnReturnsConfiguration(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, []);

        self::assertInstanceOf(NatsTransportConfiguration::class, $configuration);
        self::assertInstanceOf(NatsClient::class, $configuration->client);
        self::assertSame('test-stream', $configuration->streamName);
        self::assertSame('test-topic', $configuration->topic);
        self::assertSame(RetryHandler::SYMFONY, $configuration->retryHandler());
        self::assertFalse($configuration->isNatsRetryHandlerEnabled());
    }

    public function testBuildUsesRetryHandlerFromQuery(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?retry_handler=nats',
            []
        );

        self::assertSame(RetryHandler::NATS, $configuration->retryHandler());
        self::assertTrue($configuration->isNatsRetryHandlerEnabled());
    }

    public function testBuildOptionsOverrideQueryOptions(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?retry_handler=nats&batching=10',
            [
                'retry_handler' => RetryHandler::SYMFONY->value,
                'batching' => 3,
            ]
        );

        self::assertSame(RetryHandler::SYMFONY, $configuration->retryHandler());
        self::assertSame(3, $configuration->batching());
        self::assertFalse($configuration->isNatsRetryHandlerEnabled());
    }

    public function testBuildWithInvalidRetryHandlerThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid retry_handler option 'invalid'. Allowed values are 'symfony' or 'nats'.");

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['retry_handler' => 'invalid']);
    }

    public function testBuildWithoutPathThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('NATS Stream name not provided');

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222', []);
    }

    public function testBuildWithoutTopicThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('both stream name and topic name');

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/stream-only/', []);
    }

    public function testBuildWithExtraPathSegmentsThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('both stream name and topic name');

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/stream/topic/extra', []);
    }

    public function testBuildWithEmptyConsumerThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The consumer option must be a non-empty string.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['consumer' => '   ']);
    }

    public function testBuildWithInvalidBatchingThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batching option must be a positive integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['batching' => 0]);
    }

    public function testBuildWithInvalidConnectionTimeoutThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The connection_timeout option must be a positive value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['connection_timeout' => 0]);
    }

    public function testBuildWithInvalidStreamReplicaCountThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_replicas option must be a positive integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_replicas' => 0]);
    }

    public function testBuildWithInvalidStreamStorageThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid stream_storage option 'disk'. Allowed values are 'file' or 'memory'.");

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_storage' => 'disk']);
    }

    public function testBuildWithStreamStorageAndPerSubjectLimitNormalizesValues(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_storage' => 'memory',
            'stream_max_messages_per_subject' => '42',
        ]);

        self::assertSame('memory', $configuration->streamStorage()->value);
        self::assertSame(42, $configuration->streamMaxMessagesPerSubject());
    }

    public function testBuildAcceptsStreamStorageInAnyCase(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_storage' => 'Memory']);

        self::assertSame('memory', $configuration->streamStorage()->value);
    }

    public function testBuildMethodOptionsOverrideQueryForStreamStorageAndPerSubjectLimit(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?stream_storage=file&stream_max_messages_per_subject=10',
            [
                'stream_storage' => 'memory',
                'stream_max_messages_per_subject' => 20,
            ]
        );

        self::assertSame('memory', $configuration->streamStorage()->value);
        self::assertSame(20, $configuration->streamMaxMessagesPerSubject());
    }

    public function testBuildWithTlsSchemeUsesTlsServerProtocol(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats-jetstream+tls://localhost:4222/test-stream/test-topic',
            []
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertStringStartsWith('tls://', $options->servers[0]);
    }

    /**
     * URI schemes are case-insensitive, so an upper-case +tls scheme still selects TLS.
     */
    public function testBuildRecognizesTheTlsSchemeInAnyCase(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build('NATS-JETSTREAM+TLS://localhost:4222/test-stream/test-topic');

        self::assertSame('tls://localhost:4222', $this->extractNatsOptions($configuration->client)->servers[0]);
    }

    public function testBuildUsesThePortTheDsnGives(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build('nats://localhost:4333/test-stream/test-topic');

        self::assertSame('nats://localhost:4333', $this->extractNatsOptions($configuration->client)->servers[0]);
    }

    public function testBuildWithTlsAndAuthOptionsPropagatesToNatsOptions(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            self::VALID_DSN,
            [
                'tls_required' => true,
                'tls_handshake_first' => true,
                'tls_ca_file' => '/etc/nats/ca.pem',
                'tls_cert_file' => '/etc/nats/cert.pem',
                'tls_key_file' => '/etc/nats/key.pem',
                'tls_key_passphrase' => 'secret-passphrase',
                'tls_peer_name' => 'nats.example.internal',
                'tls_verify_peer' => false,
                'token' => 'api-token',
                'username' => 'override-user',
                'password' => 'override-password',
            ]
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertTrue($options->tlsRequired);
        self::assertTrue($options->tlsHandshakeFirst);
        self::assertSame('/etc/nats/ca.pem', $options->tlsCaFile);
        self::assertSame('/etc/nats/cert.pem', $options->tlsCertFile);
        self::assertSame('/etc/nats/key.pem', $options->tlsKeyFile);
        self::assertSame('secret-passphrase', $options->tlsKeyPassphrase);
        self::assertSame('nats.example.internal', $options->tlsPeerName);
        self::assertFalse($options->tlsVerifyPeer);
        self::assertSame('api-token', $options->token);
        self::assertNull($options->jwt);
        self::assertNull($options->nkey);
        self::assertNull($options->nonceSigner);
        self::assertSame('override-user', $options->username);
        self::assertSame('override-password', $options->password);
    }

    #[RequiresPhpExtension('sodium')]
    public function testBuildWithNkeySeedPassesASignerAndTheSeedsPublicKey(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['nkey_seed' => TestNkeys::seed()]
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertInstanceOf(NkeySeedSigner::class, $options->nonceSigner);
        self::assertSame(TestNkeys::publicKey(), $options->nonceSigner->publicKey());
        self::assertSame(TestNkeys::publicKey(), $options->nkey);
        self::assertNull($options->username);
        self::assertNull($options->password);
    }

    #[RequiresPhpExtension('sodium')]
    public function testBuildReadsTheNkeySeedFromTheDsnQuery(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?nkey_seed=' . TestNkeys::seed(),
            []
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertInstanceOf(NkeySeedSigner::class, $options->nonceSigner);
        self::assertSame(TestNkeys::publicKey(), $options->nkey);
    }

    #[RequiresPhpExtension('sodium')]
    public function testBuildAcceptsAnNkeyThatIsTheSeedsPublicKey(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['nkey_seed' => TestNkeys::seed(), 'nkey' => TestNkeys::publicKey()]
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertSame(TestNkeys::publicKey(), $options->nkey);
        // A transport without the signer could not connect, whatever nkey says.
        self::assertInstanceOf(NkeySeedSigner::class, $options->nonceSigner);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nkeyValuesThatContradictTheSeed(): iterable
    {
        yield 'another public key' => ['UOTHERPUBLICKEY'];
        yield 'the seed itself, as when both options read one variable' => [TestNkeys::seed()];
    }

    /**
     * The error names the key the seed gives, which is public, and never the configured value, which may be a seed.
     */
    #[RequiresPhpExtension('sodium')]
    #[DataProvider('nkeyValuesThatContradictTheSeed')]
    public function testBuildRejectsAnNkeyThatIsNotTheSeedsPublicKey(string $nkey): void
    {
        try {
            (new NatsTransportConfigurationBuilder())->build(
                'nats://localhost:4222/test-stream/test-topic',
                ['nkey_seed' => TestNkeys::seed(), 'nkey' => $nkey]
            );
            self::fail('An nkey that contradicts the seed was accepted.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame(
                'The nkey option is not the public key of the configured NKey seed, which is "' . TestNkeys::publicKey() . '". '
                . 'Leave nkey unset: the transport derives the key from the seed.',
                $refused->getMessage(),
            );
            self::assertStringNotContainsString($nkey, $refused->getMessage());
        }
    }

    /**
     * The README says the transport fails when it is built without sodium. An extension cannot be unloaded from a running
     * process, so a child process runs with the function the client looks for disabled.
     */
    public function testWithoutTheSodiumExtensionASeedIsRefusedWhenTheTransportIsBuilt(): void
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            try {
                (new IDCT\NatsMessenger\Options\NatsTransportConfigurationBuilder())->build('nats://localhost:4222/test-stream/test-topic', ['nkey_seed' => $argv[1]]);
                echo 'built';
            } catch (InvalidArgumentException $refused) {
                echo $refused->getMessage();
            }
            PHP;

        $process = PhpProcess::run(
            ['-d', 'disable_functions=sodium_crypto_sign_seed_keypair', '-r', $script, '--', TestNkeys::seed()],
            dirname(__DIR__, 3),
        );

        self::assertSame(0, $process['exitCode'], PhpProcess::describe($process));
        self::assertSame('The NKey seed cannot be used: NkeySeedSigner requires the sodium extension.', $process['stdout'], PhpProcess::describe($process));
    }

    /**
     * A sodium function the client calls can be disabled while the one it checks for is not. That is an \Error, not the client's
     * exception, and its frames hold the seed. Nothing is wrong with the seed, so the error says nothing about its form.
     */
    #[RequiresPhpExtension('sodium')]
    public function testADisabledSodiumFunctionIsRefusedWhenTheTransportIsBuiltWithoutChainingTheError(): void
    {
        $process = PhpProcess::run(
            ['-d', 'disable_functions=sodium_memzero', '-d', 'zend.exception_ignore_args=0', '-r', self::scriptBuildingWithTheSeedInItsArguments(), '--', TestNkeys::seed()],
            dirname(__DIR__, 3),
        );

        self::assertSame(0, $process['exitCode'], PhpProcess::describe($process));
        self::assertSame(
            'The NKey seed cannot be used: Call to undefined function IDCT\NATS\Auth\sodium_memzero().|not chained',
            $process['stdout'],
            PhpProcess::describe($process),
        );
    }

    /**
     * The polyfill, sodium_compat, has the function the client checks for, and its sodium_memzero() always throws, which the
     * client reports as a failed derivation. The stand-in below does the same in the client's namespace, as the polyfill is not
     * a dependency. Nothing is wrong with the seed here either.
     */
    #[RequiresPhpExtension('sodium')]
    public function testAFailureInsideSodiumIsRefusedWithoutSayingWhatASeedLooksLike(): void
    {
        $script = 'namespace IDCT\NATS\Auth { function sodium_memzero(string &$value): void { throw new \SodiumException("not implemented"); } } '
            . 'namespace { ' . self::scriptBuildingWithTheSeedInItsArguments() . ' }';

        $process = PhpProcess::run(['-r', $script, '--', TestNkeys::seed()], dirname(__DIR__, 3));

        self::assertSame(0, $process['exitCode'], PhpProcess::describe($process));
        self::assertSame(
            'The NKey seed cannot be used: Failed to derive Ed25519 key pair from NKey seed.|not chained',
            $process['stdout'],
            PhpProcess::describe($process),
        );
    }

    private static function scriptBuildingWithTheSeedInItsArguments(): string
    {
        return <<<'PHP'
            require 'vendor/autoload.php';
            try {
                (new IDCT\NatsMessenger\Options\NatsTransportConfigurationBuilder())->build('nats://localhost:4222/test-stream/test-topic', ['nkey_seed' => $argv[1]]);
                echo 'built';
            } catch (InvalidArgumentException $refused) {
                echo $refused->getMessage(), $refused->getPrevious() === null ? '|not chained' : '|chained';
            }
            PHP;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nkeyValuesWithoutASigner(): iterable
    {
        yield 'the public key' => [TestNkeys::publicKey()];
        yield 'a seed put in the wrong option' => [TestNkeys::seed()];
    }

    /**
     * Without a signer the client throws before it writes the CONNECT, on every server, so nkey alone could never
     * connect. The error names both options a signer comes from, and does not repeat the value, which may be a seed.
     */
    #[DataProvider('nkeyValuesWithoutASigner')]
    public function testBuildRejectsAnNkeyWithoutASigner(string $nkey): void
    {
        try {
            (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/test-stream/test-topic', ['nkey' => $nkey]);
            self::fail('An nkey without a signer was accepted.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame(
                'The nkey option needs a signer, from nkey_seed or nonce_signer: the client must sign the server\'s nonce, '
                . 'so nkey alone can never connect. Put the seed (SU...) in nkey_seed and leave nkey unset, as the public '
                . 'key is derived from it, or name a service that signs the nonce in nonce_signer.',
                $refused->getMessage(),
            );
        }
    }

    /**
     * Without a signer the client throws before it writes the CONNECT, on every server, so a JWT alone could never
     * connect. The error names both options a signer comes from.
     */
    public function testBuildRejectsAJwtWithoutASigner(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The jwt option needs a signer, from nkey_seed or nonce_signer: the client signs the server\'s nonce with the '
            . 'key of the JWT\'s user and cannot connect without one. Put that user\'s seed (SU...) in nkey_seed, as a .creds '
            . 'file holds both values, or name a service that signs the nonce in nonce_signer.'
        );

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/test-stream/test-topic', ['jwt' => 'user-jwt']);
    }

    /**
     * How a user logs in on an operator-mode server: the JWT goes in the CONNECT with the seed's public key, and the
     * seed signs the nonce. This also protects the jwt exception of the rule that a seed stands alone.
     */
    #[RequiresPhpExtension('sodium')]
    public function testBuildPassesAJwtWithItsSeedToTheClient(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['jwt' => 'a.user.jwt', 'nkey_seed' => TestNkeys::seed()]
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertSame('a.user.jwt', $options->jwt);
        self::assertSame(TestNkeys::publicKey(), $options->nkey);
        self::assertInstanceOf(NkeySeedSigner::class, $options->nonceSigner);
        self::assertSame(TestNkeys::publicKey(), $options->nonceSigner->publicKey());
    }

    /**
     * Both values sit in a .creds file, so the seed or the whole file in this option is an easy mistake. Unlike a wrong
     * value in nkey_seed it would leave the process: the CONNECT carries the option as it is, and a tracing server logs it.
     *
     * @return iterable<string, array{string}>
     */
    public static function valuesThatAreNotAJwt(): iterable
    {
        yield 'the seed' => [TestNkeys::seed()];
        yield 'the text of a whole .creds file' => [
            "-----BEGIN NATS USER JWT-----\na.user.jwt\n------END NATS USER JWT------\n\n-----BEGIN USER NKEY SEED-----\n"
            . TestNkeys::seed() . "\n------END USER NKEY SEED------\n",
        ];
        yield 'two parts' => ['a.user'];
        yield 'four parts' => ['a.user.jwt.more'];
        yield 'an empty first part' => ['.user.jwt'];
        yield 'an empty part' => ['a..jwt'];
        yield 'an empty last part' => ['a.user.'];
        yield 'padding, which a JWT does not have' => ['a.user.jwt=='];
        yield 'padding on the first part' => ['a==.user.jwt'];
        yield 'padding on the middle part' => ['a.user==.jwt'];
        yield 'something before a JWT' => ['some a.user.jwt'];
        yield 'something after a JWT' => ['a.user.jwt more'];
    }

    #[RequiresPhpExtension('sodium')]
    #[DataProvider('valuesThatAreNotAJwt')]
    public function testBuildRejectsAJwtOptionThatIsNotAJwtWithoutRepeatingIt(string $notAJwt): void
    {
        try {
            (new NatsTransportConfigurationBuilder())->build(
                'nats://localhost:4222/test-stream/test-topic',
                ['jwt' => $notAJwt, 'nkey_seed' => TestNkeys::seed()]
            );
            self::fail('A value that is not a JWT was accepted.');
        } catch (InvalidArgumentException $thrown) {
            self::assertSame(
                'The jwt option is not a JWT, which has three parts separated by dots. A .creds file holds the JWT under its '
                . 'BEGIN NATS USER JWT line, and the seed, for nkey_seed, under its BEGIN USER NKEY SEED line.',
                $thrown->getMessage(),
            );
        }
    }

    /**
     * A JWT read from a file ends in a newline, and a real one has the - and _ of base64url in its parts.
     */
    #[RequiresPhpExtension('sodium')]
    public function testBuildAcceptsAJwtWithSpaceAroundItAndBase64UrlCharacters(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['jwt' => "a-1_b.c-2_d.e-3_f\n", 'nkey_seed' => TestNkeys::seed()]
        );

        self::assertSame('a-1_b.c-2_d.e-3_f', $this->extractNatsOptions($configuration->client)->jwt);
    }

    /** The id the tests give a signer service in the locator, as an application names its service. */
    private const NONCE_SIGNER_ID = 'app.nonce_signer';

    /** The refusal of nonce_signer next to a seed, a username, a password or a token. */
    private const NONCE_SIGNER_STANDS_ALONE = 'The nonce_signer option cannot be combined with nkey_seed, a username, password '
        . 'or token, from the DSN or the options: nkey_seed would be a second signer, and a server with NKey users would log '
        . 'the connection in with the NKey and ignore a username, password or token, even wrong ones. Remove them, or remove '
        . 'nonce_signer.';

    /** The locator the bundle's tagged locator stands for: the signer service under its id. */
    private static function nonceSigners(object $service, string $id = self::NONCE_SIGNER_ID): ServiceLocator
    {
        return new ServiceLocator([$id => static fn (): object => $service]);
    }

    /**
     * The service nonce_signer names reaches the client itself, not a wrapper that would look it up at the first connect,
     * and the CONNECT carries nkey as it is configured: the service cannot tell which key it signs with. Nothing is signed
     * before a connection.
     */
    public function testBuildPassesTheNonceSignerServiceAndTheConfiguredNkeyToTheClient(): void
    {
        $signer = new RecordingNonceSigner();

        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['nonce_signer' => self::NONCE_SIGNER_ID, 'nkey' => TestNkeys::publicKey()],
            null,
            self::nonceSigners($signer),
        );

        $options = $this->extractNatsOptions($configuration->client);
        self::assertSame($signer, $options->nonceSigner);
        self::assertSame(TestNkeys::publicKey(), $options->nkey);
        self::assertNull($options->jwt);
        self::assertNull($options->username);
        self::assertNull($options->password);
        self::assertNull($options->token);
        self::assertSame([], $signer->nonces);
    }

    public function testBuildReadsTheNonceSignerFromTheDsnQuery(): void
    {
        $signer = new RecordingNonceSigner();

        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?nonce_signer=' . self::NONCE_SIGNER_ID . '&nkey=' . TestNkeys::publicKey(),
            [],
            null,
            self::nonceSigners($signer),
        );

        $options = $this->extractNatsOptions($configuration->client);
        self::assertSame($signer, $options->nonceSigner);
        self::assertSame(TestNkeys::publicKey(), $options->nkey);
        self::assertSame([], $signer->nonces);
    }

    /**
     * A user of a server in operator mode logs in with the JWT and a signature, and the client sends no nkey then.
     */
    public function testBuildPassesAJwtWithTheNonceSignerAndNoNkeyToTheClient(): void
    {
        $signer = new RecordingNonceSigner();

        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['nonce_signer' => self::NONCE_SIGNER_ID, 'jwt' => 'a.user.jwt'],
            null,
            self::nonceSigners($signer),
        );

        $options = $this->extractNatsOptions($configuration->client);
        self::assertSame($signer, $options->nonceSigner);
        self::assertSame('a.user.jwt', $options->jwt);
        self::assertNull($options->nkey);
        self::assertSame([], $signer->nonces);
    }

    /**
     * Both keys of a user next to the JWT, as the seed gives them: the CONNECT carries the configured one.
     */
    public function testBuildPassesAJwtAndAnNkeyWithTheNonceSignerToTheClient(): void
    {
        $signer = new RecordingNonceSigner();

        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['nonce_signer' => self::NONCE_SIGNER_ID, 'jwt' => 'a.user.jwt', 'nkey' => TestNkeys::publicKey()],
            null,
            self::nonceSigners($signer),
        );

        $options = $this->extractNatsOptions($configuration->client);
        self::assertSame($signer, $options->nonceSigner);
        self::assertSame('a.user.jwt', $options->jwt);
        self::assertSame(TestNkeys::publicKey(), $options->nkey);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function optionsWithANonceSignerAndNeitherNkeyNorJwt(): iterable
    {
        yield 'nothing else' => [[]];
        yield 'an empty nkey' => [['nkey' => '']];
        yield 'an nkey of spaces and an empty jwt' => [['nkey' => '  ', 'jwt' => '']];
    }

    /**
     * The client signs the nonce only for an NKey or a JWT login: with neither it sends no credentials at all, and the
     * connection logs in as the server's no_auth_user or anonymously.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('optionsWithANonceSignerAndNeitherNkeyNorJwt')]
    public function testBuildRejectsANonceSignerWithNeitherNkeyNorJwt(array $options): void
    {
        $signer = new RecordingNonceSigner();

        try {
            (new NatsTransportConfigurationBuilder())->build(
                'nats://localhost:4222/test-stream/test-topic',
                $options + ['nonce_signer' => self::NONCE_SIGNER_ID],
                null,
                self::nonceSigners($signer),
            );
            self::fail('A nonce_signer with neither nkey nor jwt was accepted.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame(
                'The nonce_signer option needs nkey or jwt: the client signs the server\'s nonce only for an NKey or a JWT '
                . 'login, so with neither it would send no credentials, and the connection would log in as the server\'s '
                . 'no_auth_user or anonymously. Put the public key of the signer\'s user (U...) in nkey, or the user\'s JWT in jwt.',
                $refused->getMessage(),
            );
        }

        self::assertSame([], $signer->nonces);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function credentialsNextToANonceSigner(): iterable
    {
        $dsn = 'nats://localhost:4222/test-stream/test-topic';

        yield 'a seed option' => [$dsn, ['nkey_seed' => TestNkeys::seed()]];
        yield 'a seed in the DSN query' => [$dsn . '?nkey_seed=' . TestNkeys::seed(), []];
        yield 'an empty seed, which is not no seed' => [$dsn, ['nkey_seed' => '']];
        yield 'username and password in the DSN' => ['nats://admin:***@localhost:4222/test-stream/test-topic', []];
        yield 'username alone in the DSN' => ['nats://admin@localhost:4222/test-stream/test-topic', []];
        yield 'password alone in the DSN' => ['nats://:***@localhost:4222/test-stream/test-topic', []];
        yield 'username option' => [$dsn, ['username' => 'admin']];
        yield 'password option' => [$dsn, ['password' => 'some-password']];
        yield 'token option' => [$dsn, ['token' => 'some-token']];
        yield 'token option, next to a jwt' => [$dsn, ['token' => 'some-token', 'jwt' => 'a.user.jwt']];
    }

    /**
     * A seed would be a second signer, and a server with NKey users logs the connection in with the NKey and ignores a
     * username, password or token, as it does next to a seed. The error names nonce_signer and repeats none of the values.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('credentialsNextToANonceSigner')]
    public function testBuildRejectsANonceSignerNextToASeedUsernamePasswordOrToken(string $dsn, array $options): void
    {
        $signer = new RecordingNonceSigner();

        try {
            (new NatsTransportConfigurationBuilder())->build(
                $dsn,
                $options + ['nonce_signer' => self::NONCE_SIGNER_ID, 'nkey' => TestNkeys::publicKey()],
                null,
                self::nonceSigners($signer),
            );
            self::fail('A nonce_signer next to another credential was accepted.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame(self::NONCE_SIGNER_STANDS_ALONE, $refused->getMessage());
        }

        self::assertSame([], $signer->nonces);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nkeyValuesThatAreNotAUsersPublicKey(): iterable
    {
        $key = TestNkeys::publicKey();

        yield 'the seed, as when both read one variable' => [TestNkeys::seed()];
        yield 'the public key of an account' => [TestNkeys::publicKey('an-account', TestNkeys::ACCOUNT)];
        yield 'a key a character short' => [substr($key, 0, -1)];
        yield 'a key with a character more' => [$key . 'A'];
        yield 'something before the key' => ['A' . $key];
        yield 'a key in small letters' => [strtolower($key)];
        yield 'a key with a digit base32 does not have' => [substr($key, 0, 10) . '1' . substr($key, 11)];
        yield 'a key with a space inside' => [substr($key, 0, 10) . ' ' . substr($key, 11)];
    }

    /**
     * The CONNECT carries nkey as it is next to nonce_signer, in clear on a connection without TLS, and a tracing server
     * logs it. So only a user's public key passes, and the error never repeats the value, which may be a seed.
     */
    #[DataProvider('nkeyValuesThatAreNotAUsersPublicKey')]
    public function testBuildRejectsAnNkeyNextToANonceSignerThatIsNotAUsersPublicKey(string $nkey): void
    {
        $signer = new RecordingNonceSigner();

        try {
            (new NatsTransportConfigurationBuilder())->build(
                'nats://localhost:4222/test-stream/test-topic',
                ['nonce_signer' => self::NONCE_SIGNER_ID, 'nkey' => $nkey],
                null,
                self::nonceSigners($signer),
            );
            self::fail('An nkey that is not a user\'s public key was accepted next to a nonce_signer.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame(
                'The nkey option is not the public key of a user, a U followed by 55 capital letters and digits from 2 to '
                . '7. Next to nonce_signer it names the key the signer signs with: a seed (SU...) stays with the signer, '
                . 'and the key of an account (A...) does not log a user in.',
                $refused->getMessage(),
            );
            self::assertStringNotContainsString($nkey, $refused->getMessage());
        }

        self::assertSame([], $signer->nonces);
    }

    /**
     * A name the transport cannot turn into a signer fails when the transport is built, not at its first connect.
     */
    public function testBuildRejectsANonceSignerTheLocatorDoesNotHave(): void
    {
        $signer = new RecordingNonceSigner();

        try {
            (new NatsTransportConfigurationBuilder())->build(
                'nats://localhost:4222/test-stream/test-topic',
                ['nonce_signer' => 'app.another_signer', 'nkey' => TestNkeys::publicKey()],
                null,
                self::nonceSigners($signer),
            );
            self::fail('A nonce_signer the locator does not have was accepted.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame(
                'The nonce_signer option names the service \'app.another_signer\', which is not one of the services tagged '
                . 'idct_nats_messenger.nonce_signer. A service that implements IDCT\NATS\Auth\NonceSignerInterface gets the '
                . 'tag when it is autoconfigured; give it the tag by hand otherwise.',
                $refused->getMessage(),
            );
        }

        self::assertSame([], $signer->nonces);
    }

    /**
     * An application's own factory entry without the argument, or a transport constructed directly without its fifth.
     */
    public function testBuildRejectsANonceSignerWithoutNonceSigners(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The nonce_signer option names the service \'app.nonce_signer\', but the transport was built without the services '
            . 'tagged idct_nats_messenger.nonce_signer to find it in. The bundle hands them to the transport factory. An '
            . 'application\'s own entry for the factory needs the argument $nonceSigners: !tagged_locator '
            . 'idct_nats_messenger.nonce_signer, and a transport constructed directly takes them as its fifth argument.'
        );

        (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['nonce_signer' => self::NONCE_SIGNER_ID, 'nkey' => TestNkeys::publicKey()],
        );
    }

    public function testBuildRejectsANonceSignerServiceThatIsNotASigner(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The nonce_signer option names the service \'app.nonce_signer\', which does not implement '
            . 'IDCT\NATS\Auth\NonceSignerInterface, so it cannot sign the server\'s nonce.'
        );

        (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['nonce_signer' => self::NONCE_SIGNER_ID, 'nkey' => TestNkeys::publicKey()],
            null,
            self::nonceSigners(new \stdClass()),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function serviceIdsTheErrorRepeats(): iterable
    {
        yield 'a class name, as an autoconfigured service has' => [RecordingNonceSigner::class];
        yield 'an id ending in a digit' => ['app.signer_2'];
    }

    /**
     * The id is no credential, so the error names it, as an autoconfigured service's class name too.
     */
    #[DataProvider('serviceIdsTheErrorRepeats')]
    public function testTheErrorNamesTheServiceIdOfTheNonceSigner(string $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The nonce_signer option names the service \'' . $id . '\', which is not one of the services');

        (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['nonce_signer' => $id, 'nkey' => TestNkeys::publicKey()],
            null,
            self::nonceSigners(new RecordingNonceSigner()),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonceSignerValuesThatAreNotRepeated(): iterable
    {
        yield 'a seed put in the option by mistake' => [TestNkeys::seed()];
        yield 'a public key put in the option by mistake' => [TestNkeys::publicKey()];
        yield 'a value with a character of a query' => ['app.signer;token=a-token'];
        yield 'a value with a space' => ['app signer'];
        yield 'a value longer than an id' => [str_repeat('app.signer.', 10)];
    }

    /**
     * The id is no credential, but a value that does not look like one may be a credential put in the option by mistake.
     */
    #[DataProvider('nonceSignerValuesThatAreNotRepeated')]
    public function testANonceSignerValueThatIsNotAServiceIdIsNotRepeated(string $value): void
    {
        try {
            (new NatsTransportConfigurationBuilder())->build(
                'nats://localhost:4222/test-stream/test-topic',
                ['nonce_signer' => $value, 'nkey' => TestNkeys::publicKey()],
                null,
                self::nonceSigners(new RecordingNonceSigner()),
            );
            self::fail('A nonce_signer the locator does not have was accepted.');
        } catch (InvalidArgumentException $refused) {
            self::assertStringStartsWith(
                'The nonce_signer option names the service, which is not one of the services tagged',
                $refused->getMessage(),
            );
            self::assertStringNotContainsString($value, $refused->getMessage());
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nonceSignersThatAreNotANonEmptyString(): iterable
    {
        yield 'an empty string' => [''];
        yield 'spaces' => ['   '];
        yield 'a newline' => ["\n"];
        yield 'false' => [false];
        yield 'true' => [true];
        yield 'an integer' => [0];
        yield 'a float' => [1.5];
        yield 'an empty list' => [[]];
        yield 'a list holding the id' => [[self::NONCE_SIGNER_ID]];
        yield 'the service itself' => [new RecordingNonceSigner()];
    }

    /**
     * Only null means "no signer": read as none, an empty variable would leave nkey or jwt without a signer, or connect
     * with the other credentials there are.
     */
    #[DataProvider('nonceSignersThatAreNotANonEmptyString')]
    public function testBuildRejectsANonceSignerThatIsNotANonEmptyString(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The nonce_signer option must be the id of a service, a non-empty string, or null for no signer. For an optional '
            . 'signer from an environment variable use the default processor, as in %env(default::NATS_NONCE_SIGNER)%.'
        );

        (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['nonce_signer' => $value, 'nkey' => TestNkeys::publicKey()],
            null,
            self::nonceSigners(new RecordingNonceSigner()),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dsnQueriesWhoseNonceSignerIsNotANonEmptyString(): iterable
    {
        yield 'empty' => ['nonce_signer='];
        yield 'an encoded space' => ['nonce_signer=%20'];
        yield 'a list holding the id' => ['nonce_signer[]=' . self::NONCE_SIGNER_ID];
    }

    #[DataProvider('dsnQueriesWhoseNonceSignerIsNotANonEmptyString')]
    public function testBuildRejectsANonceSignerInTheDsnQueryThatIsNotANonEmptyString(string $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The nonce_signer option must be the id of a service, a non-empty string');

        (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?' . $query . '&nkey=' . TestNkeys::publicKey(),
            [],
            null,
            self::nonceSigners(new RecordingNonceSigner()),
        );
    }

    /**
     * A seed signs as it did before, with the locator there: nonce_signer unset leaves it the one signer.
     */
    #[RequiresPhpExtension('sodium')]
    public function testASeedIsTheSignerWhenNoNonceSignerIsNamed(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['nkey_seed' => TestNkeys::seed()],
            null,
            self::nonceSigners(new RecordingNonceSigner()),
        );

        $options = $this->extractNatsOptions($configuration->client);
        self::assertInstanceOf(NkeySeedSigner::class, $options->nonceSigner);
        self::assertSame(TestNkeys::publicKey(), $options->nkey);
    }

    /**
     * Valid seeds of the other key types.
     *
     * @return iterable<string, array{string}>
     */
    public static function seedsThatAreNotUserSeeds(): iterable
    {
        yield 'account' => [TestNkeys::seed('not-a-user', TestNkeys::ACCOUNT)];
        yield 'operator' => [TestNkeys::seed('not-a-user', TestNkeys::OPERATOR)];
        yield 'server' => [TestNkeys::seed('not-a-user', TestNkeys::SERVER)];
        yield 'cluster' => [TestNkeys::seed('not-a-user', TestNkeys::CLUSTER)];
        yield 'curve' => [TestNkeys::seed('not-a-user', TestNkeys::CURVE)];
    }

    /**
     * The client takes all of these, and the server refuses them as users, so the error could only come at connect, as
     * a bare Authorization Violation, but for a bearer JWT, whose signature the server does not check.
     */
    #[RequiresPhpExtension('sodium')]
    #[DataProvider('seedsThatAreNotUserSeeds')]
    public function testBuildRejectsASeedThatIsNotAUserSeed(string $seed): void
    {
        try {
            (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/test-stream/test-topic', ['nkey_seed' => $seed]);
            self::fail('A seed that is not a user seed was accepted.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame(
                'The NKey seed cannot be used: it is not a user seed (SU...). A NATS user logs in with a user key, not with an '
                . 'account, operator, server, cluster or curve key.',
                $refused->getMessage(),
            );
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nkeySeedsThatAreNotANonEmptyString(): iterable
    {
        yield 'an empty string' => [''];
        yield 'spaces' => ['   '];
        yield 'a newline' => ["\n"];
        yield 'false' => [false];
        yield 'true' => [true];
        yield 'an integer' => [0];
        yield 'a float' => [1.5];
        yield 'an empty list' => [[]];
        yield 'a list holding the seed' => [[TestNkeys::seed()]];
        yield 'an object' => [new \stdClass()];
    }

    /**
     * Only null means "no seed": read as no seed, an empty variable connected with the other credentials there were, as the
     * server's no_auth_user, or anonymously, without a word.
     */
    #[DataProvider('nkeySeedsThatAreNotANonEmptyString')]
    public function testBuildRejectsAnNkeySeedThatIsNotANonEmptyString(mixed $seed): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::NKEY_SEED_MUST_BE_A_STRING);

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/test-stream/test-topic', ['nkey_seed' => $seed]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dsnQueriesWhoseNkeySeedIsNotANonEmptyString(): iterable
    {
        yield 'empty' => ['nkey_seed='];
        yield 'an encoded space' => ['nkey_seed=%20'];
        yield 'a list holding the seed' => ['nkey_seed[]=' . TestNkeys::seed()];
    }

    #[DataProvider('dsnQueriesWhoseNkeySeedIsNotANonEmptyString')]
    public function testBuildRejectsANkeySeedInTheDsnQueryThatIsNotANonEmptyString(string $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::NKEY_SEED_MUST_BE_A_STRING);

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/test-stream/test-topic?' . $query);
    }

    /**
     * The merge keeps an explicit null, as for every option. The README warns about it, as its options block lists
     * nkey_seed: null.
     */
    public function testAnExplicitNullNkeySeedOptionHidesASeedInTheDsnQuery(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?nkey_seed=' . TestNkeys::seed(),
            ['nkey_seed' => null]
        );

        self::assertNull($this->extractNatsOptions($configuration->client)->nonceSigner);
    }

    public function testBuildWithANullNkeySeedHasNoSigner(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic',
            ['nkey_seed' => null]
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertNull($options->nonceSigner);
        self::assertNull($options->nkey);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function credentialsNextToASeed(): iterable
    {
        yield 'username and password in the DSN' => ['nats://admin:some-password@localhost:4222/test-stream/test-topic', []];
        yield 'username alone in the DSN' => ['nats://admin@localhost:4222/test-stream/test-topic', []];
        yield 'password alone in the DSN' => ['nats://:some-password@localhost:4222/test-stream/test-topic', []];
        yield 'username option' => ['nats://localhost:4222/test-stream/test-topic', ['username' => 'admin']];
        yield 'password option' => ['nats://localhost:4222/test-stream/test-topic', ['password' => 'some-password']];
        yield 'token option' => ['nats://localhost:4222/test-stream/test-topic', ['token' => 'some-token']];
        yield 'token option, next to a jwt' => ['nats://localhost:4222/test-stream/test-topic', ['token' => 'some-token', 'jwt' => 'user-jwt']];
    }

    /**
     * On a server with both kinds of users the NKey wins without a word, even over a wrong password, so the connection
     * would not be who the configuration says. The error repeats none of the values.
     *
     * @param array<string, mixed> $options
     */
    #[RequiresPhpExtension('sodium')]
    #[DataProvider('credentialsNextToASeed')]
    public function testBuildRejectsASeedNextToAUsernamePasswordOrToken(string $dsn, array $options): void
    {
        try {
            (new NatsTransportConfigurationBuilder())->build($dsn, $options + ['nkey_seed' => TestNkeys::seed()]);
            self::fail('A seed next to another credential was accepted.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame(
                'The nkey_seed option cannot be combined with a username, password or token, from the DSN or the options: a '
                . 'server with NKey users would log the connection in with the NKey and ignore them, even wrong ones, and on '
                . 'a server that sends no nonce the client would refuse the login, as there is nothing to sign. Remove them, '
                . 'or remove the seed.',
                $refused->getMessage(),
            );
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function optionsThatConfigureASeed(): iterable
    {
        yield 'the seed alone' => [['nkey_seed' => TestNkeys::seed()]];
        yield 'nkey repeating the seed\'s public key' => [['nkey' => TestNkeys::publicKey(), 'nkey_seed' => TestNkeys::seed()]];
    }

    /**
     * The nkey option stays as an optional check of the seed: nothing in it is deprecated.
     *
     * @param array<string, mixed> $options
     */
    #[RequiresPhpExtension('sodium')]
    #[DataProvider('optionsThatConfigureASeed')]
    public function testTheNkeyOptionIsNotDeprecated(array $options): void
    {
        $deprecations = [];
        set_error_handler(static function (int $severity, string $message) use (&$deprecations): bool {
            if ($severity === E_USER_DEPRECATED) {
                $deprecations[] = $message;
            }

            return true;
        });

        try {
            (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/test-stream/test-topic', $options);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations);
    }

    #[RequiresPhpExtension('sodium')]
    public function testBuildRejectsAnInvalidNkeySeedWithoutRepeatingIt(): void
    {
        $invalidSeed = TestNkeys::mistypedSeed();

        try {
            (new NatsTransportConfigurationBuilder())->build(
                'nats://localhost:4222/test-stream/test-topic',
                ['nkey_seed' => $invalidSeed]
            );
            self::fail('An invalid NKey seed was accepted.');
        } catch (InvalidArgumentException $invalid) {
            self::assertStringStartsWith('The NKey seed cannot be used: ', $invalid->getMessage());
            self::assertStringNotContainsString($invalidSeed, $invalid->getMessage());
            self::assertNull($invalid->getPrevious(), 'The frames of the client\'s exception hold the whole seed.');
        }
    }

    /**
     * The pair prints the public key right under the seed, and a .creds file holds the seed under the JWT, so these are easy
     * mistakes. The client's own words for them say nothing about what a seed looks like.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function valuesThatAreNotASeed(): iterable
    {
        yield 'the public key' => [TestNkeys::publicKey(), 'Invalid NKey seed encoding'];
        yield 'a JWT' => ['a.user.jwt', 'Invalid base32 character in NKey encoding'];
        yield 'the text of a whole .creds file' => [
            "-----BEGIN NATS USER JWT-----\na.user.jwt\n------END NATS USER JWT------\n\n-----BEGIN USER NKEY SEED-----\n"
            . TestNkeys::seed() . "\n------END USER NKEY SEED------\n",
            'Invalid base32 character in NKey encoding',
        ];
    }

    #[RequiresPhpExtension('sodium')]
    #[DataProvider('valuesThatAreNotASeed')]
    public function testBuildSaysWhatASeedLooksLikeForAValueThatIsNotOne(string $notASeed, string $clientsMessage): void
    {
        try {
            (new NatsTransportConfigurationBuilder())->build(
                'nats://localhost:4222/test-stream/test-topic',
                ['nkey_seed' => $notASeed]
            );
            self::fail('A value that is not a seed was accepted.');
        } catch (InvalidArgumentException $invalid) {
            self::assertSame(
                'The NKey seed cannot be used: ' . $clientsMessage . '. A user seed starts with SU, and a .creds file holds it under '
                . 'its BEGIN USER NKEY SEED line.',
                $invalid->getMessage(),
            );
        }
    }

    public function testBuildUsesDsnCredentialsAndDefaultPortWhenOverridesAreAbsent(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://dsn-user:dsn-pass@localhost/test-stream/test-topic',
            []
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertSame('nats://localhost:4222', $options->servers[0]);
        self::assertSame('dsn-user', $options->username);
        self::assertSame('dsn-pass', $options->password);
    }

    public function testBuildDecodesDsnCredentialsWithRawUrlDecodePreservingLiteralPlus(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://user:S3cr3t+P%40ss@localhost/test-stream/test-topic',
            []
        );

        $options = $this->extractNatsOptions($configuration->client);

        // rawurldecode (not urldecode) decodes %40 -> @ while preserving a literal '+'.
        // urldecode would corrupt the password to "S3cr3t P@ss" by turning '+' into a space.
        self::assertSame('user', $options->username);
        self::assertSame('S3cr3t+P@ss', $options->password);
    }

    public function testBuildPreservesSignificantWhitespaceInDsnCredentials(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://%20user%20:%20p%40ss%20@localhost/test-stream/test-topic',
            []
        );

        $options = $this->extractNatsOptions($configuration->client);

        // Leading/trailing whitespace is significant in a credential and must NOT be trimmed away.
        self::assertSame(' user ', $options->username);
        self::assertSame(' p@ss ', $options->password);
    }

    public function testBuildPreservesSignificantWhitespaceInExplicitCredentialOptions(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            self::VALID_DSN,
            ['username' => '  user  ', 'password' => '  secret  ']
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertSame('  user  ', $options->username);
        self::assertSame('  secret  ', $options->password);
    }

    /**
     * A credential option given as a number or a boolean, as YAML gives `password: 1234`, reaches the client
     * as a string.
     */
    #[DataProvider('scalarCredentialValues')]
    public function testBuildPassesScalarCredentialOptionsAsStrings(int|float|bool $value, string $expected): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['username' => $value, 'password' => $value]);

        $options = $this->extractNatsOptions($configuration->client);

        self::assertSame($expected, $options->username);
        self::assertSame($expected, $options->password);
    }

    /**
     * @return iterable<string, array{int|float|bool, string}>
     */
    public static function scalarCredentialValues(): iterable
    {
        yield 'int' => [1234, '1234'];
        yield 'float' => [12.5, '12.5'];
        yield 'true' => [true, '1'];
    }

    /**
     * A credential option that is not a scalar is ignored, and the credentials in the DSN are used.
     */
    public function testBuildFallsBackToTheDsnCredentialsForNonScalarOptions(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            self::VALID_DSN,
            ['username' => ['someone-else'], 'password' => ['other-secret']]
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertSame('admin', $options->username);
        self::assertSame('password', $options->password);
    }

    public function testBuildNormalizesStringBooleanAndNullableStringOptions(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            self::VALID_DSN,
            [
                'tls_required' => 'yes',
                'tls_handshake_first' => '1',
                'tls_verify_peer' => '0',
                'tls_ca_file' => '   ',
                'token' => '',
            ]
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertTrue($options->tlsRequired);
        self::assertTrue($options->tlsHandshakeFirst);
        self::assertFalse($options->tlsVerifyPeer);
        self::assertNull($options->tlsCaFile);
        self::assertNull($options->token);
    }

    #[DataProvider('falseyBooleanStringProvider')]
    public function testBuildTreatsNonAllowlistedBooleanStringsAsFalse(string $value): void
    {
        // Only 1/true/yes/on are truthy; everything else (false/no/off/2/unknown/empty) is false.
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'ack_sync' => $value,
            'scheduled_messages' => $value,
        ]);

        self::assertFalse($configuration->isAckSyncEnabled());
        self::assertFalse($configuration->isScheduledMessagesEnabled());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function falseyBooleanStringProvider(): iterable
    {
        yield 'false' => ['false'];
        yield 'no' => ['no'];
        yield 'off' => ['off'];
        yield 'numeric 2' => ['2'];
        yield 'unknown word' => ['disabled'];
        yield 'empty string' => [''];
    }

    public function testBuildWithNonNumericBatchingThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batching option must be numeric.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['batching' => 'abc']);
    }

    public function testBuildNormalizesIntegerBooleanOptions(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            self::VALID_DSN,
            ['tls_verify_peer' => 0]
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertFalse($options->tlsVerifyPeer);
    }

    /**
     * Only a value that explicitly disables it turns TLS peer verification off. Any other value keeps the
     * secure default, including one the coercion does not recognize and an empty one, which used to turn
     * verification off without a word (#42).
     */
    #[DataProvider('tlsVerifyPeerValues')]
    public function testTlsVerifyPeerStaysOnUnlessExplicitlyDisabled(mixed $value, bool $expected): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['tls_verify_peer' => $value]);

        self::assertSame($expected, $this->extractNatsOptions($configuration->client)->tlsVerifyPeer);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function tlsVerifyPeerValues(): iterable
    {
        foreach (['false', 'FALSE', '0', 'no', 'Off'] as $disabling) {
            yield "'{$disabling}' disables it" => [$disabling, false];
        }
        yield 'false disables it' => [false, false];
        yield '0 disables it' => [0, false];

        foreach (['true', '1', 'yes', 'on', 'enabled', 'y', 'verify', ''] as $other) {
            yield "'{$other}' keeps it on" => [$other, true];
        }
        yield 'true keeps it on' => [true, true];
        yield '1 keeps it on' => [1, true];
        yield 'null keeps it on' => [null, true];
        yield 'a non-scalar keeps it on' => [[], true];
    }

    /**
     * The same holds for a value given in the DSN query string, where an unset environment variable in a
     * templated DSN leaves an empty one.
     */
    #[DataProvider('tlsVerifyPeerQueries')]
    public function testTlsVerifyPeerInTheDsnStaysOnUnlessExplicitlyDisabled(string $query, bool $expected): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN . $query);

        self::assertSame($expected, $this->extractNatsOptions($configuration->client)->tlsVerifyPeer);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function tlsVerifyPeerQueries(): iterable
    {
        yield 'left out' => ['', true];
        yield 'empty' => ['?tls_verify_peer=', true];
        yield 'unrecognized' => ['?tls_verify_peer=enabled', true];
        yield 'false' => ['?tls_verify_peer=false', false];
        yield 'off' => ['?tls_verify_peer=off', false];
    }

    public function testBuildWithNonScalarOptionsCoerceToSafeDefaults(): void
    {
        // A non-scalar boolean option coerces to false; a non-scalar nullable string coerces to null.
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            self::VALID_DSN,
            ['tls_required' => [], 'token' => []]
        );

        $options = $this->extractNatsOptions($configuration->client);

        self::assertFalse($options->tlsRequired);
        self::assertNull($options->token);
    }

    public function testBuildWithPathMissingTopicThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('NATS DSN must contain both stream name and topic name (format: /stream/topic).');

        // A path with only a stream and no topic ("/a") is reported by the structural segment check.
        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/a', []);
    }

    public function testBuildWithNegativeStreamMaxMessagesThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_max_messages option must be a non-negative integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_max_messages' => -1]);
    }

    public function testBuildWithNegativeStreamMaxMessagesPerSubjectThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_max_messages_per_subject option must be a non-negative integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_max_messages_per_subject' => -1]);
    }

    public function testBuildWithNonIntegerStreamMaxMessagesThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_max_messages option must be a non-negative integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_max_messages' => 1.5]);
    }

    public function testBuildWithNonIntegerStreamMaxMessagesPerSubjectThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_max_messages_per_subject option must be a non-negative integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_max_messages_per_subject' => 1.5]);
    }

    public function testBuildWithStreamMaxMessagesFromQueryString(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?stream_max_messages=500',
            []
        );

        self::assertSame(500, $configuration->streamMaxMessages());
    }

    public function testBuildWithNegativeStreamMaxBytesThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_max_bytes option must be a non-negative integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_max_bytes' => -1]);
    }

    public function testBuildWithConnectionTimeoutPropagatesMs(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            self::VALID_DSN,
            ['connection_timeout' => 2.5]
        );

        $options = $this->extractNatsOptions($configuration->client);
        self::assertSame(2500, $options->connectTimeoutMs);
    }

    /**
     * A positive timeout below half a millisecond rounds to 0 ms, which the client refuses, so it is raised to
     * 1 ms, like ack_wait and max_batch_timeout.
     */
    public function testBuildClampsSubMillisecondTimeoutsToOneMs(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'connection_timeout' => 0.0004,
            'request_timeout' => 0.0004,
        ]);

        $options = $this->extractNatsOptions($configuration->client);

        self::assertSame(1, $options->connectTimeoutMs);
        self::assertSame(1, $options->requestTimeoutMs);
    }

    /**
     * A null timeout, which YAML gives for `~`, keeps the default instead of falling to the 1 ms floor.
     */
    public function testBuildUsesTheDefaultTimeoutsForNullOptions(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'connection_timeout' => null,
            'request_timeout' => null,
        ]);

        $options = $this->extractNatsOptions($configuration->client);

        self::assertSame(1000, $options->connectTimeoutMs);
        self::assertSame(10_000, $options->requestTimeoutMs);
    }

    /**
     * Unless `reconnect` is on, the client runs with reconnect off, so that a lost connection leaves it Closed and
     * the transport dials again itself; the attempt count stays the client's own default for when it is on, and
     * pedantic protocol checks are off either way.
     */
    public function testBuildTurnsClientReconnectAndPedanticModeOff(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN);
        $options = $this->extractNatsOptions($configuration->client);

        self::assertFalse($configuration->isReconnectEnabled());
        self::assertNull($configuration->maxReconnectAttempts());
        self::assertFalse($options->reconnectEnabled);
        self::assertSame((new NatsOptions())->maxReconnectAttempts, $options->maxReconnectAttempts);
        self::assertFalse($options->pedantic);
    }

    /**
     * Before request_timeout existed, every request waited the client's default of 10 seconds (#51).
     */
    public function testRequestTimeoutDefaultsToTenSeconds(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN);

        self::assertSame(10_000, $this->extractNatsOptions($configuration->client)->requestTimeoutMs);
    }

    /**
     * Seconds, fractions kept, from the options and from the DSN query, the options winning (#51).
     */
    public function testBuildWithRequestTimeoutPropagatesMs(): void
    {
        $builder = new NatsTransportConfigurationBuilder();

        self::assertSame(2500, $this->extractNatsOptions($builder->build(self::VALID_DSN, ['request_timeout' => 2.5])->client)->requestTimeoutMs);
        self::assertSame(30_000, $this->extractNatsOptions($builder->build(self::VALID_DSN . '?request_timeout=30')->client)->requestTimeoutMs);
        self::assertSame(45_000, $this->extractNatsOptions($builder->build(self::VALID_DSN . '?request_timeout=30', ['request_timeout' => 45])->client)->requestTimeoutMs);
    }

    #[DataProvider('invalidRequestTimeoutValues')]
    public function testBuildWithInvalidRequestTimeoutThrowsException(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('request_timeout');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['request_timeout' => $value]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidRequestTimeoutValues(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'non-numeric' => ['soon'];
    }

    private function extractNatsOptions(NatsClient $client): NatsOptions
    {
        $clientReflection = new \ReflectionClass($client);
        $connectionProperty = $clientReflection->getProperty('connection');
        $connection = $connectionProperty->getValue($client);

        $connectionReflection = new \ReflectionClass($connection);
        $optionsProperty = $connectionReflection->getProperty('options');

        /** @var NatsOptions $options */
        $options = $optionsProperty->getValue($connection);

        return $options;
    }

    public function testBuildWithWildcardInStreamNameThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('NATS stream name');

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/str*eam/topic', []);
    }

    public function testBuildWithSpaceInTopicThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('NATS topic name');

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/stream/top%20ic', []);
    }

    public function testBuildWithDotInStreamNameThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('NATS stream name');

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/str.eam/topic', []);
    }

    public function testBuildWithGreaterThanInTopicThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('NATS topic name');

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/stream/topic%3E', []);
    }

    public function testPingAfterIdleDefaultsToThirtySeconds(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN);

        self::assertSame(30.0, $configuration->pingAfterIdleSeconds());
    }

    /**
     * 0 turns the check off, and fractions of a second are kept, from the DSN query as from the options.
     */
    public function testPingAfterIdleAcceptsZeroAndFractionsFromTheQueryAndTheOptions(): void
    {
        $builder = new NatsTransportConfigurationBuilder();

        self::assertSame(0.0, $builder->build(self::VALID_DSN . '?ping_after_idle=0')->pingAfterIdleSeconds());
        self::assertSame(2.5, $builder->build(self::VALID_DSN . '?ping_after_idle=2.5')->pingAfterIdleSeconds());
        self::assertSame(45.0, $builder->build(self::VALID_DSN . '?ping_after_idle=2.5', ['ping_after_idle' => 45])->pingAfterIdleSeconds());
    }

    #[DataProvider('invalidPingAfterIdleValues')]
    public function testBuildWithInvalidPingAfterIdleThrowsException(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ping_after_idle');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['ping_after_idle' => $value]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidPingAfterIdleValues(): iterable
    {
        yield 'negative' => [-1];
        yield 'non-numeric' => ['soon'];
    }

    /**
     * An option the transport does not know is refused, with the closest one when one is near (5.10.0). Up to 5.9.x it
     * was ignored without a word, and the default stayed in place.
     *
     * @param array<array-key, mixed> $options
     */
    #[DataProvider('unknownOptions')]
    public function testBuildRefusesAnUnknownOption(string $dsn, array $options, string $expected): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);

        (new NatsTransportConfigurationBuilder())->build($dsn, $options);
    }

    /**
     * @return iterable<string, array{string, array<array-key, mixed>, string}>
     */
    public static function unknownOptions(): iterable
    {
        $none = ' See "Configuration Options" in the README for the options it takes.';

        yield 'a letter more, in the options' => [self::VALID_DSN, ['max_delivers' => 3], "Unknown option 'max_delivers' in the options of the NATS transport. Did you mean 'max_deliver'?"];
        yield 'a letter more, in the DSN query' => [self::VALID_DSN . '?retry_handeler=nats', [], "Unknown option 'retry_handeler' in the DSN query of the NATS transport. Did you mean 'retry_handler'?"];
        yield 'two letters swapped' => [self::VALID_DSN . '?bacthing=5', [], "Unknown option 'bacthing' in the DSN query of the NATS transport. Did you mean 'batching'?"];
        yield 'in capitals' => [self::VALID_DSN . '?RETRY_HANDLER=nats', [], "Unknown option 'RETRY_HANDLER' in the DSN query of the NATS transport. Did you mean 'retry_handler'?"];
        yield 'without the word before it' => [self::VALID_DSN . '?retention=interest', [], "Unknown option 'retention' in the DSN query of the NATS transport. Did you mean 'stream_retention'?"];
        yield 'without the word after it' => [self::VALID_DSN, ['tls_peer' => 'nats.internal'], "Unknown option 'tls_peer' in the options of the NATS transport. Did you mean 'tls_peer_name'?"];
        yield 'the nearest of several' => [self::VALID_DSN, ['stream_max_message' => 5], "Unknown option 'stream_max_message' in the options of the NATS transport. Did you mean 'stream_max_messages'?"];
        yield 'nothing near' => [self::VALID_DSN, ['colour' => 'blue'], "Unknown option 'colour' in the options of the NATS transport." . $none];
        yield 'three letters more than a short name' => [self::VALID_DSN, ['tokenxyz' => 'x'], "Unknown option 'tokenxyz' in the options of the NATS transport." . $none];
        yield 'a list entry' => [self::VALID_DSN, ['batching' => 5, 7 => 'x'], "Unknown option '7' in the options of the NATS transport." . $none];
        yield 'after a known option in the query' => [self::VALID_DSN . '?batching=5&max_delivers=3', [], "Unknown option 'max_delivers' in the DSN query of the NATS transport. Did you mean 'max_deliver'?"];
        yield 'with no value in the query' => [self::VALID_DSN . '?scheduled', [], "Unknown option 'scheduled' in the DSN query of the NATS transport."];
        yield 'two letters swapped in a short name' => [self::VALID_DSN, ['bakcoff' => [1]], "Unknown option 'bakcoff' in the options of the NATS transport. Did you mean 'backoff'?"];
        yield 'a quarter of a long name changed' => [self::VALID_DSN . '?max_recon_attempt=3', [], "Unknown option 'max_recon_attempt' in the DSN query of the NATS transport. Did you mean 'max_reconnect_attempts'?"];
        yield 'more than a quarter of a long name changed' => [self::VALID_DSN, ['stream_max_msg_per_subj' => 5], "Unknown option 'stream_max_msg_per_subj' in the options of the NATS transport." . $none];
        yield 'the start of a name, not up to an underscore' => [self::VALID_DSN . '?sched=1', [], "Unknown option 'sched' in the DSN query of the NATS transport." . $none];
        yield 'the end of a name, not from an underscore' => [self::VALID_DSN, ['eplicas' => 3], "Unknown option 'eplicas' in the options of the NATS transport." . $none];
        yield 'equally near two options, the first of them' => [self::VALID_DSN . '?ack=1', [], "Unknown option 'ack' in the DSN query of the NATS transport. Did you mean 'ack_wait'?"];
        yield 'after a parameter with no name' => [self::VALID_DSN . '?=x&max_delivers=3', [], "Unknown option 'max_delivers' in the DSN query of the NATS transport. Did you mean 'max_deliver'?"];
        yield 'a number as the name in the query' => [self::VALID_DSN . '?7=x', [], "Unknown option '7' in the DSN query of the NATS transport." . $none];
    }

    /**
     * What Symfony adds to the options, and what parse_str() makes nothing of, are accepted.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('queriesAndOptionsWithNothingUnknown')]
    public function testBuildAcceptsWhatNamesNoUnknownOption(string $dsn, array $options): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build($dsn, $options);

        self::assertSame(5, $configuration->batching());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function queriesAndOptionsWithNothingUnknown(): iterable
    {
        yield 'transport_name, which FrameworkBundle adds' => [self::VALID_DSN, ['batching' => 5, 'transport_name' => 'async']];
        yield 'transport_name in the query' => [self::VALID_DSN . '?batching=5&transport_name=async', []];
        yield 'empty parameters' => [self::VALID_DSN . '?&batching=5&&', []];
        yield 'a parameter with no name' => [self::VALID_DSN . '?=x&batching=5', []];
        yield 'a list in the query' => [self::VALID_DSN . '?batching=5&backoff[]=1&backoff[]=2', []];
        yield 'a known option after a credential' => [self::VALID_DSN . '?token=abc&batching=5', []];
    }

    /**
     * Off unless asked for, from the options or from the DSN query (#53).
     */
    public function testDeduplicateIsOffByDefaultAndCanBeEnabled(): void
    {
        $builder = new NatsTransportConfigurationBuilder();

        self::assertFalse($builder->build(self::VALID_DSN)->isDeduplicationEnabled());
        self::assertTrue($builder->build(self::VALID_DSN, ['deduplicate' => true])->isDeduplicationEnabled());
        self::assertTrue($builder->build(self::VALID_DSN . '?deduplicate=true')->isDeduplicationEnabled());
        self::assertFalse($builder->build(self::VALID_DSN . '?deduplicate=true', ['deduplicate' => false])->isDeduplicationEnabled());
    }

    /**
     * without_consumer is off by default and read from the DSN query and the options, the options first.
     */
    public function testBuildReadsWithoutConsumer(): void
    {
        $builder = new NatsTransportConfigurationBuilder();

        self::assertFalse($builder->build(self::VALID_DSN)->isWithoutConsumer());
        self::assertTrue($builder->build(self::VALID_DSN, ['without_consumer' => true])->isWithoutConsumer());
        self::assertTrue($builder->build(self::VALID_DSN . '?without_consumer=true')->isWithoutConsumer());
        self::assertFalse($builder->build(self::VALID_DSN . '?without_consumer=true', ['without_consumer' => false])->isWithoutConsumer());
    }

    /**
     * The options of a failure transport nothing consumes, as an application writes them: a limits stream with an age,
     * replicas, auto_setup, deduplicate and scheduled_messages are all the stream's or the publish's.
     */
    public function testBuildAcceptsTheStreamAndPublishOptionsWithoutConsumer(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'without_consumer' => true,
            'auto_setup' => true,
            'scheduled_messages' => true,
            'deduplicate' => true,
            'stream_retention' => 'limits',
            'stream_max_age' => 2592000,
            'stream_replicas' => 3,
            'batching' => 5,
            'max_batch_timeout' => 2,
            'nak_delay' => 0,
        ]);

        self::assertTrue($configuration->isWithoutConsumer());
        self::assertTrue($configuration->isAutoSetupEnabled());
    }

    /**
     * With without_consumer, what only a consumer would use is refused, by name: from the options and from the DSN query.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('consumerOnlyOptionsProvider')]
    public function testBuildRefusesWhatOnlyAConsumerUsesWithoutConsumer(string $query, array $options, string $named): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The without_consumer option sets up a transport that nothing consumes: its stream gets no consumer, and get() refuses. Remove what only a consumer would use: ' . $named . '.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN . $query, $options + ['without_consumer' => true]);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function consumerOnlyOptionsProvider(): iterable
    {
        yield 'consumer in the options' => ['', ['consumer' => 'failed'], 'consumer'];
        yield 'consumer in the DSN' => ['?consumer=failed', [], 'consumer'];
        yield 'the default consumer name, written out' => ['', ['consumer' => 'client'], 'consumer'];
        yield 'nats mode' => ['', ['retry_handler' => 'nats'], 'retry_handler'];
        yield 'retry_via copy' => ['', ['retry_via' => 'copy'], 'retry_via'];
        yield 'retry_via nak' => ['?retry_via=nak', [], 'retry_via'];
        yield 'ack_wait' => ['', ['ack_wait' => 30], 'ack_wait'];
        yield 'max_deliver' => ['', ['max_deliver' => 5], 'max_deliver'];
        yield 'backoff' => ['', ['backoff' => [1, 2]], 'backoff'];
        yield 'max_ack_pending' => ['', ['max_ack_pending' => 10], 'max_ack_pending'];
        yield 'inactive_threshold' => ['', ['inactive_threshold' => 60], 'inactive_threshold'];
        yield 'replay_policy' => ['', ['replay_policy' => 'instant'], 'replay_policy'];
        yield 'nak_delay' => ['', ['nak_delay' => 0.5], 'nak_delay'];
        yield 'ack_sync' => ['?ack_sync=true', [], 'ack_sync'];
        yield 'several, in a fixed order' => ['?consumer=failed', ['ack_sync' => true, 'max_deliver' => 5, 'retry_handler' => 'nats', 'nak_delay' => 2], 'consumer, retry_handler, max_deliver, nak_delay, ack_sync'];
    }

    /**
     * An interest stream stores nothing without a consumer, so the two are refused together; limits and work-queue
     * streams keep what is sent.
     */
    public function testBuildRefusesAnInterestStreamWithoutConsumer(): void
    {
        $builder = new NatsTransportConfigurationBuilder();
        self::assertTrue($builder->build(self::VALID_DSN, ['without_consumer' => true, 'stream_retention' => 'workqueue'])->isWithoutConsumer());
        self::assertTrue($builder->build(self::VALID_DSN, ['without_consumer' => true, 'stream_retention' => 'limits'])->isWithoutConsumer());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The without_consumer option cannot be combined with stream_retention 'interest': an interest stream keeps a message only for the consumers it has, so without one it would store nothing of what is sent. Use 'limits' or 'workqueue'.");

        $builder->build(self::VALID_DSN, ['without_consumer' => true, 'stream_retention' => 'interest']);
    }

    /**
     * Without the option nothing of this is refused: the consumer's options and an interest stream stay as they were.
     */
    public function testBuildKeepsTheConsumersOptionsWithoutTheOption(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN . '?without_consumer=false', [
            'consumer' => 'failed',
            'max_deliver' => 5,
            'ack_wait' => 30,
            'stream_retention' => 'interest',
        ]);

        self::assertFalse($configuration->isWithoutConsumer());
        self::assertSame('failed', $configuration->consumer());
    }

    public function testDefaultOptionsCoversAllTransportOptionCases(): void
    {
        $reflection = new \ReflectionClass(NatsTransportConfigurationBuilder::class);
        $defaultOptions = $reflection->getConstant('DEFAULT_OPTIONS');

        $enumValues = array_map(static fn (TransportOption $case): string => $case->value, TransportOption::cases());

        self::assertEqualsCanonicalizing($enumValues, array_keys($defaultOptions));
    }

    public function testBuildWithScheduledMessagesEnabledSetsFlag(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            self::VALID_DSN,
            ['scheduled_messages' => true]
        );

        self::assertTrue($configuration->isScheduledMessagesEnabled());
    }

    public function testBuildWithScheduledMessagesDisabledByDefault(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            self::VALID_DSN,
            []
        );

        self::assertFalse($configuration->isScheduledMessagesEnabled());
    }

    public function testBuildWithScheduledMessagesFromDsnQueryString(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://admin:password@localhost:4222/test-stream/test-topic?scheduled_messages=1',
            []
        );

        self::assertTrue($configuration->isScheduledMessagesEnabled());
    }

    public function testBuildWithAckSyncEnabledSetsFlag(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            self::VALID_DSN,
            ['ack_sync' => true]
        );

        self::assertTrue($configuration->isAckSyncEnabled());
    }

    public function testBuildWithAckSyncDisabledByDefault(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            self::VALID_DSN,
            []
        );

        self::assertFalse($configuration->isAckSyncEnabled());
    }

    public function testBuildWithAckSyncFromDsnQueryString(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://admin:password@localhost:4222/test-stream/test-topic?ack_sync=true',
            []
        );

        self::assertTrue($configuration->isAckSyncEnabled());
    }

    public function testBuildCoercesNonZeroIntegerBooleanOptionToTrue(): void
    {
        // Exercises the integer branch of boolean coercion with a non-zero int (→ true).
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['ack_sync' => 1]);

        self::assertTrue($configuration->isAckSyncEnabled());
    }

    public function testBuildCoercesUppercaseBooleanStringToTrue(): void
    {
        // Exercises the case-insensitive (strtolower) boolean string coercion.
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['scheduled_messages' => 'YES']);

        self::assertTrue($configuration->isScheduledMessagesEnabled());
    }

    public function testBuildRetryTuningDefaults(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, []);

        self::assertSame(0, $configuration->nakDelayMs());
        self::assertNull($configuration->ackWaitMs());
        self::assertNull($configuration->maxDeliver());
        self::assertNull($configuration->backoffMs());
    }

    public function testBuildAcceptsNatsRetryTuningOptions(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'nak_delay' => 2.5,
            'ack_wait' => 30,
            'max_deliver' => 5,
            'backoff' => [1, 5, 30],
        ]);

        self::assertSame(2500, $configuration->nakDelayMs());
        self::assertSame(30000, $configuration->ackWaitMs());
        self::assertSame(5, $configuration->maxDeliver());
        self::assertSame([1000, 5000, 30000], $configuration->backoffMs());
    }

    public function testBuildClampsSubMillisecondAckWaitToOneMs(): void
    {
        // A positive sub-millisecond ack_wait must floor to 1ms, never 0 (JetStream treats ack_wait=0
        // as "use the server default", silently disabling the configured redelivery window).
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['ack_wait' => 0.0001]);

        self::assertSame(1, $configuration->ackWaitMs());
    }

    public function testBuildClampsSubMillisecondMaxBatchTimeoutToOneMs(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['max_batch_timeout' => 0.0001]);

        self::assertSame(1, $configuration->maxBatchTimeoutMs());
    }

    public function testBuildWithMaxDeliverBelowBackoffCountThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be greater than the number of backoff entries');

        // max_deliver (1) is below the backoff length (3); NATS would reject the consumer at setup.
        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'max_deliver' => 1,
            'backoff' => [1, 5, 30],
        ]);
    }

    public function testBuildWithMaxDeliverJustAboveBackoffCountIsAccepted(): void
    {
        // Boundary: max_deliver (3) is exactly one more than the backoff length (2), which is accepted.
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'max_deliver' => 3,
            'backoff' => [1, 5],
        ]);

        self::assertSame(3, $configuration->maxDeliver());
        self::assertSame([1000, 5000], $configuration->backoffMs());
    }

    public function testBuildWithNegativeNakDelayThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nak_delay option must be a non-negative');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['nak_delay' => -1]);
    }

    public function testBuildWithNonPositiveAckWaitThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ack_wait option must be a positive');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['ack_wait' => 0]);
    }

    public function testBuildWithNonIntegerMaxDeliverThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_deliver option must be a positive integer');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['max_deliver' => 1.5]);
    }

    public function testBuildWithNonListBackoffThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('backoff option must be a non-empty list');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['backoff' => 'nope']);
    }

    public function testBuildWithNonNumericBackoffElementThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('backoff option must be a list of non-negative numbers');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['backoff' => [1, 'x']]);
    }

    public function testBuildWithMaxDeliverNotExceedingBackoffThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be greater than the number of backoff entries');

        // NATS rejects a consumer whose max_deliver is not strictly greater than the backoff
        // length; here max_deliver (2) equals the backoff count (2), so the builder fails fast.
        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'max_deliver' => 2,
            'backoff' => [1, 5],
        ]);
    }

    public function testBuildWithBackoffFromDsnQueryString(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://admin:password@localhost:4222/test-stream/test-topic?backoff[]=1&backoff[]=5&nak_delay=2',
            []
        );

        self::assertSame([1000, 5000], $configuration->backoffMs());
        self::assertSame(2000, $configuration->nakDelayMs());
    }

    /**
     * The backoff check takes any non-negative number of seconds: 0, and fractions given as floats or strings.
     */
    public function testBuildAcceptsZeroAndFractionalBackoffEntries(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['backoff' => [0, 0.5, '2.5']]);

        self::assertSame([0, 500, 2500], $configuration->backoffMs());
    }

    /**
     * max_deliver on its own, with no backoff schedule to compare it with, is accepted.
     */
    public function testBuildAcceptsMaxDeliverWithoutBackoff(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['max_deliver' => 3]);

        self::assertSame(3, $configuration->maxDeliver());
        self::assertNull($configuration->backoffMs());
    }

    public function testBuildWithDottedTopicNameSucceeds(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/my-stream/orders.created',
            []
        );

        self::assertSame('orders.created', $configuration->topic);
    }

    public function testBuildWithNegativeBatchingThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batching option must be a positive integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['batching' => -1]);
    }

    public function testBuildWithNonIntegerBatchingFloatThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batching option must be a positive integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['batching' => 2.5]);
    }

    public function testBuildWithNegativeConnectionTimeoutThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The connection_timeout option must be a positive value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['connection_timeout' => -1]);
    }

    public function testBuildWithNonNumericConnectionTimeoutThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The connection_timeout option must be numeric.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['connection_timeout' => 'abc']);
    }

    public function testBuildWithZeroMaxBatchTimeoutThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The max_batch_timeout option must be a positive value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['max_batch_timeout' => 0]);
    }

    public function testBuildWithNegativeMaxBatchTimeoutThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The max_batch_timeout option must be a positive value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['max_batch_timeout' => -5]);
    }

    public function testBuildWithNonNumericMaxBatchTimeoutThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The max_batch_timeout option must be numeric.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['max_batch_timeout' => 'fast']);
    }

    public function testBuildWithNegativeStreamReplicasThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_replicas option must be a positive integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_replicas' => -1]);
    }

    public function testBuildWithNonIntegerStreamReplicasThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_replicas option must be a positive integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_replicas' => 2.5]);
    }

    public function testBuildWithNonNumericStreamMaxAgeThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_max_age option must be numeric.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_max_age' => 'old']);
    }

    public function testBuildWithNonIntegerStreamMaxAgeThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_max_age option must be a non-negative integer value.');

        // Fractional seconds are silently truncated by the accessor, so reject them for a clear
        // error, consistent with the sibling integer-only stream limits (max_bytes/max_msgs/...).
        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_max_age' => 2.5]);
    }

    public function testBuildWithArrayBatchingThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batching option must be numeric.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['batching' => [1, 2]]);
    }

    public function testBuildWithMalformedDsnThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The given NATS DSN is invalid.');

        (new NatsTransportConfigurationBuilder())->build(':///', []);
    }

    public function testBuildWithDsnMissingHostThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The given NATS DSN is invalid.');

        (new NatsTransportConfigurationBuilder())->build('nats:///stream/topic', []);
    }

    /**
     * Verifies that every exact DSN string from README.md parses without error.
     */
    #[DataProvider('readmeDsnExamplesProvider')]
    public function testReadmeDsnExamplesParseSuccessfully(string $dsn, string $expectedStream, string $expectedTopic): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build($dsn, []);

        self::assertInstanceOf(NatsTransportConfiguration::class, $configuration);
        self::assertSame($expectedStream, $configuration->streamName);
        self::assertSame($expectedTopic, $configuration->topic);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function readmeDsnExamplesProvider(): iterable
    {
        yield 'README: default port' => [
            'nats-jetstream://localhost/my-stream/my-topic',
            'my-stream',
            'my-topic',
        ];

        yield 'README: custom port' => [
            'nats-jetstream://localhost:5000/my-stream/my-topic',
            'my-stream',
            'my-topic',
        ];

        yield 'README: with authentication' => [
            'nats-jetstream://user:password@localhost:4222/my-stream/my-topic',
            'my-stream',
            'my-topic',
        ];

        yield 'README: with query parameters' => [
            'nats-jetstream://localhost/my-stream/my-topic?consumer=worker&batching=10',
            'my-stream',
            'my-topic',
        ];

        yield 'README: TLS scheme' => [
            'nats-jetstream+tls://localhost:4222/my-stream/my-topic',
            'my-stream',
            'my-topic',
        ];

        yield 'README: quick-start transport' => [
            'nats-jetstream://localhost:4222/my-stream/my-topic',
            'my-stream',
            'my-topic',
        ];

        yield 'README: multi-subject orders' => [
            'nats-jetstream://localhost/events/orders',
            'events',
            'orders',
        ];

        yield 'README: multi-subject payments' => [
            'nats-jetstream://localhost/events/payments',
            'events',
            'payments',
        ];

        yield 'README: fast transport' => [
            'nats-jetstream://localhost/fast-stream/fast-topic',
            'fast-stream',
            'fast-topic',
        ];

        yield 'README: bulk transport' => [
            'nats-jetstream://localhost/bulk-stream/bulk-topic',
            'bulk-stream',
            'bulk-topic',
        ];

        yield 'README: audit transport' => [
            'nats-jetstream://localhost/audit-stream/audit-topic',
            'audit-stream',
            'audit-topic',
        ];

        yield 'README: retry_via nak' => [
            'nats-jetstream://localhost:4222/my-stream/my-topic?retry_via=nak',
            'my-stream',
            'my-topic',
        ];

        yield 'README: scheduled messages DSN' => [
            'nats-jetstream://localhost/my-stream/my-topic?scheduled_messages=true',
            'my-stream',
            'my-topic',
        ];

        yield 'README: cluster transport' => [
            'nats-jetstream+tls://nats.internal:4222/orders/orders.created',
            'orders',
            'orders.created',
        ];
    }

    /**
     * Verifies that all option values from the README "Configuration Options" YAML example
     * are accepted by the builder and produce the expected configuration.
     */
    public function testReadmeConfigurationOptionsAreAccepted(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats-jetstream://localhost:4222/my-stream/my-topic',
            [
                'consumer' => 'my-consumer',
                'batching' => 5,
                'max_batch_timeout' => 1.0,
                'connection_timeout' => 1.0,
                'ping_after_idle' => 30,
                'request_timeout' => 10,
                'reconnect' => false,
                'max_reconnect_attempts' => 10,
                'resend_on_reconnect' => false,
                'jetstream_domain' => null,
                'jetstream_api_prefix' => null,
                'deduplicate' => false,
                'stream_max_age' => 86400,
                'stream_max_bytes' => 1073741824,
                'stream_max_messages' => 1000000,
                'stream_max_messages_per_subject' => 1000,
                'stream_max_message_size' => 1048576,
                'stream_max_consumers' => 10,
                'stream_storage' => 'file',
                'stream_replicas' => 1,
                'stream_placement_cluster' => 'east',
                'stream_placement_tags' => ['ssd', 'eu-west'],
                'stream_retention' => 'limits',
                'stream_discard' => 'old',
                'stream_duplicate_window' => 120,
                'stream_compression' => 'none',
                'stream_description' => 'my stream',
                'stream_deny_delete' => false,
                'stream_deny_purge' => false,
                'stream_allow_direct' => false,
                'stream_allow_rollup_headers' => false,
                'max_ack_pending' => 1000,
                'inactive_threshold' => 300,
                'replay_policy' => 'instant',
                'retry_handler' => 'symfony',
                'ack_sync' => false,
                'scheduled_messages' => false,
                'auto_setup' => false,
            ]
        );

        self::assertSame('my-consumer', $configuration->consumer());
        self::assertSame(5, $configuration->batching());
        self::assertSame(1000, $configuration->maxBatchTimeoutMs());
        self::assertSame(30.0, $configuration->pingAfterIdleSeconds());
        self::assertSame(86400, $configuration->streamMaxAgeSeconds());
        self::assertSame(1073741824, $configuration->streamMaxBytes());
        self::assertSame(1000000, $configuration->streamMaxMessages());
        self::assertSame(1000, $configuration->streamMaxMessagesPerSubject());
        self::assertSame(1048576, $configuration->streamMaxMessageSize());
        self::assertSame(10, $configuration->streamMaxConsumers());
        self::assertSame('file', $configuration->streamStorage()->value);
        self::assertSame(1, $configuration->streamReplicas());
        self::assertSame(['cluster' => 'east', 'tags' => ['ssd', 'eu-west']], $configuration->streamPlacement());
        self::assertFalse($configuration->isReconnectEnabled());
        self::assertSame(10, $configuration->maxReconnectAttempts());
        self::assertFalse($this->extractNatsOptions($configuration->client)->resendJetStreamPublishOnReconnect);
        self::assertNull($configuration->jetStreamDomain());
        self::assertNull($configuration->jetStreamApiPrefix());
        self::assertSame('limits', $configuration->streamRetention()?->value);
        self::assertSame('old', $configuration->streamDiscard()?->value);
        self::assertSame(120, $configuration->streamDuplicateWindowSeconds());
        self::assertSame(StreamCompression::None, $configuration->streamCompression());
        self::assertSame('my stream', $configuration->streamDescription());
        self::assertFalse($configuration->streamDenyDelete());
        self::assertFalse($configuration->streamDenyPurge());
        self::assertFalse($configuration->streamAllowDirect());
        self::assertFalse($configuration->streamAllowRollupHeaders());
        self::assertSame(1000, $configuration->maxAckPending());
        self::assertSame(300000, $configuration->inactiveThresholdMs());
        self::assertSame('instant', $configuration->replayPolicy()?->value);
        self::assertSame(RetryHandler::SYMFONY, $configuration->retryHandler());
        self::assertFalse($configuration->isAckSyncEnabled());
        self::assertFalse($configuration->isScheduledMessagesEnabled());
        self::assertFalse($configuration->isAutoSetupEnabled());
    }

    /**
     * Verifies that README batching examples (1, 5, 20, 50) are all accepted.
     */
    public function testReadmeBatchingExamplesAreAccepted(): void
    {
        $builder = new NatsTransportConfigurationBuilder();

        foreach ([1, 5, 10, 20, 50] as $batchSize) {
            $configuration = $builder->build(self::VALID_DSN, ['batching' => $batchSize]);
            self::assertSame($batchSize, $configuration->batching(), "Batching {$batchSize} should be accepted");
        }
    }

    /**
     * Verifies that README timeout examples are accepted.
     */
    public function testReadmeTimeoutExamplesAreAccepted(): void
    {
        $builder = new NatsTransportConfigurationBuilder();

        // max_batch_timeout examples: 0.5, 1.0, 2.0 (seconds → milliseconds)
        $timeoutCases = [[0.5, 500], [1.0, 1000], [2.0, 2000]];
        foreach ($timeoutCases as [$timeout, $expectedMs]) {
            $configuration = $builder->build(self::VALID_DSN, ['max_batch_timeout' => $timeout]);
            self::assertSame($expectedMs, $configuration->maxBatchTimeoutMs(), "max_batch_timeout {$timeout} should produce {$expectedMs}ms");
        }

        // connection_timeout examples: 1.0, 2.0, 3.0
        foreach ([1.0, 2.0, 3.0] as $timeout) {
            $configuration = $builder->build(self::VALID_DSN, ['connection_timeout' => $timeout]);
            self::assertNotNull($configuration, "connection_timeout {$timeout} should be accepted");
        }

        // request_timeout examples: 10 (the default) and 30
        foreach ([[10, 10_000], [30, 30_000]] as [$timeout, $expectedMs]) {
            $configuration = $builder->build(self::VALID_DSN, ['request_timeout' => $timeout]);
            self::assertSame($expectedMs, $this->extractNatsOptions($configuration->client)->requestTimeoutMs, "request_timeout {$timeout} should produce {$expectedMs}ms");
        }
    }

    /**
     * Verifies that README stream retention policy examples are accepted.
     */
    public function testReadmeStreamRetentionExamplesAreAccepted(): void
    {
        $builder = new NatsTransportConfigurationBuilder();

        // stream_max_age: 86400 (24h) and 0 (unlimited)
        $config = $builder->build(self::VALID_DSN, ['stream_max_age' => 86400]);
        self::assertSame(86400, $config->streamMaxAgeSeconds());

        $config = $builder->build(self::VALID_DSN, ['stream_max_age' => 0]);
        self::assertSame(0, $config->streamMaxAgeSeconds());

        // stream_max_bytes: 1073741824 (1GB)
        $config = $builder->build(self::VALID_DSN, ['stream_max_bytes' => 1073741824]);
        self::assertSame(1073741824, $config->streamMaxBytes());

        // stream_max_messages: 1000000
        $config = $builder->build(self::VALID_DSN, ['stream_max_messages' => 1000000]);
        self::assertSame(1000000, $config->streamMaxMessages());

        // stream_max_messages_per_subject: 1000
        $config = $builder->build(self::VALID_DSN, ['stream_max_messages_per_subject' => 1000]);
        self::assertSame(1000, $config->streamMaxMessagesPerSubject());

        // stream_replicas: 1 and 3
        $config = $builder->build(self::VALID_DSN, ['stream_replicas' => 1]);
        self::assertSame(1, $config->streamReplicas());

        $config = $builder->build(self::VALID_DSN, ['stream_replicas' => 3]);
        self::assertSame(3, $config->streamReplicas());

        // stream_storage: 'file' and 'memory'
        $config = $builder->build(self::VALID_DSN, ['stream_storage' => 'file']);
        self::assertSame('file', $config->streamStorage()->value);

        $config = $builder->build(self::VALID_DSN, ['stream_storage' => 'memory']);
        self::assertSame('memory', $config->streamStorage()->value);
    }

    /**
     * Verifies README query parameter DSN example produces correct option values.
     */
    public function testReadmeQueryParamDsnProducesCorrectValues(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats-jetstream://localhost/my-stream/my-topic?consumer=worker&batching=10',
            []
        );

        self::assertSame('worker', $configuration->consumer());
        self::assertSame(10, $configuration->batching());
    }

    /**
     * Verifies README scheduled messages DSN example enables the feature.
     */
    public function testReadmeScheduledMessagesDsnEnablesFeature(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats-jetstream://localhost/my-stream/my-topic?scheduled_messages=true',
            []
        );

        self::assertTrue($configuration->isScheduledMessagesEnabled());
    }

    /**
     * Verifies the README multi-subject DSN example with options.
     */
    public function testReadmeMultiSubjectOptionsAreAccepted(): void
    {
        $builder = new NatsTransportConfigurationBuilder();

        // Orders transport
        $config = $builder->build('nats-jetstream://localhost/events/orders', [
            'consumer' => 'order-consumer',
            'batching' => 1,
            'stream_max_age' => 300,
        ]);
        self::assertSame('events', $config->streamName);
        self::assertSame('orders', $config->topic);
        self::assertSame('order-consumer', $config->consumer());
        self::assertSame(1, $config->batching());
        self::assertSame(300, $config->streamMaxAgeSeconds());

        // Payments transport
        $config = $builder->build('nats-jetstream://localhost/events/payments', [
            'consumer' => 'payment-consumer',
            'batching' => 2,
        ]);
        self::assertSame('events', $config->streamName);
        self::assertSame('payments', $config->topic);
        self::assertSame('payment-consumer', $config->consumer());
        self::assertSame(2, $config->batching());
    }

    /**
     * Verifies README audit transport example with retention and HA options.
     */
    public function testReadmeAuditTransportOptionsAreAccepted(): void
    {
        $config = (new NatsTransportConfigurationBuilder())->build(
            'nats-jetstream://localhost/audit-stream/audit-topic',
            [
                'consumer' => 'audit-consumer',
                'stream_max_age' => 2592000,
                'stream_replicas' => 3,
            ]
        );

        self::assertSame('audit-stream', $config->streamName);
        self::assertSame('audit-topic', $config->topic);
        self::assertSame('audit-consumer', $config->consumer());
        self::assertSame(2592000, $config->streamMaxAgeSeconds());
        self::assertSame(3, $config->streamReplicas());
    }

    /**
     * Verifies the README "Using a NATS Cluster" example: one TLS server in the DSN, three replicas, the
     * reconnect mode, and tls_required so that the servers learned from the cluster are dialled with TLS too.
     */
    public function testReadmeClusterOptionsAreAccepted(): void
    {
        $config = (new NatsTransportConfigurationBuilder())->build(
            'nats-jetstream+tls://nats.internal:4222/orders/orders.created',
            [
                'stream_replicas' => 3,
                'reconnect' => true,
                'max_reconnect_attempts' => 20,
                'tls_required' => true,
                'tls_ca_file' => '/etc/nats/ca.pem',
            ]
        );
        $options = $this->extractNatsOptions($config->client);

        self::assertSame('orders', $config->streamName);
        self::assertSame('orders.created', $config->topic);
        self::assertSame(3, $config->streamReplicas());
        self::assertTrue($config->isReconnectEnabled());
        self::assertSame(20, $config->maxReconnectAttempts());
        self::assertSame(['tls://nats.internal:4222'], $options->servers);
        self::assertTrue($options->reconnectEnabled);
        self::assertSame(20, $options->maxReconnectAttempts);
        self::assertTrue($options->tlsRequired);
        self::assertSame('/etc/nats/ca.pem', $options->tlsCaFile);
    }

    /**
     * The two transports of the README's "JetStream Domains and Leaf Nodes" example.
     */
    public function testReadmeLeafNodeOptionsAreAccepted(): void
    {
        $builder = new NatsTransportConfigurationBuilder();
        $onTheLeafNode = $builder->build('nats-jetstream://leaf.store.internal:4222/orders/orders.created', ['jetstream_domain' => 'hub']);
        $throughAnImport = $builder->build('nats-jetstream://nats.internal:4222/invoices/invoices.created', ['jetstream_api_prefix' => 'JS.from-a.API']);

        self::assertSame(['orders', 'orders.created', 'hub', null], [$onTheLeafNode->streamName, $onTheLeafNode->topic, $onTheLeafNode->jetStreamDomain(), $onTheLeafNode->jetStreamApiPrefix()]);
        self::assertSame(['invoices', 'invoices.created', null, 'JS.from-a.API'], [$throughAnImport->streamName, $throughAnImport->topic, $throughAnImport->jetStreamDomain(), $throughAnImport->jetStreamApiPrefix()]);
    }

    public function testBuildAcceptsAndNormalizesNewStreamAndConsumerOptions(): void
    {
        $config = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_retention' => 'WorkQueue',
            'stream_discard' => 'New',
            'stream_duplicate_window' => 30,
            'stream_max_message_size' => 1048576,
            'stream_max_consumers' => 4,
            'stream_compression' => 'S2',
            'stream_description' => 'demo',
            'stream_deny_delete' => 'true',
            'stream_deny_purge' => '1',
            'stream_allow_direct' => 'yes',
            'stream_allow_rollup_headers' => 'false',
            'max_ack_pending' => 256,
            'inactive_threshold' => 5,
            'replay_policy' => 'Original',
            'auto_setup' => 'true',
        ]);

        self::assertSame(RetentionPolicy::WorkQueue, $config->streamRetention());
        self::assertSame(DiscardPolicy::New, $config->streamDiscard());
        self::assertSame(30, $config->streamDuplicateWindowSeconds());
        self::assertSame(1048576, $config->streamMaxMessageSize());
        self::assertSame(4, $config->streamMaxConsumers());
        self::assertSame(StreamCompression::S2, $config->streamCompression());
        self::assertSame('demo', $config->streamDescription());
        self::assertTrue($config->streamDenyDelete());
        self::assertTrue($config->streamDenyPurge());
        self::assertTrue($config->streamAllowDirect());
        self::assertFalse($config->streamAllowRollupHeaders());
        self::assertSame(256, $config->maxAckPending());
        self::assertSame(5000, $config->inactiveThresholdMs());
        self::assertSame(ReplayPolicy::Original, $config->replayPolicy());
        self::assertTrue($config->isAutoSetupEnabled());
    }

    public function testBuildLeavesNewOptionsUnsetByDefault(): void
    {
        $config = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, []);

        self::assertNull($config->streamRetention());
        self::assertNull($config->streamDiscard());
        self::assertNull($config->streamDuplicateWindowSeconds());
        self::assertNull($config->streamMaxMessageSize());
        self::assertNull($config->streamMaxConsumers());
        self::assertNull($config->streamCompression());
        self::assertNull($config->streamDescription());
        self::assertNull($config->streamDenyDelete());
        self::assertNull($config->maxAckPending());
        self::assertNull($config->inactiveThresholdMs());
        self::assertNull($config->replayPolicy());
        self::assertFalse($config->isAutoSetupEnabled());
        self::assertNull($config->streamPlacement());
        self::assertFalse($config->isReconnectEnabled());
        self::assertNull($config->maxReconnectAttempts());
    }

    public function testBuildWithInvalidRetentionThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid stream_retention option 'forever'. Allowed values are 'limits', 'interest', 'workqueue'.");

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_retention' => 'forever']);
    }

    public function testBuildWithInvalidDiscardThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid stream_discard option 'both'. Allowed values are 'old', 'new'.");

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_discard' => 'both']);
    }

    public function testBuildWithInvalidCompressionThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid stream_compression option 'gzip'. Allowed values are 'none', 's2'.");

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_compression' => 'gzip']);
    }

    public function testBuildWithInvalidReplayPolicyThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid replay_policy option 'replay'. Allowed values are 'instant', 'original'.");

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['replay_policy' => 'replay']);
    }

    public function testBuildWithDuplicateWindowExceedingMaxAgeThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_duplicate_window option (120s) must not exceed stream_max_age (60s)');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_max_age' => 60,
            'stream_duplicate_window' => 120,
        ]);
    }

    public function testBuildAllowsDuplicateWindowEqualToMaxAge(): void
    {
        // NATS itself produces this combination: creating a stream with a finite max_age and no
        // explicit window leaves duplicate_window clamped to exactly max_age, so equal must be valid.
        $config = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_max_age' => 60,
            'stream_duplicate_window' => 60,
        ]);

        self::assertSame(60, $config->streamDuplicateWindowSeconds());
        self::assertSame(60, $config->streamMaxAgeSeconds());
    }

    public function testBuildAllowsDuplicateWindowWhenMaxAgeIsUnlimited(): void
    {
        $config = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_max_age' => 0,
            'stream_duplicate_window' => 120,
        ]);

        self::assertSame(120, $config->streamDuplicateWindowSeconds());
    }

    /**
     * A null stream_max_age, like one left out, means no age limit, so any duplicate window is accepted.
     */
    public function testBuildTreatsANullMaxAgeAsUnlimitedForTheDuplicateWindow(): void
    {
        $config = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_max_age' => null,
            'stream_duplicate_window' => 120,
        ]);

        self::assertSame(120, $config->streamDuplicateWindowSeconds());
        self::assertSame(0, $config->streamMaxAgeSeconds());
    }

    public function testBuildWithInvalidMaxAckPendingThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The max_ack_pending option must be a positive integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['max_ack_pending' => 0]);
    }

    #[DataProvider('invalidInactiveThresholdValues')]
    public function testBuildWithInvalidInactiveThresholdThrowsException(mixed $value, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['inactive_threshold' => $value]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidInactiveThresholdValues(): iterable
    {
        yield 'zero' => [0, 'The inactive_threshold option must be a positive value.'];
        yield 'negative' => [-5, 'The inactive_threshold option must be a positive value.'];
        yield 'non-numeric' => ['soon', 'The inactive_threshold option must be numeric.'];
    }

    public function testBuildWithInvalidStreamMaxConsumersThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_max_consumers option must be a positive integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_max_consumers' => 0]);
    }

    public function testBuildWithZeroStreamMaxMessageSizeThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_max_message_size option must be a positive integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_max_message_size' => 0]);
    }

    public function testBuildWithStreamMaxMessageSizeExceedingInt32ThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_max_message_size option must not exceed 2147483647: NATS stores it as a 32-bit integer.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_max_message_size' => 3000000000]);
    }

    public function testBuildAcceptsStreamMaxMessageSizeAtTheInt32Boundary(): void
    {
        $config = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_max_message_size' => 2147483647,
        ]);

        self::assertSame(2147483647, $config->streamMaxMessageSize());
    }

    public function testBuildWithZeroDuplicateWindowThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_duplicate_window option must be a positive integer value.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_duplicate_window' => 0]);
    }

    public function testBuildWithOverlongStreamDescriptionThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_description option must not exceed 4096 characters (got 4097)');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_description' => str_repeat('a', 4097),
        ]);
    }

    public function testBuildAcceptsStreamDescriptionAtTheLengthLimit(): void
    {
        $config = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_description' => str_repeat('a', 4096),
        ]);

        self::assertSame(4096, strlen((string) $config->streamDescription()));
    }

    public function testBuildWithUnrecognizedTriStateBooleanThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid stream_deny_delete option 'maybe'.");

        // Without validation this would coerce to false and be sent to the server as a deliberate
        // instruction to allow deletes, rather than being reported as the typo it is.
        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_deny_delete' => 'maybe']);
    }

    /**
     * Every flag is checked, including those after one that holds a boolean.
     */
    #[DataProvider('laterTriStateFlags')]
    public function testBuildRejectsAnUnrecognizedValueInAnyTriStateFlag(string $flag): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid {$flag} option 'maybe'.");

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_deny_delete' => true, $flag => 'maybe']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function laterTriStateFlags(): iterable
    {
        yield 'stream_deny_purge' => ['stream_deny_purge'];
        yield 'stream_allow_direct' => ['stream_allow_direct'];
        yield 'stream_allow_rollup_headers' => ['stream_allow_rollup_headers'];
    }

    public function testBuildAcceptsEveryRecognizedBooleanTokenForTriStateFlags(): void
    {
        $config = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_deny_delete' => 'on',
            'stream_deny_purge' => 'off',
            'stream_allow_direct' => '1',
            'stream_allow_rollup_headers' => 'no',
        ]);

        self::assertTrue($config->streamDenyDelete());
        self::assertFalse($config->streamDenyPurge());
        self::assertTrue($config->streamAllowDirect());
        self::assertFalse($config->streamAllowRollupHeaders());
    }

    public function testBuildParsesNewOptionsFromDsnQuery(): void
    {
        $config = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?stream_retention=interest&auto_setup=1&replay_policy=original',
            []
        );

        self::assertSame(RetentionPolicy::Interest, $config->streamRetention());
        self::assertSame(ReplayPolicy::Original, $config->replayPolicy());
        self::assertTrue($config->isAutoSetupEnabled());
    }

    public function testBuildAcceptsStreamPlacementOptions(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_placement_cluster' => ' eu-west ',
            'stream_placement_tags' => ['ssd', ' rack-1 ', 'ssd', ''],
        ]);

        self::assertSame('eu-west', $configuration->streamPlacementCluster());
        self::assertSame(['ssd', 'rack-1'], $configuration->streamPlacementTags());
        self::assertSame(['cluster' => 'eu-west', 'tags' => ['ssd', 'rack-1']], $configuration->streamPlacement());
    }

    public function testBuildSplitsCommaSeparatedStreamPlacementTags(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'stream_placement_tags' => 'ssd, eu-west,,',
        ]);

        self::assertNull($configuration->streamPlacementCluster());
        self::assertSame(['ssd', 'eu-west'], $configuration->streamPlacementTags());
        self::assertSame(['tags' => ['ssd', 'eu-west']], $configuration->streamPlacement());
    }

    public function testBuildParsesStreamPlacementFromDsnQueryString(): void
    {
        $listForm = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?stream_placement_cluster=east&stream_placement_tags[]=ssd&stream_placement_tags[]=fast',
            []
        );
        $commaForm = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?stream_placement_tags=ssd,fast',
            []
        );

        self::assertSame(['cluster' => 'east', 'tags' => ['ssd', 'fast']], $listForm->streamPlacement());
        self::assertSame(['tags' => ['ssd', 'fast']], $commaForm->streamPlacement());
    }

    public function testBuildLeavesStreamPlacementUnsetByDefault(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, []);

        self::assertNull($configuration->streamPlacementCluster());
        self::assertNull($configuration->streamPlacementTags());
        self::assertNull($configuration->streamPlacement());
    }

    #[DataProvider('invalidStreamPlacementClusterProvider')]
    public function testBuildWithInvalidStreamPlacementClusterThrowsException(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_placement_cluster option must be a non-empty string.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_placement_cluster' => $value]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidStreamPlacementClusterProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'whitespace only' => ['   '];
        yield 'boolean' => [true];
        yield 'array' => [['east']];
    }

    #[DataProvider('invalidStreamPlacementTagsProvider')]
    public function testBuildWithInvalidStreamPlacementTagsThrowsException(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_placement_tags option must be a non-empty list of non-empty strings, or a comma-separated string of them.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_placement_tags' => $value]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidStreamPlacementTagsProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'only separators and whitespace' => [' , ,'];
        yield 'empty list' => [[]];
        yield 'list with only blank tags' => [['', '  ']];
        yield 'list with a nested array' => [['ssd', ['nested']]];
        yield 'list with a boolean' => [['ssd', true]];
        yield 'boolean' => [false];
    }

    public function testBuildWithReconnectOptionsPropagatesToNatsOptions(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'reconnect' => 'true',
            'max_reconnect_attempts' => '25',
        ]);
        $options = $this->extractNatsOptions($configuration->client);

        self::assertTrue($configuration->isReconnectEnabled());
        self::assertSame(25, $configuration->maxReconnectAttempts());
        self::assertTrue($options->reconnectEnabled);
        self::assertSame(25, $options->maxReconnectAttempts);
    }

    public function testBuildWithReconnectFromDsnQueryString(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?reconnect=1&max_reconnect_attempts=3',
            []
        );
        $options = $this->extractNatsOptions($configuration->client);

        self::assertTrue($options->reconnectEnabled);
        self::assertSame(3, $options->maxReconnectAttempts);
    }

    /**
     * The attempt count is forwarded only when configured, so the client's own default must survive
     * a bare `reconnect: true` - otherwise a client-side change of that default would be masked here.
     */
    public function testBuildKeepsTheClientReconnectAttemptDefaultWhenOnlyReconnectIsEnabled(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['reconnect' => true]);
        $options = $this->extractNatsOptions($configuration->client);

        self::assertTrue($options->reconnectEnabled);
        self::assertSame((new NatsOptions())->maxReconnectAttempts, $options->maxReconnectAttempts);
    }

    public function testResendOnReconnectIsOffByDefault(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['reconnect' => true]);

        self::assertFalse($this->extractNatsOptions($configuration->client)->resendJetStreamPublishOnReconnect);
    }

    /**
     * The client sends a publish with a Nats-Msg-Id again on the connection its recovery made (client 2.28.0, #249).
     */
    public function testBuildWithResendOnReconnectPropagatesToNatsOptions(): void
    {
        $builder = new NatsTransportConfigurationBuilder();
        $fromOptions = $builder->build(self::VALID_DSN, ['reconnect' => true, 'resend_on_reconnect' => true]);
        $fromDsn = $builder->build('nats://localhost:4222/test-stream/test-topic?reconnect=true&resend_on_reconnect=true');
        $overriddenByOptions = $builder->build('nats://localhost:4222/test-stream/test-topic?reconnect=true&resend_on_reconnect=true', ['resend_on_reconnect' => 'false']);

        self::assertTrue($this->extractNatsOptions($fromOptions->client)->resendJetStreamPublishOnReconnect);
        self::assertTrue($this->extractNatsOptions($fromDsn->client)->resendJetStreamPublishOnReconnect);
        self::assertFalse($this->extractNatsOptions($overriddenByOptions->client)->resendJetStreamPublishOnReconnect);
    }

    /**
     * Without reconnect the client never replaces the connection a send went out on, so the option would do nothing.
     */
    public function testBuildWithResendOnReconnectWithoutReconnectThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The resend_on_reconnect option needs reconnect: true: only the NATS client\'s own recovery sends a publish again on the new connection.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['resend_on_reconnect' => true]);
    }

    /**
     * The copy sent again goes out up to request_timeout after the first, and JetStream drops it only within the
     * stream's duplicate window.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('duplicateWindowsNotLongerThanTheRequestTimeout')]
    public function testBuildWithResendOnReconnectAndADuplicateWindowNotLongerThanTheRequestTimeoutThrowsException(array $options, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['reconnect' => true, 'resend_on_reconnect' => true] + $options);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function duplicateWindowsNotLongerThanTheRequestTimeout(): iterable
    {
        yield 'as long as the default request_timeout' => [
            ['stream_duplicate_window' => 10],
            'The stream_duplicate_window option (10s) must be longer than request_timeout (10s) with resend_on_reconnect: a publish sent again after the window could be stored twice.',
        ];
        yield 'shorter than a configured request_timeout' => [
            ['stream_duplicate_window' => '20', 'request_timeout' => '30.5'],
            'The stream_duplicate_window option (20s) must be longer than request_timeout (30.5s) with resend_on_reconnect: a publish sent again after the window could be stored twice.',
        ];
    }

    public function testBuildWithResendOnReconnectAcceptsALongerOrAnUnsetDuplicateWindow(): void
    {
        $builder = new NatsTransportConfigurationBuilder();
        $longer = $builder->build(self::VALID_DSN, ['reconnect' => true, 'resend_on_reconnect' => true, 'stream_duplicate_window' => 11]);
        $unset = $builder->build(self::VALID_DSN, ['reconnect' => true, 'resend_on_reconnect' => true]);
        // Without the option a short window is no concern of it.
        $withoutTheOption = $builder->build(self::VALID_DSN, ['reconnect' => true, 'stream_duplicate_window' => 5]);

        self::assertSame(11, $longer->streamDuplicateWindowSeconds());
        self::assertTrue($this->extractNatsOptions($longer->client)->resendJetStreamPublishOnReconnect);
        self::assertNull($unset->streamDuplicateWindowSeconds());
        self::assertTrue($this->extractNatsOptions($unset->client)->resendJetStreamPublishOnReconnect);
        self::assertSame(5, $withoutTheOption->streamDuplicateWindowSeconds());
    }

    #[DataProvider('invalidMaxReconnectAttemptsProvider')]
    public function testBuildWithInvalidMaxReconnectAttemptsThrowsException(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_reconnect_attempts');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['max_reconnect_attempts' => $value]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidMaxReconnectAttemptsProvider(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'fractional' => [1.5];
        yield 'non-numeric' => ['many'];
    }

    /**
     * A float past the range of an int does not survive the cast to an int, which on PHP 8.5 also warns. A numeric string
     * past the largest float becomes 0 in the cast, with no warning.
     *
     * @return iterable<string, array{float|string}>
     */
    public static function numbersThatDoNotSurviveTheCastToAnInt(): iterable
    {
        yield 'the first float, which wrapped around to the smallest int' => [(float) PHP_INT_MAX];
        yield 'a float that wrapped around to a negative number' => [1e19];
        yield 'a float that became 0' => [1e300];
        yield 'infinity, which became 0' => [INF];
        yield 'a string past the largest float, with an exponent' => ['1e400'];
        yield 'a string just past the largest float' => ['1.8e308'];
        yield 'a string past the largest float, in digits' => [str_repeat('9', 400)];
    }

    #[DataProvider('numbersThatDoNotSurviveTheCastToAnInt')]
    public function testBuildRejectsAMaxReconnectAttemptsThatDoesNotSurviveTheCastToAnInt(float|string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The max_reconnect_attempts option is too large to be an integer.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['max_reconnect_attempts' => $value]);
    }

    /**
     * 0 and -1 are refused, so a huge number is how to ask for attempts without an end, and these all worked before there
     * was any check. A numeric string up to the largest float stops at the largest int.
     *
     * @return iterable<string, array{mixed, int}>
     */
    public static function largeMaxReconnectAttempts(): iterable
    {
        yield 'past an int32' => [2147483648, 2147483648];
        yield 'the largest int' => [PHP_INT_MAX, PHP_INT_MAX];
        yield 'the largest float that fits' => [9223372036854774784.0, 9223372036854774784];
        yield 'a string past the range of an int' => ['99999999999999999999', PHP_INT_MAX];
        yield 'a string with an exponent, past the range of an int' => ['1e19', PHP_INT_MAX];
        yield 'a string with an exponent, just below the largest float' => ['1.7e308', PHP_INT_MAX];
    }

    #[DataProvider('largeMaxReconnectAttempts')]
    public function testBuildPassesALargeMaxReconnectAttemptsToTheClient(mixed $value, int $expected): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['reconnect' => true, 'max_reconnect_attempts' => $value]);

        self::assertSame($expected, $this->extractNatsOptions($configuration->client)->maxReconnectAttempts);
    }

    public function testBuildPassesALargeMaxReconnectAttemptsFromTheDsnToTheClient(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?reconnect=1&max_reconnect_attempts=1e19',
        );

        self::assertSame(PHP_INT_MAX, $this->extractNatsOptions($configuration->client)->maxReconnectAttempts);
    }

    public function testBuildRejectsAMaxReconnectAttemptsInTheDsnThatDoesNotSurviveTheCastToAnInt(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The max_reconnect_attempts option is too large to be an integer.');

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/test-stream/test-topic?reconnect=1&max_reconnect_attempts=1e400');
    }

    /**
     * The logger given to build() is the client's, and the client gets none by default: the transport constructed on
     * its own, outside the bundle, logs nothing, as before the logger existed.
     */
    public function testBuildPassesTheLoggerToTheClientAndNoneByDefault(): void
    {
        $logger = new RecordingLogger();

        $withLogger = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [], $logger);
        $withoutLogger = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, []);

        self::assertSame($logger, $this->extractNatsOptions($withLogger->client)->logger);
        self::assertNull($this->extractNatsOptions($withoutLogger->client)->logger);
    }

    public function testBuildLeavesAdditionalSubjectsEmptyByDefault(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, []);

        self::assertSame([], $configuration->additionalSubjects());
    }

    public function testBuildAcceptsAdditionalSubjectsAsList(): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, [
            'additional_subjects' => ['test-topic.updated.>', ' test-topic.deleted.* ', 'test-topic.updated.>'],
        ]);

        self::assertSame(['test-topic.updated.>', 'test-topic.deleted.*'], $configuration->additionalSubjects());
    }

    public function testBuildParsesAdditionalSubjectsFromDsnQueryString(): void
    {
        $commaForm = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?additional_subjects=test-topic.updated.%3E,other.subject',
            []
        );
        $listForm = (new NatsTransportConfigurationBuilder())->build(
            'nats://localhost:4222/test-stream/test-topic?additional_subjects[]=test-topic.updated.>&additional_subjects[]=other.subject',
            []
        );

        self::assertSame(['test-topic.updated.>', 'other.subject'], $commaForm->additionalSubjects());
        self::assertSame(['test-topic.updated.>', 'other.subject'], $listForm->additionalSubjects());
    }

    #[DataProvider('invalidAdditionalSubjectsShapeProvider')]
    public function testBuildWithInvalidAdditionalSubjectsShapeThrowsException(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The additional_subjects option must be a non-empty list of subjects, or a comma-separated string of them.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['additional_subjects' => $value]);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('unusableAdditionalSubjectsProvider')]
    public function testBuildRefusesAnAdditionalSubjectSetupCouldNotUse(array $options, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new NatsTransportConfigurationBuilder())->build('nats://localhost:4222/stream/t', $options);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function unusableAdditionalSubjectsProvider(): iterable
    {
        $notAPattern = 'The additional_subjects entry "%s" is not a subject pattern';

        yield 'the topic itself' => [['additional_subjects' => 't'], 'The additional_subjects entry "t" overlaps the topic.'];
        yield 'two entries that overlap' => [['additional_subjects' => 't.updated.>,t.updated.42'], 'The additional_subjects entry "t.updated.42" overlaps the entry "t.updated.>".'];
        yield 'an entry that overlaps an earlier one through a *' => [['additional_subjects' => 't.a.x,t.*.x'], 'The additional_subjects entry "t.*.x" overlaps the entry "t.a.x".'];
        yield 'an entry that an earlier one overlaps through a *' => [['additional_subjects' => 't.*.x,t.a.x'], 'The additional_subjects entry "t.a.x" overlaps the entry "t.*.x".'];
        yield 'an empty token' => [['additional_subjects' => 't..updated'], sprintf($notAPattern, 't..updated')];
        yield '> before the last token' => [['additional_subjects' => 't.>.updated'], sprintf($notAPattern, 't.>.updated')];
        yield 'whitespace in a token' => [['additional_subjects' => ['t.up dated']], sprintf($notAPattern, 't.up dated')];
        yield 'a wildcard inside a token' => [['additional_subjects' => 't.up*dated'], sprintf($notAPattern, 't.up*dated')];
        yield 'the subjects scheduled messages wait on' => [
            ['additional_subjects' => 't.>', 'scheduled_messages' => true],
            'The additional_subjects entry "t.>" overlaps "t.delayed.>", the subjects scheduled messages wait on.',
        ];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidAdditionalSubjectsShapeProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'only separators' => [' , ,'];
        yield 'empty list' => [[]];
        yield 'list with a nested array' => [['a.b', ['nested']]];
        yield 'list with an integer' => [['a.b', 5]];
        yield 'boolean' => [true];
        yield 'integer' => [5];
    }

    public function testRetryViaIsCopyUnlessSetToNak(): void
    {
        $builder = new NatsTransportConfigurationBuilder();

        self::assertSame(RetryVia::COPY, $builder->build(self::VALID_DSN, [])->retryVia());
        self::assertSame(RetryVia::COPY, $builder->build(self::VALID_DSN, ['retry_via' => 'copy'])->retryVia());
        self::assertSame(RetryVia::NAK, $builder->build(self::VALID_DSN, ['retry_via' => 'nak'])->retryVia());
        self::assertSame(RetryVia::NAK, $builder->build(self::VALID_DSN . '?retry_via=nak', [])->retryVia());
        // The transport's options win over the DSN's query, as for every option.
        self::assertSame(RetryVia::COPY, $builder->build(self::VALID_DSN . '?retry_via=nak', ['retry_via' => 'copy'])->retryVia());
        self::assertNull($builder->build(self::VALID_DSN, ['retry_handler' => 'nats'])->retryVia());
    }

    public function testBuildWithInvalidRetryViaThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid retry_via option 'nack'. Allowed values are 'copy' or 'nak'.");

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['retry_via' => 'nack']);
    }

    /**
     * Any value is refused in nats mode, 'copy' included: NATS redelivers every failed message there, so there is no
     * Symfony retry for the option to route, and 'copy' would read as nats mode retrying by copy.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('retryViaValues')]
    public function testBuildRefusesRetryViaInNatsMode(string $dsn, array $options): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The retry_via option needs retry_handler 'symfony': with retry_handler 'nats', NATS redelivers every failed message and Symfony's retry strategy has no effect.");

        (new NatsTransportConfigurationBuilder())->build($dsn, $options);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function retryViaValues(): iterable
    {
        yield 'copy' => [self::VALID_DSN, ['retry_handler' => 'nats', 'retry_via' => 'copy']];
        yield 'nak' => [self::VALID_DSN, ['retry_handler' => 'nats', 'retry_via' => 'nak']];
        yield 'nak in the DSN' => [self::VALID_DSN . '?retry_handler=nats&retry_via=nak', []];
    }

    /**
     * With retry_via 'nak' the NAK carries Symfony's delay, so a positive nak_delay, which only nats mode reads, is
     * refused; 0, the default, is not.
     */
    public function testBuildRefusesAPositiveNakDelayWithNakRetries(): void
    {
        $builder = new NatsTransportConfigurationBuilder();
        self::assertSame(RetryVia::NAK, $builder->build(self::VALID_DSN, ['retry_via' => 'nak', 'nak_delay' => 0])->retryVia());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The nak_delay option has no effect with retry_via 'nak': each NAK carries the delay Symfony's retry strategy computed. Set the delay in the retry strategy (delay, multiplier, max_delay) instead.");

        $builder->build(self::VALID_DSN . '?retry_via=nak&nak_delay=0.5', []);
    }

    public function testBuildRefusesBackoffWithNakRetries(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The backoff option cannot be combined with retry_via 'nak': NATS would lengthen each NAK retry by the difference between the backoff's current and first step and would replace ack_wait with the first step, so the retries would not wait the delays Symfony's retry strategy computed.");

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['retry_via' => 'nak', 'backoff' => [1, 2], 'max_deliver' => 5]);
    }

    /**
     * Without retry_via, or with 'copy', nak_delay and backoff are accepted as before: refusing them there would break
     * configurations that work today.
     */
    public function testRetryViaCopyStillAcceptsNakDelayAndBackoff(): void
    {
        $builder = new NatsTransportConfigurationBuilder();
        $options = ['nak_delay' => 5, 'backoff' => [1, 2], 'max_deliver' => 5];

        self::assertSame(RetryVia::COPY, $builder->build(self::VALID_DSN, $options)->retryVia());
        self::assertSame([1000, 2000], $builder->build(self::VALID_DSN, $options + ['retry_via' => 'copy'])->backoffMs());
    }

    /**
     * jetstream_domain and jetstream_api_prefix (#173), from the options and from the DSN query, trimmed, and null
     * without them. A prefix may end with the dot the client otherwise adds.
     */
    public function testBuildAcceptsAJetStreamDomainOrApiPrefixFromTheOptionsAndTheDsnQuery(): void
    {
        $builder = new NatsTransportConfigurationBuilder();
        $domainFromTheOptions = $builder->build(self::VALID_DSN, ['jetstream_domain' => ' hub ']);
        $domainFromTheQuery = $builder->build('nats://localhost:4222/test-stream/test-topic?jetstream_domain=hub');
        $prefixFromTheOptions = $builder->build(self::VALID_DSN, ['jetstream_api_prefix' => 'JS.from-a.API']);
        $prefixFromTheQuery = $builder->build('nats://localhost:4222/test-stream/test-topic?jetstream_api_prefix=JS.from-a.API.');
        $neither = $builder->build(self::VALID_DSN);

        self::assertSame(['hub', null], [$domainFromTheOptions->jetStreamDomain(), $domainFromTheOptions->jetStreamApiPrefix()]);
        self::assertSame(['hub', null], [$domainFromTheQuery->jetStreamDomain(), $domainFromTheQuery->jetStreamApiPrefix()]);
        self::assertSame([null, 'JS.from-a.API'], [$prefixFromTheOptions->jetStreamDomain(), $prefixFromTheOptions->jetStreamApiPrefix()]);
        self::assertSame([null, 'JS.from-a.API.'], [$prefixFromTheQuery->jetStreamDomain(), $prefixFromTheQuery->jetStreamApiPrefix()]);
        self::assertSame([null, null], [$neither->jetStreamDomain(), $neither->jetStreamApiPrefix()]);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function jetStreamDomainsAndApiPrefixesTheBuilderRefuses(): iterable
    {
        $dsn = 'nats://localhost:4222/test-stream/test-topic';
        $notAString = 'The %s option must be a non-empty string.';
        $domain = "Invalid jetstream_domain option '%s'. A JetStream domain is a single subject token, without whitespace, control characters, \".\", \"*\" or \">\".";
        $prefix = "Invalid jetstream_api_prefix option '%s'. A JetStream API prefix is a subject of non-empty tokens, without whitespace, control characters, \"*\" or \">\".";

        yield 'both' => [$dsn, ['jetstream_domain' => 'hub', 'jetstream_api_prefix' => 'JS.from-a.API'], 'The jetstream_domain and jetstream_api_prefix options cannot be combined: a JetStream domain stands for the API prefix $JS.<domain>.API. Set the one the server needs.'];
        yield 'both, one of them from the DSN query' => [$dsn . '?jetstream_domain=hub', ['jetstream_api_prefix' => 'JS.from-a.API'], 'The jetstream_domain and jetstream_api_prefix options cannot be combined: a JetStream domain stands for the API prefix $JS.<domain>.API. Set the one the server needs.'];
        yield 'an empty domain' => [$dsn, ['jetstream_domain' => ''], sprintf($notAString, 'jetstream_domain')];
        yield 'an empty domain in the DSN query' => [$dsn . '?jetstream_domain=', [], sprintf($notAString, 'jetstream_domain')];
        yield 'a blank domain' => [$dsn, ['jetstream_domain' => '  '], sprintf($notAString, 'jetstream_domain')];
        yield 'a domain that is not a string' => [$dsn, ['jetstream_domain' => true], sprintf($notAString, 'jetstream_domain')];
        yield 'a domain with a dot' => [$dsn, ['jetstream_domain' => 'a.b'], sprintf($domain, 'a.b')];
        yield 'a domain with a *' => [$dsn, ['jetstream_domain' => 'a*'], sprintf($domain, 'a*')];
        yield 'a domain with a >' => [$dsn, ['jetstream_domain' => 'a>'], sprintf($domain, 'a>')];
        yield 'a domain with a space' => [$dsn, ['jetstream_domain' => 'h ub'], sprintf($domain, 'h ub')];
        yield 'a domain with a dot in the DSN query' => [$dsn . '?jetstream_domain=a.b', [], sprintf($domain, 'a.b')];
        yield 'an empty API prefix' => [$dsn, ['jetstream_api_prefix' => ''], sprintf($notAString, 'jetstream_api_prefix')];
        yield 'a blank API prefix' => [$dsn, ['jetstream_api_prefix' => ' '], sprintf($notAString, 'jetstream_api_prefix')];
        yield 'an API prefix with an empty token' => [$dsn, ['jetstream_api_prefix' => 'a..b'], sprintf($prefix, 'a..b')];
        yield 'an API prefix with a leading dot' => [$dsn, ['jetstream_api_prefix' => '.a'], sprintf($prefix, '.a')];
        yield 'an API prefix with a wildcard' => [$dsn, ['jetstream_api_prefix' => 'a.*'], sprintf($prefix, 'a.*')];
        yield 'an API prefix with an empty token in the DSN query' => [$dsn . '?jetstream_api_prefix=a..b', [], sprintf($prefix, 'a..b')];
    }

    /**
     * The builder refuses what the client would refuse when the transport connects (`JetStreamApi::resolvePrefix()`),
     * in its own words, which name the option, and with no exception of the client's chained.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('jetStreamDomainsAndApiPrefixesTheBuilderRefuses')]
    public function testBuildRefusesAJetStreamDomainOrApiPrefixTheClientWouldRefuse(string $dsn, array $options, string $message): void
    {
        try {
            (new NatsTransportConfigurationBuilder())->build($dsn, $options);
            self::fail('The builder accepted it.');
        } catch (InvalidArgumentException $refused) {
            self::assertSame($message, $refused->getMessage());
            self::assertNull($refused->getPrevious());
        }
    }

    /**
     * stream_metadata takes a map, from the transport's options or as stream_metadata[name]=value in the DSN,
     * and stores it with every name trimmed and every value a string. Unset, it is null.
     *
     * @param array<string, mixed>       $options
     * @param array<string, string>|null $expected
     */
    #[DataProvider('streamMetadataProvider')]
    public function testBuildAcceptsStreamMetadata(string $dsn, array $options, ?array $expected): void
    {
        self::assertSame($expected, (new NatsTransportConfigurationBuilder())->build($dsn, $options)->streamMetadata());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, string>|null}>
     */
    public static function streamMetadataProvider(): iterable
    {
        yield 'unset' => [self::VALID_DSN, [], null];
        yield 'a map in the options' => [self::VALID_DSN, ['stream_metadata' => ['group' => 'odds-papi', 'team' => 'core']], ['group' => 'odds-papi', 'team' => 'core']];
        yield 'in the DSN' => [self::VALID_DSN . '?stream_metadata[group]=odds-papi&stream_metadata[team]=core', [], ['group' => 'odds-papi', 'team' => 'core']];
        yield 'the options win over the DSN, as a whole' => [self::VALID_DSN . '?stream_metadata[group]=odds-papi', ['stream_metadata' => ['team' => 'core']], ['team' => 'core']];
        yield 'an integer value' => [self::VALID_DSN, ['stream_metadata' => ['shard' => 7]], ['shard' => '7']];
        yield 'an empty value' => [self::VALID_DSN, ['stream_metadata' => ['note' => '']], ['note' => '']];
        yield 'a name with space around it' => [self::VALID_DSN, ['stream_metadata' => [' group ' => 'odds']], ['group' => 'odds']];
        yield 'names that are decimal integers, with a name next to them' => [self::VALID_DSN, ['stream_metadata' => [7 => 'a', 'group' => 'b']], ['7' => 'a', 'group' => 'b']];
        yield 'a name that is a decimal integer other than 0, in the DSN' => [self::VALID_DSN . '?stream_metadata[7]=a', [], ['7' => 'a']];
        yield 'the names 0 and 1 next to another name' => [self::VALID_DSN, ['stream_metadata' => [0 => 'a', 1 => 'b', 'group' => 'x']], ['0' => 'a', '1' => 'b', 'group' => 'x']];
        yield 'the names 1 and 0, not in that order' => [self::VALID_DSN, ['stream_metadata' => [1 => 'a', 0 => 'b']], ['1' => 'a', '0' => 'b']];
        yield 'names that only start like the reserved prefix' => [self::VALID_DSN, ['stream_metadata' => ['_nats' => 'a', '_natsx' => 'b', 'x._nats.' => 'c']], ['_nats' => 'a', '_natsx' => 'b', 'x._nats.' => 'c']];
        yield 'exactly the 128 KiB the server allows' => [self::VALID_DSN, ['stream_metadata' => ['k' => str_repeat('v', 131071)]], ['k' => str_repeat('v', 131071)]];
    }

    /** The builder's refusal of a stream_metadata that is no non-empty map of non-empty names, in full. */
    private const INVALID_STREAM_METADATA_MESSAGE = 'The stream_metadata option must be a non-empty map of non-empty names to strings, or to null for an entry to remove, as stream_metadata[name]=value in a DSN. A map whose names are exactly 0, 1, ... in that order is refused too: PHP cannot tell it from a list.';

    /**
     * Anything that is not a non-empty map of non-empty names to strings or integers, or to null, is refused, so
     * that no entry is quietly left out of the stream or left on it.
     */
    #[DataProvider('invalidStreamMetadataProvider')]
    public function testBuildWithInvalidStreamMetadataThrowsException(mixed $metadata): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::INVALID_STREAM_METADATA_MESSAGE);

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_metadata' => $metadata]);
    }

    /**
     * PHP holds a map whose names are exactly 0, 1, ... in that order as a list, and cannot tell the two apart, so
     * such a map is refused as a list is, from the options and from the DSN, and the message says so. Other names
     * that are decimal integers pass ({@see streamMetadataProvider()}).
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('streamMetadataWhoseNamesAreZeroOneInOrder')]
    public function testBuildRefusesStreamMetadataWhoseNamesAreExactlyZeroOneInOrder(string $dsn, array $options): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::INVALID_STREAM_METADATA_MESSAGE);

        (new NatsTransportConfigurationBuilder())->build($dsn, $options);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function streamMetadataWhoseNamesAreZeroOneInOrder(): iterable
    {
        yield 'the name 0 to remove' => [self::VALID_DSN, ['stream_metadata' => [0 => null]]];
        yield 'the names 0 and 1 to set' => [self::VALID_DSN, ['stream_metadata' => [0 => 'a', 1 => 'b']]];
        yield 'stream_metadata[0]=a in the DSN' => [self::VALID_DSN . '?stream_metadata[0]=a', []];
        yield 'stream_metadata[0] and [1] in the DSN' => [self::VALID_DSN . '?stream_metadata[0]=a&stream_metadata[1]=b', []];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidStreamMetadataProvider(): iterable
    {
        yield 'an empty map' => [[]];
        yield 'a string' => ['group:odds'];
        yield 'an integer' => [7];
        yield 'true' => [true];
        yield 'a list' => [['odds', 'core']];
        yield 'a list of one' => [['odds']];
        yield 'an empty name' => [['' => 'odds']];
        yield 'a blank name next to a good one' => [['  ' => 'x', 'group' => 'odds']];
        yield 'a value that is a list' => [['group' => ['odds']]];
        yield 'a value that is true' => [['group' => true]];
        yield 'a value that is a float' => [['group' => 1.5]];
        yield 'two names that trim to the same one' => [['group' => 'a', ' group' => 'b']];
        yield 'a name that is set and removed' => [['group' => 'a', ' group' => null]];
        yield 'a name that is removed twice' => [['group' => null, ' group' => null]];
        yield 'a blank name to remove' => [['  ' => null]];
        yield 'a blank name to remove next to a good entry' => [['' => null, 'group' => 'odds']];
    }

    /**
     * A name starting with _nats. is the server's own, which writes its version and API level there.
     */
    #[DataProvider('reservedMetadataNames')]
    public function testBuildRefusesAStreamMetadataNameNatsKeepsForItself(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('The stream_metadata option cannot set "%s": NATS keeps the names starting with "_nats." for itself.', $name));

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_metadata' => ['group' => 'odds', $name => 'x']]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedMetadataNames(): iterable
    {
        yield 'the server version' => ['_nats.ver'];
        yield 'one the server does not write today' => ['_nats.owner'];
        yield 'the prefix alone' => ['_nats.'];
    }

    /**
     * One byte over the 128 KiB is refused, and an entry to remove next to it takes nothing off the count.
     *
     * @param array<string, string|null> $metadata
     */
    #[DataProvider('oversizedStreamMetadata')]
    public function testBuildRefusesStreamMetadataLargerThanTheServerAllows(array $metadata): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_metadata option must not exceed 131072 bytes, its names and values together (got 131073): NATS rejects a larger map.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_metadata' => $metadata]);
    }

    /**
     * @return iterable<string, array{array<string, string|null>}>
     */
    public static function oversizedStreamMetadata(): iterable
    {
        yield 'entries to set' => [['ab' => str_repeat('v', 131070), 'c' => '']];
        yield 'with an entry to remove' => [['ab' => str_repeat('v', 131070), 'c' => '', 'team' => null]];
    }

    /**
     * An entry whose value is null names an entry to remove: it is not among the entries to set, and its name is
     * trimmed as theirs are. A DSN has no null: stream_metadata[name]= is the empty string, a value to set.
     *
     * @param array<string, mixed>       $options
     * @param array<string, string>|null $set
     * @param list<string>               $removed
     */
    #[DataProvider('streamMetadataRemovalsProvider')]
    public function testBuildAcceptsStreamMetadataEntriesToRemove(string $dsn, array $options, ?array $set, array $removed): void
    {
        $configuration = (new NatsTransportConfigurationBuilder())->build($dsn, $options);

        self::assertSame($set, $configuration->streamMetadata());
        self::assertSame($removed, $configuration->streamMetadataRemovals());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, string>|null, list<string>}>
     */
    public static function streamMetadataRemovalsProvider(): iterable
    {
        yield 'unset' => [self::VALID_DSN, [], null, []];
        yield 'entries to set only' => [self::VALID_DSN, ['stream_metadata' => ['group' => 'odds']], ['group' => 'odds'], []];
        yield 'one to set and one to remove' => [self::VALID_DSN, ['stream_metadata' => ['team' => null, 'group' => 'odds']], ['group' => 'odds'], ['team']];
        yield 'entries to remove only' => [self::VALID_DSN, ['stream_metadata' => ['team' => null, 'owner' => null]], null, ['team', 'owner']];
        yield 'a name to remove with space around it' => [self::VALID_DSN, ['stream_metadata' => [' team ' => null]], null, ['team']];
        yield 'a name to remove that is a decimal integer' => [self::VALID_DSN, ['stream_metadata' => [7 => null, 'group' => 'odds']], ['group' => 'odds'], ['7']];
        yield 'the name 1 alone to remove' => [self::VALID_DSN, ['stream_metadata' => [1 => null]], null, ['1']];
        yield 'an empty value in the DSN is a value, not a removal' => [self::VALID_DSN . '?stream_metadata[team]=', [], ['team' => ''], []];
        yield 'entries to remove take none of the 128 KiB' => [
            self::VALID_DSN,
            ['stream_metadata' => ['k' => str_repeat('v', 131071), 'a-name-to-remove' => null]],
            ['k' => str_repeat('v', 131071)],
            ['a-name-to-remove'],
        ];
    }

    /**
     * The server's own entries cannot be removed either.
     */
    public function testBuildRefusesToRemoveAStreamMetadataNameNatsKeepsForItself(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The stream_metadata option cannot remove "_nats.ver": NATS keeps the names starting with "_nats." for itself.');

        (new NatsTransportConfigurationBuilder())->build(self::VALID_DSN, ['stream_metadata' => ['group' => 'odds', '_nats.ver' => null]]);
    }
}
