<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit;

use IDCT\NATS\Connection\NatsOptions;
use IDCT\NATS\Core\NatsClient;
use IDCT\NATS\Exception\NatsException;
use IDCT\NatsMessenger\Options\NatsTransportConfigurationBuilder;
use IDCT\NatsMessenger\Tests\Support\RecordingNonceSigner;
use IDCT\NatsMessenger\Tests\Support\SubscriptionLimitNatsServer;
use IDCT\NatsMessenger\Tests\Support\TestCredsFiles;
use IDCT\NatsMessenger\Tests\Support\TestNkeys;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Whatever credentials a transport is given, either it refuses them when it is built, or the real client takes them and
 * writes a CONNECT that carries them.
 *
 * jwt and nkey shipped in 4.0.0 unable to log in, and nothing noticed for seven months. The unit tests stopped at the values
 * reaching NatsOptions, the client's own tests pass a signer of their own, and the rule linking the two, that jwt and nkey
 * need a signer, is checked only when the client writes the CONNECT. These tests run on every `composer test`, need no
 * Docker, and cross that boundary with the real client over the scripted server. They cannot show that a server accepts a
 * login: that is what the functional suite and the examples are for.
 */
#[RequiresPhpExtension('sodium')]
final class LoginCombinationsTest extends TestCase
{
    private const NONCE = 'a-nonce-from-the-server';
    private const JWT = 'a.user.jwt';
    private const TOKEN = 'a-token';
    private const USERNAME = 'admin';
    private const PASSWORD = 'a-password';
    private const SIGNER = 'app.nonce_signer';

    /** The user of the .creds file, whose key is not the one of the nkey_seed option. */
    private const CREDS_FILE_USER = 'creds-file-user';

    /**
     * Every combination of the seven ways to give credentials, the 128 of them, with what should become of it. The signer
     * is a service nonce_signer names, which signs with the seed's user, as a signer that keeps the seed elsewhere does.
     *
     * @return iterable<string, array{bool, bool, bool, bool, bool, bool, bool}>
     */
    public static function everyCombination(): iterable
    {
        foreach ([false, true] as $userInTheDsn) {
            foreach ([false, true] as $token) {
                foreach ([false, true] as $jwt) {
                    foreach ([false, true] as $nkey) {
                        foreach ([false, true] as $seed) {
                            foreach ([false, true] as $signer) {
                                foreach ([false, true] as $credsFile) {
                                    $names = array_keys(array_filter(['user in the DSN' => $userInTheDsn, 'token' => $token, 'jwt' => $jwt, 'nkey' => $nkey, 'seed' => $seed, 'signer' => $signer, 'creds_file' => $credsFile]));

                                    yield $names === [] ? 'no credentials' : implode(', ', $names) => [$userInTheDsn, $token, $jwt, $nkey, $seed, $signer, $credsFile];
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * The .creds file is written for each test, of a user of its own, so that its JWT and key cannot be mistaken for
     * the jwt and nkey_seed options or the signer's user.
     */
    #[DataProvider('everyCombination')]
    public function testCredentialsAreRefusedWhenBuiltOrReachTheServerInTheConnect(bool $userInTheDsn, bool $token, bool $jwt, bool $nkey, bool $seed, bool $signer, bool $credsFile): void
    {
        $files = new TestCredsFiles();
        try {
            $this->assertRefusedWhenBuiltOrSentInTheConnect($userInTheDsn, $token, $jwt, $nkey, $seed, $signer, $credsFile ? $files->write('user.creds', self::CREDS_FILE_USER) : null);
        } finally {
            $files->remove();
        }
    }

    private function assertRefusedWhenBuiltOrSentInTheConnect(bool $userInTheDsn, bool $token, bool $jwt, bool $nkey, bool $seed, bool $signer, ?string $credsFile): void
    {
        $dsn = sprintf('nats://%slocalhost:4222/test-stream/test-topic', $userInTheDsn ? self::USERNAME . ':' . self::PASSWORD . '@' : '');
        $options = array_filter([
            'token' => $token ? self::TOKEN : null,
            'jwt' => $jwt ? self::JWT : null,
            'nkey' => $nkey ? TestNkeys::publicKey() : null,
            'nkey_seed' => $seed ? TestNkeys::seed() : null,
            'nonce_signer' => $signer ? self::SIGNER : null,
            'creds_file' => $credsFile,
        ]);
        $service = new RecordingNonceSigner();
        $nonceSigners = new ServiceLocator([self::SIGNER => static fn (): RecordingNonceSigner => $service]);

        $signs = $seed || $signer;
        $refused = $credsFile !== null
            ? $userInTheDsn || $token || $jwt || $nkey || $seed || $signer
            : ($seed && $signer)
                || ($signs && ($userInTheDsn || $token))
                || (!$signs && ($jwt || $nkey))
                || ($signer && !$jwt && !$nkey);
        if ($refused) {
            try {
                (new NatsTransportConfigurationBuilder())->build($dsn, $options, null, $nonceSigners);
                self::fail('The credentials were accepted when the transport was built.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $service->nonces, 'The signer signed before a connection.');
            }

            return;
        }

        $connect = $this->connectThatTheClientWrites($dsn, $options, $nonceSigners);

        self::assertSame($userInTheDsn ? self::USERNAME : null, $connect['user'] ?? null);
        self::assertSame($userInTheDsn ? self::PASSWORD : null, $connect['pass'] ?? null);
        self::assertSame($token ? self::TOKEN : null, $connect['auth_token'] ?? null);
        self::assertSame($credsFile !== null ? TestCredsFiles::jwt(self::CREDS_FILE_USER) : ($jwt ? self::JWT : null), $connect['jwt'] ?? null);
        // Derived from a seed; as configured next to a signer, which cannot tell its key.
        self::assertSame($seed || ($signer && $nkey) ? TestNkeys::publicKey() : null, $connect['nkey'] ?? null);
        self::assertSame($signer ? [self::NONCE] : [], $service->nonces);

        if (!$signs && $credsFile === null) {
            self::assertArrayNotHasKey('sig', $connect);

            return;
        }

        self::assertIsString($connect['sig'] ?? null);
        self::assertTrue(
            sodium_crypto_sign_verify_detached(
                sodium_base642bin($connect['sig'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
                self::NONCE,
                TestNkeys::rawPublicKey($credsFile !== null ? self::CREDS_FILE_USER : 'test-user'),
            ),
            'The signature in the CONNECT does not verify against the public key of the signer\'s user.',
        );
    }

    /**
     * The same user and password as options, which nothing else takes through the client: the scenarios put them in the
     * DSN.
     */
    public function testAUsernameAndPasswordAsOptionsReachTheServerInTheConnect(): void
    {
        $connect = $this->connectThatTheClientWrites(
            'nats://localhost:4222/test-stream/test-topic',
            ['username' => self::USERNAME, 'password' => self::PASSWORD],
        );

        self::assertSame(self::USERNAME, $connect['user'] ?? null);
        self::assertSame(self::PASSWORD, $connect['pass'] ?? null);
    }

    /**
     * A server that sends no nonce, such as a password, token or open one, leaves nothing to sign. The README tells a reader
     * to expect this message, and it depends on the server, so it cannot be refused when the transport is built.
     */
    public function testASeedOnAServerThatSendsNoNonceCannotLogIn(): void
    {
        $server = new SubscriptionLimitNatsServer('test-stream', 'test-topic', 'client');

        $this->expectException(NatsException::class);
        $this->expectExceptionMessage('NKey authentication requires server nonce from INFO');

        $this->clientFor('nats://localhost:4222/test-stream/test-topic', ['nkey_seed' => TestNkeys::seed()], $server)->connect()->await();
    }

    /**
     * The same holds for a signer nonce_signer names, which the client never asks then.
     */
    public function testANonceSignerOnAServerThatSendsNoNonceCannotLogIn(): void
    {
        $server = new SubscriptionLimitNatsServer('test-stream', 'test-topic', 'client');
        $service = new RecordingNonceSigner();

        try {
            $this->clientFor(
                'nats://localhost:4222/test-stream/test-topic',
                ['nonce_signer' => self::SIGNER, 'nkey' => TestNkeys::publicKey()],
                $server,
                new ServiceLocator([self::SIGNER => static fn (): RecordingNonceSigner => $service]),
            )->connect()->await();
            self::fail('The client logged in without a nonce to sign.');
        } catch (NatsException $refused) {
            self::assertStringContainsString('NKey authentication requires server nonce from INFO', $refused->getMessage());
        }

        self::assertSame([], $service->nonces);
    }

    /**
     * @param array<string, string> $options
     *
     * @return array<string, mixed>
     */
    private function connectThatTheClientWrites(string $dsn, array $options, ?ContainerInterface $nonceSigners = null): array
    {
        $server = new SubscriptionLimitNatsServer('test-stream', 'test-topic', 'client');
        $server->nonce = self::NONCE;

        $client = $this->clientFor($dsn, $options, $server, $nonceSigners);
        $client->connect()->await();
        $client->disconnect()->await();

        self::assertCount(1, $server->connects());

        return $server->connects()[0];
    }

    /**
     * The real client, with the options the builder made, on the scripted server.
     *
     * @param array<string, string> $options
     */
    private function clientFor(string $dsn, array $options, SubscriptionLimitNatsServer $server, ?ContainerInterface $nonceSigners = null): NatsClient
    {
        $built = (new NatsTransportConfigurationBuilder())->build($dsn, $options, null, $nonceSigners)->client;
        $connection = (new \ReflectionProperty($built, 'connection'))->getValue($built);
        self::assertIsObject($connection);
        $natsOptions = (new \ReflectionProperty($connection, 'options'))->getValue($connection);
        self::assertInstanceOf(NatsOptions::class, $natsOptions);
        // A login the server refuses has to fail at the first dial: with the client's reconnect on, the test would
        // wait out every attempt, over 40 seconds, before it failed.
        self::assertFalse($natsOptions->reconnectEnabled, 'The builder turns the client reconnect off by default.');

        return new NatsClient($natsOptions, $server);
    }
}
