<?php

declare(strict_types=1);

namespace IDCT\NatsMessenger\Tests\Unit;

use IDCT\NatsMessenger\EventListener\AddUnrecoverableFailureStampListener;
use IDCT\NatsMessenger\IDCTNatsMessengerBundle;
use IDCT\NatsMessenger\NatsTransport;
use Psr\Log\LoggerInterface;
use IDCT\NatsMessenger\Tests\Support\RecordingLogger;
use IDCT\NatsMessenger\Options\NatsTransportConfiguration;
use IDCT\NatsMessenger\Options\CredentialsFile;
use IDCT\NatsMessenger\Options\NatsTransportConfigurationBuilder;
use IDCT\NATS\Auth\NkeySeedSigner;
use IDCT\NATS\Auth\NonceSignerInterface;
use IDCT\NATS\Connection\NatsOptions;
use IDCT\NatsMessenger\NatsTransportFactory;
use IDCT\NatsMessenger\Serializer\IgbinarySerializer;
use IDCT\NatsMessenger\Tests\Support\MessengerTestKernel;
use IDCT\NatsMessenger\Tests\Support\NonceSignerAutoconfiguringBundle;
use IDCT\NatsMessenger\Tests\Support\RecordingNonceSigner;
use IDCT\NatsMessenger\Tests\Support\SignedMessage;
use IDCT\NatsMessenger\Tests\Support\TestCredsFiles;
use IDCT\NatsMessenger\Tests\Support\TestNkeys;
use IDCT\NatsMessenger\Tests\Support\TransportFactoryUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionObject;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;

/**
 * The bundle's services as Symfony compiles them into an application. Each test boots a kernel with
 * FrameworkBundle and Messenger and takes the transports from its container, so it sees what loading the
 * bundle's extension alone does not: the tags autoconfiguration adds, the factory Messenger picks for a DSN,
 * and the decorators it puts around a transport's serializer.
 */
final class IDCTNatsMessengerBundleTest extends TestCase
{
    private const README = __DIR__ . '/../../README.md';

    private const COMPOSER_JSON = __DIR__ . '/../../composer.json';

    private const NATS_DSN = 'nats-jetstream://localhost:4222/stream/topic';

    /** The environment variable the tests of the README's nkey_seed forms set. */
    private const SEED_VARIABLE = 'NATS_MESSENGER_TEST_NKEY_SEED';

    /** The environment variable the test of the README's jwt form sets. */
    private const JWT_VARIABLE = 'NATS_MESSENGER_TEST_USER_JWT';

    /** The environment variable the test of the README's creds_file form sets. */
    private const CREDS_FILE_VARIABLE = 'NATS_MESSENGER_TEST_CREDS_FILE';

    /** The environment variable the test of a nonce_signer read from the environment sets. */
    private const NONCE_SIGNER_VARIABLE = 'NATS_MESSENGER_TEST_NONCE_SIGNER';

    /** Makes SignedMessage a message type Messenger signs, as `sign: true` on a handler does. */
    private const SIGNED_MESSAGE_HANDLER = <<<'YAML'
        services:
            IDCT\NatsMessenger\Tests\Support\SignedMessageHandler:
                tags:
                    - { name: messenger.message_handler, handles: IDCT\NatsMessenger\Tests\Support\SignedMessage, sign: true }
        YAML;

    /** The factory entry applications needed in services.yaml before the bundle. */
    private const FACTORY_ENTRY_BEFORE_THE_BUNDLE = <<<'YAML'
        services:
            IDCT\NatsMessenger\NatsTransportFactory:
                tags: [messenger.transport_factory]
        YAML;

    /**
     * Everything applications put in services.yaml before the bundle: the factory with its tag, and the
     * serializer under its class name and under the `igbinary_serializer` id earlier READMEs suggested.
     */
    private const SERVICE_ENTRIES_BEFORE_THE_BUNDLE = <<<'YAML'
        services:
            IDCT\NatsMessenger\NatsTransportFactory:
                tags: [messenger.transport_factory]
            IDCT\NatsMessenger\Serializer\IgbinarySerializer: ~
            igbinary_serializer:
                class: IDCT\NatsMessenger\Serializer\IgbinarySerializer
        YAML;

    private const TRANSPORT_FACTORY_USER = <<<'YAML'
        services:
            IDCT\NatsMessenger\Tests\Support\TransportFactoryUser:
                autowire: true
                public: true
        YAML;

    /** @var list<MessengerTestKernel> */
    private array $kernels = [];

    protected function tearDown(): void
    {
        foreach ($this->kernels as $kernel) {
            $kernel->remove();
        }
        $this->kernels = [];
    }

    #[Test]
    public function transportFactoryIsRegisteredAndTaggedForMessengerDiscovery(): void
    {
        $kernel = $this->kernel([new IDCTNatsMessengerBundle()], ['transports' => ['nats' => self::NATS_DSN]]);

        $this->assertInstanceOf(NatsTransport::class, $kernel->testContainer()->get('messenger.transport.nats'));
    }

    /**
     * Autoconfiguration tags a transport factory only when the application defines it as a service; nothing
     * registers one from vendor/ on its own. This is what the bundle is for.
     */
    #[Test]
    public function withoutTheBundleNoTransportFactorySupportsANatsDsn(): void
    {
        $kernel = $this->kernel([], ['transports' => ['nats' => self::NATS_DSN]]);

        $this->expectException(InvalidArgumentException::class);
        // Symfony Messenger 7.4.23 and 8.1.11 stopped naming the DSN in this message: it reads "No transport supports
        // the given Messenger DSN." there and "No transport supports Messenger DSN "..."." before. Only the start
        // holds on every release this package allows.
        $this->expectExceptionMessage('No transport supports');

        $kernel->testContainer()->get('messenger.transport.nats');
    }

    #[Test]
    public function theReadmesIgbinaryExampleGivesTheTransportTheIgbinarySerializer(): void
    {
        $kernel = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            [],
            [self::readmeYamlBlockAfter('#### Using IgbinarySerializer (recommended)')],
        );

        $chain = self::serializerChain($kernel->testContainer()->get('messenger.transport.nats_transport'));

        $this->assertSame(IgbinarySerializer::class, end($chain));
    }

    /**
     * Without the bundle (no Flex, or an application that lists its bundles itself and leaves it out), the
     * README's services.yaml snippets for that case and its igbinary example must give a working transport.
     */
    #[Test]
    public function theReadmesSetupWithoutTheBundleGivesAWorkingTransport(): void
    {
        $files = self::readmeYamlBlocksStartingWith('# config/services.yaml (only without the bundle)');
        $files[] = self::readmeYamlBlockAfter('#### Using IgbinarySerializer (recommended)');

        $chain = self::serializerChain($this->kernel([], [], $files)->testContainer()->get('messenger.transport.nats_transport'));

        $this->assertSame(IgbinarySerializer::class, end($chain));
    }

    /**
     * Code that autowires or decorates the factory asks for it by its class, the id applications gave it before
     * the bundle.
     */
    #[Test]
    public function anApplicationServiceCanAutowireTheTransportFactory(): void
    {
        $container = $this->kernel([new IDCTNatsMessengerBundle()], [], [self::TRANSPORT_FACTORY_USER])->testContainer();

        $user = $container->get(TransportFactoryUser::class);
        $this->assertInstanceOf(TransportFactoryUser::class, $user);
        $this->assertInstanceOf(NatsTransportFactory::class, $user->factory);
    }

    /**
     * An application that keeps the factory entry it needed before the bundle replaces the bundle's factory
     * with it, rather than giving Messenger a second NATS factory that it never uses.
     */
    #[Test]
    public function anApplicationsOwnFactoryEntryReplacesTheBundlesFactory(): void
    {
        $container = $this
            ->kernel([new IDCTNatsMessengerBundle()], ['transports' => ['nats' => self::NATS_DSN]], [self::FACTORY_ENTRY_BEFORE_THE_BUNDLE])
            ->testContainer();

        $factories = $container->getParameter(MessengerTestKernel::TRANSPORT_FACTORIES);
        $this->assertIsArray($factories);
        $this->assertSame(
            [NatsTransportFactory::class => NatsTransportFactory::class],
            array_filter($factories, static fn (mixed $class): bool => $class === NatsTransportFactory::class),
        );
        $this->assertInstanceOf(NatsTransport::class, $container->get('messenger.transport.nats'));
    }

    /**
     * An application keeps its services.yaml entries when it upgrades, and Flex adds the bundle next to them, so
     * they must keep working there, and without the bundle too: each transport gets a NatsTransport with the
     * igbinary serializer, wrapped for signing no more than once.
     *
     * @param list<BundleInterface> $bundles
     */
    #[Test]
    #[DataProvider('withAndWithoutTheBundle')]
    public function theServiceEntriesUsedBeforeTheBundleKeepWorking(array $bundles): void
    {
        $transports = [
            'by_class_name' => ['dsn' => self::NATS_DSN . '_by_class_name', 'serializer' => IgbinarySerializer::class],
            'by_old_id' => ['dsn' => self::NATS_DSN . '_by_old_id', 'serializer' => 'igbinary_serializer'],
        ];
        $container = $this
            ->kernel($bundles, ['transports' => $transports], [self::SERVICE_ENTRIES_BEFORE_THE_BUNDLE])
            ->testContainer();

        foreach (array_keys($transports) as $name) {
            $chain = self::serializerChain($container->get('messenger.transport.' . $name));
            $this->assertSame(IgbinarySerializer::class, end($chain), $name);
            $this->assertLessThanOrEqual(1, count(array_keys($chain, SigningSerializer::class, true)), $name);
        }
    }

    /** @return iterable<string, array{list<BundleInterface>}> */
    public static function withAndWithoutTheBundle(): iterable
    {
        yield 'next to the bundle' => [[new IDCTNatsMessengerBundle()]];
        yield 'without the bundle' => [[]];
    }

    /**
     * Symfony 7.4 and later wrap the serializer a transport names in a SigningSerializer, one for each service id
     * they find in the transports' configuration, compared as strings. Two ids for one serializer, an alias and
     * the service it points to, give the transport that names the alias two of them: the outer one checks the
     * signature and removes it, and the inner one then refuses a message that must be signed and has no
     * signature, so the transport can never decode such a message. Each id the bundle gives the serializer must
     * leave its transport with one SigningSerializer.
     */
    #[Test]
    #[RequiresMethod(SigningSerializer::class, 'decode')]
    public function aSignedMessageSurvivesTheSerializerUnderEveryIdTheBundleGivesIt(): void
    {
        if (!extension_loaded('igbinary')) {
            $this->markTestSkipped('The igbinary extension is not available.');
        }

        $transports = [];
        foreach (self::idsOfTheBundlesSerializer() as $index => $id) {
            $transports['nats_' . $index] = ['dsn' => self::NATS_DSN . $index, 'serializer' => $id];
        }
        $container = $this
            ->kernel([new IDCTNatsMessengerBundle()], ['transports' => $transports], [self::SIGNED_MESSAGE_HANDLER])
            ->testContainer();

        foreach ($transports as $name => $transport) {
            $transportService = $container->get('messenger.transport.' . $name);
            $this->assertSame(
                [SigningSerializer::class, IgbinarySerializer::class],
                self::serializerChain($transportService),
                sprintf('The transport naming "%s" holds the serializer once wrapped for signing.', $transport['serializer']),
            );

            $serializer = self::serializerOf($transportService);
            $decoded = $serializer->decode($serializer->encode(new Envelope(new SignedMessage('hello'))));
            $this->assertEquals(new SignedMessage('hello'), $decoded->getMessage());
        }
    }

    /**
     * Flex enables a bundle that has no recipe by guessing its class from the package's PSR-4 prefixes and
     * looking in the class's file for the name of Symfony's bundle base class (symfony/flex,
     * SymfonyBundle::getClassNames()). For `IDCT\NatsMessenger\` it tries `NatsMessengerBundle` and
     * `IDCTNatsMessengerBundle` in `src/`. Renaming or moving the bundle class, or naming its base class
     * another way, would make Flex install the package without enabling it, and every NATS DSN would fail
     * with "No transport supports the given Messenger DSN" while the rest of this suite stays green.
     */
    #[Test]
    public function flexFindsTheBundleTheWayItGuessesBundleClasses(): void
    {
        $composer = json_decode((string) file_get_contents(self::COMPOSER_JSON), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($composer);

        $found = [];
        foreach ($composer['autoload']['psr-4'] as $prefix => $path) {
            foreach (self::flexBundleClassGuesses($prefix) as $class) {
                $file = dirname(self::COMPOSER_JSON) . '/' . trim($path, '/') . '/' . substr($class, strrpos($class, '\\') + 1) . '.php';
                $contents = is_file($file) ? (string) file_get_contents($file) : '';
                if (str_contains($contents, 'Symfony\Component\HttpKernel\Bundle\Bundle')
                    || str_contains($contents, 'Symfony\Component\HttpKernel\Bundle\AbstractBundle')) {
                    $found[] = $class;
                }
            }
        }

        $this->assertSame([IDCTNatsMessengerBundle::class], $found);
    }

    /**
     * The bundle hands the application's `logger` service to the factory, which hands it to the NATS client of every
     * transport, so the client's lifecycle and errors (a reconnect that gave up and discarded buffered
     * acknowledgements among them) reach the application's log. Without a `logger` service the client gets none.
     */
    #[Test]
    public function theBundleHandsTheApplicationsLoggerToTheFactory(): void
    {
        $withLogger = $this->kernel([new IDCTNatsMessengerBundle()], ['transports' => ['nats' => self::NATS_DSN]], [
            "services:\n    logger:\n        class: " . RecordingLogger::class . "\n        public: true\n",
        ])->testContainer();
        $withoutLogger = $this->kernel([new IDCTNatsMessengerBundle()], ['transports' => ['nats' => self::NATS_DSN]])->testContainer();

        $this->assertInstanceOf(RecordingLogger::class, $withLogger->get('logger'));
        $this->assertSame($withLogger->get('logger'), self::clientLoggerOf($withLogger->get('messenger.transport.nats')));
        $this->assertSame(
            $withoutLogger->has('logger') ? $withoutLogger->get('logger') : null,
            self::clientLoggerOf($withoutLogger->get('messenger.transport.nats')),
            'the factory gets the logger service when the application has one, and null otherwise',
        );
    }

    /**
     * The listener that tells nats mode whether every handler of a failed message failed for good (#125) is on the
     * event dispatcher Messenger's worker dispatches to, once, at priority -101, after Symfony's retry and
     * failure-transport listeners: with the bundle, through the README's services.yaml entry without the bundle, and
     * with both, where the application's entry replaces the bundle's under the same id.
     *
     * @param list<BundleInterface> $bundles
     */
    #[Test]
    #[DataProvider('setupsOfTheListenerOfHandlerFailures')]
    public function theListenerOfHandlerFailuresIsRegisteredOnceAfterSymfonysCopies(array $bundles, bool $withTheReadmesEntries): void
    {
        $files = $withTheReadmesEntries ? self::readmeYamlBlocksStartingWith('# config/services.yaml (only without the bundle)') : [];
        $dispatcher = $this->kernel($bundles, [], $files)->testContainer()->get('event_dispatcher');
        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $listeners = array_values(array_filter(
            $dispatcher->getListeners(WorkerMessageFailedEvent::class),
            static fn (mixed $listener): bool => is_array($listener) && ($listener[0] ?? null) instanceof AddUnrecoverableFailureStampListener,
        ));
        $this->assertCount(1, $listeners);
        $this->assertSame(-101, $dispatcher->getListenerPriority(WorkerMessageFailedEvent::class, $listeners[0]));
    }

    /** @return iterable<string, array{list<BundleInterface>, bool}> */
    public static function setupsOfTheListenerOfHandlerFailures(): iterable
    {
        yield 'the bundle' => [[new IDCTNatsMessengerBundle()], false];
        yield 'the README\'s entries without the bundle' => [[], true];
        yield 'the README\'s entries next to the bundle' => [[new IDCTNatsMessengerBundle()], true];
    }

    /** The logger of the NATS client inside a transport. */
    private static function clientLoggerOf(mixed $transport): ?LoggerInterface
    {
        return self::clientOptionsOf($transport)->logger;
    }

    /** The options of the NATS client inside a transport, read the way the builder test reads them. */
    private static function clientOptionsOf(mixed $transport): NatsOptions
    {
        \assert($transport instanceof NatsTransport);
        $configuration = (new \ReflectionClass($transport))->getProperty('configuration')->getValue($transport);
        \assert($configuration instanceof NatsTransportConfiguration);
        $connection = (new \ReflectionClass($configuration->client))->getProperty('connection')->getValue($configuration->client);
        \assert(\is_object($connection));
        $options = (new \ReflectionClass($connection))->getProperty('options')->getValue($connection);
        \assert($options instanceof NatsOptions);

        return $options;
    }

    /**
     * The form the README gives for an optional seed: the `default` processor turns an unset or empty variable into null,
     * which means no seed.
     *
     * @return iterable<string, array{string|null}>
     */
    public static function valuesOfAnOptionalSeedVariableThatMeanNoSeed(): iterable
    {
        yield 'unset' => [null];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('valuesOfAnOptionalSeedVariableThatMeanNoSeed')]
    public function theReadmesOptionalSeedFormMeansNoSeedForAnUnsetOrEmptyVariable(?string $value): void
    {
        $this->assertNull($this->clientOptionsOfATransportWithTheSeed('%env(default::' . self::SEED_VARIABLE . ')%', $value)->nonceSigner);
    }

    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function theReadmesOptionalSeedFormGivesASignerWhenTheVariableHasASeed(): void
    {
        $options = $this->clientOptionsOfATransportWithTheSeed('%env(default::' . self::SEED_VARIABLE . ')%', TestNkeys::seed());

        $this->assertInstanceOf(NkeySeedSigner::class, $options->nonceSigner);
    }

    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function theReadmesRequiredSeedFormGivesASignerWhenTheVariableHasASeed(): void
    {
        $options = $this->clientOptionsOfATransportWithTheSeed('%env(' . self::SEED_VARIABLE . ')%', TestNkeys::seed());

        $this->assertInstanceOf(NkeySeedSigner::class, $options->nonceSigner);
    }

    /**
     * A mounted secret may end in a line end, which is why the README's form has the `trim` processor.
     */
    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function theReadmesSeedFileFormGivesASignerWhenTheFileHasASeed(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'nats-messenger-seed-');
        $this->assertIsString($file);
        file_put_contents($file, TestNkeys::seed() . "\n");

        try {
            $options = $this->clientOptionsOfATransportWithTheSeed('%env(trim:file:' . self::SEED_VARIABLE . ')%', $file);
        } finally {
            unlink($file);
        }

        $this->assertInstanceOf(NkeySeedSigner::class, $options->nonceSigner);
    }

    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function theReadmesJwtFormGivesTheClientTheJwtAndASigner(): void
    {
        $kernel = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            ['transports' => ['nats' => ['dsn' => self::NATS_DSN, 'options' => [
                'jwt' => '%env(' . self::JWT_VARIABLE . ')%',
                'nkey_seed' => '%env(' . self::SEED_VARIABLE . ')%',
            ]]]],
        );

        $_ENV[self::JWT_VARIABLE] = 'a.user.jwt';
        $_ENV[self::SEED_VARIABLE] = TestNkeys::seed();

        try {
            $options = self::clientOptionsOf($kernel->testContainer()->get('messenger.transport.nats'));
        } finally {
            unset($_ENV[self::JWT_VARIABLE], $_ENV[self::SEED_VARIABLE]);
        }

        $this->assertSame('a.user.jwt', $options->jwt);
        $this->assertInstanceOf(NkeySeedSigner::class, $options->nonceSigner);
    }

    /**
     * The README's form for a .creds file: a path from a variable. The client gets a provider that reads the JWT from the
     * file on every connect, and the file as its signer, and no static JWT.
     */
    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function theReadmesCredsFileFormGivesTheClientAProviderAndASignerAndNoStaticJwt(): void
    {
        $kernel = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            ['transports' => ['nats' => ['dsn' => self::NATS_DSN, 'options' => ['creds_file' => '%env(' . self::CREDS_FILE_VARIABLE . ')%']]]],
        );

        $files = new TestCredsFiles();
        $_ENV[self::CREDS_FILE_VARIABLE] = $files->write();

        try {
            $options = self::clientOptionsOf($kernel->testContainer()->get('messenger.transport.nats'));
            $this->assertNotNull($options->jwtProvider);
            $this->assertSame(TestCredsFiles::jwt(), ($options->jwtProvider)());
        } finally {
            unset($_ENV[self::CREDS_FILE_VARIABLE]);
            $files->remove();
        }

        $this->assertNull($options->jwt);
        $this->assertInstanceOf(CredentialsFile::class, $options->nonceSigner);
    }

    /**
     * The README's required forms: unlike the `default` processor these pass the empty value on, and an empty variable or
     * file must fail loudly instead of connecting without the seed.
     */
    #[Test]
    public function theReadmesRequiredSeedFormIsRefusedForAnEmptyVariable(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The nkey_seed option must be a non-empty string');

        $this->clientOptionsOfATransportWithTheSeed('%env(' . self::SEED_VARIABLE . ')%', '');
    }

    #[Test]
    public function theReadmesSeedFileFormIsRefusedForAnEmptyFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'nats-messenger-seed-');
        $this->assertIsString($file);

        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('The nkey_seed option must be a non-empty string');

            $this->clientOptionsOfATransportWithTheSeed('%env(trim:file:' . self::SEED_VARIABLE . ')%', $file);
        } finally {
            unlink($file);
        }
    }

    /** Takes a transport with the given nkey_seed value from a compiled container, with the variable set to the value. */
    private function clientOptionsOfATransportWithTheSeed(string $nkeySeed, ?string $variable): NatsOptions
    {
        $kernel = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            ['transports' => ['nats' => ['dsn' => self::NATS_DSN, 'options' => ['nkey_seed' => $nkeySeed]]]],
        );

        if ($variable !== null) {
            $_ENV[self::SEED_VARIABLE] = $variable;
        }

        try {
            return self::clientOptionsOf($kernel->testContainer()->get('messenger.transport.nats'));
        } finally {
            unset($_ENV[self::SEED_VARIABLE]);
        }
    }

    /**
     * A service of the application that signs the nonce, defined as services.yaml defines one, with the configuration
     * lines given (autoconfigure, tags).
     */
    private static function nonceSignerService(string $id, string $configuration = "        autoconfigure: true\n"): string
    {
        return "services:\n    " . $id . ":\n        class: " . RecordingNonceSigner::class . "\n        public: true\n" . $configuration;
    }

    /**
     * A transport whose nonce_signer names the given service, next to the public key of the signer's user.
     *
     * @return array<string, mixed>
     */
    private static function transportWithTheNonceSigner(string $nonceSigner, string $dsn = self::NATS_DSN): array
    {
        return ['dsn' => $dsn, 'options' => ['nonce_signer' => $nonceSigner, 'nkey' => TestNkeys::publicKey()]];
    }

    /**
     * With the bundle, a service that implements NonceSignerInterface is tagged by autoconfiguration, and the factory's
     * locator finds it by its id: the client gets the container's own service, and the configured nkey.
     */
    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function anAutoconfiguredNonceSignerServiceReachesTheClient(): void
    {
        $container = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            ['transports' => ['nats' => self::transportWithTheNonceSigner('app.nonce_signer')]],
            [self::nonceSignerService('app.nonce_signer')],
        )->testContainer();

        $options = self::clientOptionsOf($container->get('messenger.transport.nats'));
        $this->assertSame($container->get('app.nonce_signer'), $options->nonceSigner);
        $this->assertSame(TestNkeys::publicKey(), $options->nkey);
    }

    /**
     * A service that is not autoconfigured gets the tag by hand.
     */
    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function aNonceSignerServiceTaggedByHandReachesTheClient(): void
    {
        $container = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            ['transports' => ['nats' => self::transportWithTheNonceSigner('app.nonce_signer')]],
            [self::nonceSignerService('app.nonce_signer', "        autoconfigure: false\n        tags: [idct_nats_messenger.nonce_signer]\n")],
        )->testContainer();

        $this->assertSame($container->get('app.nonce_signer'), self::clientOptionsOf($container->get('messenger.transport.nats'))->nonceSigner);
    }

    /**
     * Without the tag the locator does not have the service, however it is named.
     */
    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function aNonceSignerServiceWithoutTheTagIsRefused(): void
    {
        $container = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            ['transports' => ['nats' => self::transportWithTheNonceSigner('app.nonce_signer')]],
            [self::nonceSignerService('app.nonce_signer', "        autoconfigure: false\n")],
        )->testContainer();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The nonce_signer option names the service \'app.nonce_signer\', which is not one of the services tagged idct_nats_messenger.nonce_signer.');

        $container->get('messenger.transport.nats');
    }

    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function theNonceSignerNamedByAnEnvironmentVariableReachesTheClient(): void
    {
        $kernel = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            ['transports' => ['nats' => self::transportWithTheNonceSigner('%env(' . self::NONCE_SIGNER_VARIABLE . ')%')]],
            [self::nonceSignerService('app.nonce_signer')],
        );

        $_ENV[self::NONCE_SIGNER_VARIABLE] = 'app.nonce_signer';

        try {
            $container = $kernel->testContainer();
            $options = self::clientOptionsOf($container->get('messenger.transport.nats'));
        } finally {
            unset($_ENV[self::NONCE_SIGNER_VARIABLE]);
        }

        $this->assertSame($container->get('app.nonce_signer'), $options->nonceSigner);
    }

    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function theNonceSignerNamedInTheDsnQueryReachesTheClient(): void
    {
        $container = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            ['transports' => ['nats' => self::NATS_DSN . '?nonce_signer=app.nonce_signer&nkey=' . TestNkeys::publicKey()]],
            [self::nonceSignerService('app.nonce_signer')],
        )->testContainer();

        $options = self::clientOptionsOf($container->get('messenger.transport.nats'));
        $this->assertSame($container->get('app.nonce_signer'), $options->nonceSigner);
        $this->assertSame(TestNkeys::publicKey(), $options->nkey);
    }

    /**
     * Each transport names its own signer, so two transports can log in as two users. One signer for the whole factory
     * could not: the second user's key would get Authorization Violation.
     */
    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function twoTransportsWithTwoNonceSignerServicesGetEachTheirOwn(): void
    {
        $container = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            ['transports' => [
                'orders' => self::transportWithTheNonceSigner('app.orders_signer', self::NATS_DSN . '_orders'),
                'invoices' => self::transportWithTheNonceSigner('app.invoices_signer', self::NATS_DSN . '_invoices'),
            ]],
            [self::nonceSignerService('app.orders_signer'), self::nonceSignerService('app.invoices_signer')],
        )->testContainer();

        $orders = self::clientOptionsOf($container->get('messenger.transport.orders'))->nonceSigner;
        $invoices = self::clientOptionsOf($container->get('messenger.transport.invoices'))->nonceSigner;
        $this->assertSame($container->get('app.orders_signer'), $orders);
        $this->assertSame($container->get('app.invoices_signer'), $invoices);
        $this->assertNotSame($orders, $invoices);
    }

    /**
     * An application's own factory entry replaces the bundle's, and the one it needed before the bundle has no signers:
     * a transport that names one is refused with what to add.
     */
    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function anApplicationsOwnFactoryEntryWithoutTheNonceSignersRefusesATransportThatNamesOne(): void
    {
        $container = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            ['transports' => ['nats' => self::transportWithTheNonceSigner('app.nonce_signer')]],
            [self::FACTORY_ENTRY_BEFORE_THE_BUNDLE, self::nonceSignerService('app.nonce_signer')],
        )->testContainer();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'but the transport was built without the services tagged idct_nats_messenger.nonce_signer to find it in. The bundle '
            . 'hands them to the transport factory. An application\'s own entry for the factory needs the argument '
            . '$nonceSigners: !tagged_locator idct_nats_messenger.nonce_signer'
        );

        $container->get('messenger.transport.nats');
    }

    /**
     * The README's own factory entry with the signers' locator, next to the bundle and without it, where the service is
     * tagged by hand, as nothing autoconfigures it there.
     *
     * @param list<BundleInterface> $bundles
     */
    #[Test]
    #[DataProvider('withAndWithoutTheBundle')]
    #[RequiresPhpExtension('sodium')]
    public function theReadmesFactoryEntryWithNonceSignersGivesTheClientTheService(array $bundles): void
    {
        $files = self::readmeYamlBlocksStartingWith('# config/services.yaml (your own factory entry, with nonce signers)');
        $files[] = self::nonceSignerService('app.nonce_signer', "        tags: [idct_nats_messenger.nonce_signer]\n");

        $container = $this->kernel($bundles, ['transports' => ['nats' => self::transportWithTheNonceSigner('app.nonce_signer')]], $files)
            ->testContainer();

        $this->assertSame($container->get('app.nonce_signer'), self::clientOptionsOf($container->get('messenger.transport.nats'))->nonceSigner);
    }

    /**
     * An application that autoconfigures the client's NonceSignerInterface itself in its kernel's build(), with a tag of
     * its own, for a client it uses beside the transport. Symfony runs every bundle's build(), then the kernel's, and
     * loads the extensions after both, merging each into the application's container, where merge() refuses an
     * interface that is autoconfigured already. The bundle registers the interface in its build(), so the kernel's call
     * returns the same definition and the service gets both tags.
     */
    #[Test]
    #[RequiresPhpExtension('sodium')]
    public function anApplicationThatAutoconfiguresTheNonceSignerInterfaceItselfKeepsItsTagAndGetsTheBundles(): void
    {
        $tags = new class () implements CompilerPassInterface {
            /** @var array<string, list<string>> The ids of the services with each tag, by tag */
            public array $tagged = [];

            public function process(ContainerBuilder $container): void
            {
                foreach (['app.nonce_signer', NatsTransportConfigurationBuilder::NONCE_SIGNER_TAG] as $tag) {
                    $this->tagged[$tag] = array_keys($container->findTaggedServiceIds($tag));
                }
            }
        };

        $container = $this->kernel(
            [new IDCTNatsMessengerBundle()],
            ['transports' => ['nats' => self::transportWithTheNonceSigner('app.nonce_signer')]],
            [self::nonceSignerService('app.nonce_signer')],
            static function (ContainerBuilder $container) use ($tags): void {
                $container->registerForAutoconfiguration(NonceSignerInterface::class)->addTag('app.nonce_signer');
                $container->addCompilerPass($tags, PassConfig::TYPE_BEFORE_REMOVING);
            },
        )->testContainer();

        $this->assertSame(
            ['app.nonce_signer' => ['app.nonce_signer'], NatsTransportConfigurationBuilder::NONCE_SIGNER_TAG => ['app.nonce_signer']],
            $tags->tagged,
        );
        $this->assertSame($container->get('app.nonce_signer'), self::clientOptionsOf($container->get('messenger.transport.nats'))->nonceSigner);
    }

    /**
     * What is still refused: another bundle that autoconfigures the interface in its extension. Its extension is loaded
     * into a container of its own and merged into the application's, where this bundle's build() registered the interface
     * already. Before nonce_signer the bundle did not autoconfigure the interface, and such a bundle worked beside it.
     */
    #[Test]
    public function anotherBundlesExtensionThatAutoconfiguresTheNonceSignerInterfaceIsRefusedWhenTheContainerIsBuilt(): void
    {
        $kernel = $this->kernel(
            [new IDCTNatsMessengerBundle(), new NonceSignerAutoconfiguringBundle()],
            ['transports' => ['nats' => self::NATS_DSN]],
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            '"IDCT\NATS\Auth\NonceSignerInterface" has already been autoconfigured and merge() does not support merging '
            . 'autoconfiguration for the same class/interface.'
        );

        $kernel->testContainer();
    }

    /**
     * The factory is tagged for Monolog's `messenger` channel, as Messenger's own services are, so the client's lines
     * land next to the worker's in an application that uses MonologBundle.
     */
    #[Test]
    public function theFactoryIsTaggedForMonologsMessengerChannel(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = (new IDCTNatsMessengerBundle())->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([], $container);

        $this->assertSame([['channel' => 'messenger']], $container->getDefinition(NatsTransportFactory::class)->getTag('monolog.logger'));
    }

    /**
     * @param list<BundleInterface> $bundles
     * @param array<string, mixed>  $messenger
     * @param list<string>          $files
     * @param (\Closure(ContainerBuilder): void)|null $build What the application's kernel does in its own build()
     */
    private function kernel(array $bundles, array $messenger, array $files = [], ?\Closure $build = null): MessengerTestKernel
    {
        $kernel = new MessengerTestKernel($bundles, $messenger, $files, $build);
        $this->kernels[] = $kernel;

        return $kernel;
    }

    /**
     * Every service id the bundle's extension defines or aliases that leads to the IgbinarySerializer.
     *
     * @return list<string>
     */
    private static function idsOfTheBundlesSerializer(): array
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());

        $extension = (new IDCTNatsMessengerBundle())->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([], $container);

        $ids = array_values(array_filter(
            [...array_keys($container->getDefinitions()), ...array_keys($container->getAliases())],
            static function (string $id) use ($container): bool {
                while ($container->hasAlias($id)) {
                    $id = (string) $container->getAlias($id);
                }

                // A definition without a class takes its id as the class when the container is compiled.
                return ($container->getDefinition($id)->getClass() ?? $id) === IgbinarySerializer::class;
            },
        ));
        self::assertNotSame([], $ids, 'The bundle registers the IgbinarySerializer.');

        return $ids;
    }

    /**
     * Every ```yaml block in README.md whose first line is the given one.
     *
     * @return list<string>
     */
    private static function readmeYamlBlocksStartingWith(string $firstLine): array
    {
        preg_match_all('/```yaml\n(' . preg_quote($firstLine, '/') . '\n.*?)```/s', (string) file_get_contents(self::README), $blocks);
        self::assertNotSame([], $blocks[1], sprintf('README.md has no YAML block starting with "%s".', $firstLine));

        return $blocks[1];
    }

    /**
     * The bundle classes Flex tries for a PSR-4 prefix, built the way symfony/flex's
     * SymfonyBundle::extractClassNames() builds them.
     *
     * @return list<string>
     */
    private static function flexBundleClassGuesses(string $prefix): array
    {
        $namespace = trim($prefix, '\\');
        $parts = explode('\\', $namespace);
        $suffix = $parts[count($parts) - 1];
        if (!str_ends_with($suffix, 'Bundle')) {
            $suffix .= 'Bundle';
        }

        $classes = [$namespace . '\\' . $suffix];
        $joined = '';
        foreach (array_slice($parts, 0, -1) as $part) {
            if ($part === 'Bundle') {
                continue;
            }
            $classes[] = $namespace . '\\' . $part . $suffix;
            $joined .= $part;
            $classes[] = $namespace . '\\' . $joined . $suffix;
        }

        return array_values(array_unique($classes));
    }

    /** The first ```yaml block in README.md after the given line. */
    private static function readmeYamlBlockAfter(string $line): string
    {
        $readme = (string) file_get_contents(self::README);

        $offset = strpos($readme, "\n" . $line . "\n");
        self::assertNotFalse($offset, sprintf('README.md has no line "%s".', $line));
        self::assertSame(1, preg_match('/```yaml\n(.*?)```/s', $readme, $block, 0, $offset));

        return $block[1];
    }

    /**
     * The serializer the transport holds, then each serializer it hands the work to, innermost last.
     *
     * @return list<class-string>
     */
    private static function serializerChain(mixed $transport): array
    {
        $chain = [];
        $serializer = self::serializerOf($transport);
        while ($serializer instanceof SerializerInterface) {
            $chain[] = $serializer::class;
            $serializer = self::wrappedSerializer($serializer);
        }

        return $chain;
    }

    /** The serializer the transport encodes and decodes with. */
    private static function serializerOf(mixed $transport): SerializerInterface
    {
        self::assertInstanceOf(NatsTransport::class, $transport);

        $serializer = (new ReflectionProperty(NatsTransport::class, 'serializer'))->getValue($transport);
        self::assertInstanceOf(SerializerInterface::class, $serializer);

        return $serializer;
    }

    /** The serializer a decorator, such as Symfony's SigningSerializer, hands the work to. */
    private static function wrappedSerializer(SerializerInterface $serializer): ?SerializerInterface
    {
        foreach ((new ReflectionObject($serializer))->getProperties() as $property) {
            if ($property->isStatic() || !$property->isInitialized($serializer)) {
                continue;
            }

            $value = $property->getValue($serializer);
            if ($value instanceof SerializerInterface) {
                return $value;
            }
        }

        return null;
    }
}
