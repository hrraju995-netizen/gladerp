<?php

namespace Tests;

use Closure;
use Dotenv\Parser\Parser;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Dotenv\Repository\RepositoryInterface;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Connectors\ConnectorInterface;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Env;
use PDO;
use PDOStatement;
use RuntimeException;
use Tests\Feature\DatabaseConnectivityTest;
use Throwable;
use UnitEnum;

use function Illuminate\Support\enum_value;

abstract class TestCase extends BaseTestCase
{
    private ?DefaultTestEnvironment $defaultTestEnvironment = null;

    private ?ConnectivityTestEnvironment $connectivityTestEnvironment = null;

    public function createApplication(): Application
    {
        if (static::class === DatabaseConnectivityTest::class) {
            if (getenv('SHADE_ERP_RUN_DB_TESTS') !== '1') {
                throw new RuntimeException('Database integration requires explicit process opt-in.');
            }
            self::validateExpectedTarget([
                'host' => getenv('SHADE_ERP_TEST_HOST'),
                'port' => getenv('SHADE_ERP_TEST_PORT'),
                'username' => getenv('SHADE_ERP_TEST_USER'),
            ]);
        }

        try {
            if (static::class !== DatabaseConnectivityTest::class) {
                $this->defaultTestEnvironment ??= new DefaultTestEnvironment;
            } else {
                $this->connectivityTestEnvironment ??= ConnectivityTestEnvironment::fromProject([
                    'host' => getenv('SHADE_ERP_TEST_HOST'),
                    'port' => getenv('SHADE_ERP_TEST_PORT'),
                    'username' => getenv('SHADE_ERP_TEST_USER'),
                ]);
            }

            $app = require dirname(__DIR__).'/bootstrap/app.php';
            $this->traitsUsedByTest = class_uses_recursive(static::class);
            $this->installTestSafety($app);
            $app->make(Kernel::class)->bootstrap();

            return $app;
        } catch (Throwable $exception) {
            $this->restoreDefaultTestEnvironment();

            throw $exception;
        }
    }

    protected function setUp(): void
    {
        try {
            parent::setUp();
        } catch (Throwable $exception) {
            $this->restoreDefaultTestEnvironment();

            throw $exception;
        }
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->restoreDefaultTestEnvironment();
        }
    }

    private function restoreDefaultTestEnvironment(): void
    {
        $this->connectivityTestEnvironment?->restore();
        $this->connectivityTestEnvironment = null;
        $this->defaultTestEnvironment?->restore();
        $this->defaultTestEnvironment = null;
    }

    /** Install guards before environment/configuration loading and provider registration. */
    protected function installTestSafety(Application $app): void
    {
        $refuseCache = static function (Application $app): void {
            if ($app->configurationIsCached()
                || is_file($app->getCachedConfigPath())
                || is_file($app->bootstrapPath('cache/config.php'))
            ) {
                throw new RuntimeException('Test safety refuses cached Laravel configuration.');
            }
        };

        $refuseCache($app);
        $app->beforeBootstrapping(LoadEnvironmentVariables::class, $refuseCache);
        $app->beforeBootstrapping(LoadConfiguration::class, $refuseCache);

        $app->instance(LoadConfiguration::class, new class($refuseCache) extends LoadConfiguration
        {
            public function __construct(private Closure $refuseCache) {}

            /** Reject alternate configuration before invoking it; never clear shared framework state. */
            public function bootstrap(\Illuminate\Contracts\Foundation\Application $app): void
            {
                if (self::$alwaysUseConfig !== null) {
                    throw new RuntimeException('Test safety refuses alternate configuration sources.');
                }

                ($this->refuseCache)($app);
                parent::bootstrap($app);
                ($this->refuseCache)($app);
            }
        });

        $integration = static::class === DatabaseConnectivityTest::class;
        if ($integration && getenv('SHADE_ERP_RUN_DB_TESTS') !== '1') {
            throw new RuntimeException('Database integration requires explicit process opt-in.');
        }

        $environment = $integration
            ? $this->connectivityTestEnvironment
            : ($this->defaultTestEnvironment ??= new DefaultTestEnvironment);
        if ($environment === null) {
            throw new RuntimeException('Connectivity tests require an explicit test-only configuration source.');
        }
        $environment->assertActive();
        $app->instance(LoadEnvironmentVariables::class, new class($environment) extends LoadEnvironmentVariables
        {
            public function __construct(private DefaultTestEnvironment|ConnectivityTestEnvironment $environment) {}

            /** Neither test lane invokes Laravel's environment-file selection or fallback. */
            public function bootstrap(\Illuminate\Contracts\Foundation\Application $app): void
            {
                $this->environment->assertActive();
            }
        });
        $app->beforeBootstrapping(LoadConfiguration::class, static function () use ($environment): void {
            $environment->assertActive();
        });

        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app) use ($integration, $refuseCache, $environment): void {
            $refuseCache($app);
            $environment->assertActive();
            $config = $app->make('config');
            if ($config->get('app.env') !== 'testing') {
                throw new RuntimeException('Test safety requires the testing environment.');
            }

            $config->set([
                'session.driver' => 'array',
                'cache.default' => 'array',
                'mail.default' => 'array',
                'queue.default' => 'sync',
            ]);

            $expected = [
                'host' => getenv('SHADE_ERP_TEST_HOST'),
                'port' => getenv('SHADE_ERP_TEST_PORT'),
                'username' => getenv('SHADE_ERP_TEST_USER'),
            ];

            if ($integration) {
                if ($config->get('database.default') !== 'pgsql'
                    || ! is_array($config->get('database.connections.pgsql'))
                ) {
                    throw new RuntimeException('Database integration target rejected.');
                }
                self::validateIntegrationTarget($config->get('database.connections.pgsql', []), $expected);
                $environment->assertConnection($config->get('database.connections.pgsql'));
            }

            $guard = static function (mixed $connection, mixed $name = 'pgsql') use ($app, $integration, $expected, $environment): void {
                if (! $integration) {
                    throw new RuntimeException('Database access is forbidden in ordinary tests.');
                }
                if (getenv('SHADE_ERP_RUN_DB_TESTS') !== '1') {
                    throw new RuntimeException('Database integration requires explicit process opt-in.');
                }
                if (! is_array($connection)
                    || $app['config']->get('app.env') !== 'testing'
                    || $app['config']->get('database.default') !== 'pgsql'
                    || $expected !== [
                        'host' => getenv('SHADE_ERP_TEST_HOST'),
                        'port' => getenv('SHADE_ERP_TEST_PORT'),
                        'username' => getenv('SHADE_ERP_TEST_USER'),
                    ]
                    || Connection::getResolver('pgsql') !== null
                    || $app->bound('db.connector.pgsql')
                ) {
                    throw new RuntimeException('Database integration target rejected.');
                }
                self::validateIntegrationTarget($connection, $expected, $name);
                $environment->assertConnection($connection);
                $configured = $app['config']->get('database.connections.pgsql');
                if (! is_array($configured)) {
                    throw new RuntimeException('Database integration target rejected.');
                }
                self::validateIntegrationTarget($configured, $expected);
                $environment->assertConnection($configured);
            };

            $capability = new \stdClass;

            $app->extend('db.factory', static function (ConnectionFactory $factory, Application $app) use ($guard, $capability): ConnectionFactory {
                return new class($app, $guard, $capability) extends ConnectionFactory
                {
                    public function __construct(Application $app, private Closure $guard, private object $capability)
                    {
                        parent::__construct($app);
                    }

                    public function make(array $config, mixed $name = null): Connection
                    {
                        ($this->guard)($config, $name);

                        return parent::make($config, $name);
                    }

                    protected function createConnection(mixed $driver, mixed $connection, mixed $database, mixed $prefix = '', array $config = []): Connection
                    {
                        ($this->guard)($config, $config['name'] ?? null);
                        if ($driver !== 'pgsql' || ! $connection instanceof Closure
                            || $database !== $config['database'] || $prefix !== $config['prefix']
                        ) {
                            throw new RuntimeException('Database integration target rejected.');
                        }

                        return new GuardedTestPostgresConnection($connection, $database, $prefix, $config, $this->guard, $this->capability);
                    }

                    public function createConnector(array $config): ConnectorInterface
                    {
                        ($this->guard)($config, $config['name'] ?? null);

                        return new class($this->guard) implements ConnectorInterface
                        {
                            public function __construct(private Closure $guard) {}

                            public function connect(array $config): PDO
                            {
                                ($this->guard)($config, $config['name'] ?? null);

                                try {
                                    return (new PostgresConnector)->connect($config);
                                } catch (Throwable) {
                                    throw new RuntimeException('Database integration connection failed.');
                                }
                            }
                        };
                    }
                };
            });

            $app->extend('db', static function (DatabaseManager $manager, Application $app) use ($guard, $capability): DatabaseManager {
                return new class($app, $app->make('db.factory'), $guard, $capability) extends DatabaseManager
                {
                    public function __construct(Application $app, ConnectionFactory $factory, private Closure $guard, private object $capability)
                    {
                        parent::__construct($app, $factory);
                        $this->reconnector = function (Connection $connection): void {
                            if (! $connection instanceof GuardedTestPostgresConnection) {
                                throw new RuntimeException('Database integration target rejected.');
                            }
                            $fresh = $this->reconnect($connection->getNameWithReadWriteType());
                            if ($fresh !== $connection) {
                                $connection->replaceGuardedPdo($this->capability, $fresh);
                            }
                        };
                    }

                    /** Transactions are unsupported, so no transaction manager or transaction callbacks are installed. */
                    protected function configure(Connection $connection, mixed $type): Connection
                    {
                        if (! $connection instanceof GuardedTestPostgresConnection || $type !== null) {
                            throw new RuntimeException('Database integration target rejected.');
                        }
                        ($this->guard)($connection->getConfig(), $connection->getName());
                        $connection->setReadWriteType(null);
                        $connection->unsetEventDispatcher();
                        $connection->installGuardedReconnector($this->capability, $this->reconnector);

                        return $connection;
                    }

                    /** This single-purpose connection must never expose handles to event listeners. */
                    protected function dispatchConnectionEstablishedEvent(Connection $connection): void
                    {
                        ($this->guard)($connection->getConfig(), $connection->getName());
                    }

                    protected function refreshPdoConnections(mixed $name): Connection
                    {
                        $name = $this->validateName($name);
                        $fresh = $this->configure($this->makeConnection($name), null);
                        $connection = $this->connections[$name];
                        if (! $connection instanceof GuardedTestPostgresConnection) {
                            throw new RuntimeException('Database integration target rejected.');
                        }
                        $connection->replaceGuardedPdo($this->capability, $fresh);

                        return $connection;
                    }

                    public function connection(mixed $name = null): Connection
                    {
                        $name = $this->validateName($name);
                        if (isset($this->connections[$name])) {
                            ($this->guard)($this->connections[$name]->getConfig(), $name);
                        }

                        return parent::connection($name);
                    }

                    protected function makeConnection(mixed $name): Connection
                    {
                        $name = $this->validateName($name);

                        return $this->factory->make($this->app['config']->get('database.connections.pgsql'), $name);
                    }

                    public function reconnect(mixed $name = null): Connection
                    {
                        $name = $this->validateName($name);

                        return parent::reconnect($name);
                    }

                    public function build(array $config): Connection
                    {
                        ($this->guard)($config);
                        throw new RuntimeException('Dynamic database connections are forbidden in these tests.');
                    }

                    public function connectUsing(UnitEnum|string $name, array $config, bool $force = false): Connection
                    {
                        ($this->guard)($config, enum_value($name));
                        throw new RuntimeException('Dynamic database connections are forbidden in these tests.');
                    }

                    public function extend(mixed $name, callable $resolver): void
                    {
                        throw new RuntimeException('Custom database resolvers are forbidden in these tests.');
                    }

                    public function setReconnector(callable $reconnector): void
                    {
                        throw new RuntimeException('Custom database reconnectors are forbidden in these tests.');
                    }

                    public function usingConnection(mixed $name, callable $callback): never
                    {
                        throw new RuntimeException('Database callbacks are forbidden in these tests.');
                    }

                    private function validateName(mixed $name): string
                    {
                        $name = $name === null ? $this->getDefaultConnection() : enum_value($name);
                        ($this->guard)($this->app['config']->get('database.connections.pgsql', []), $name);

                        return $name;
                    }
                };
            });
        });
    }

    /**
     * Validate explicit target assertions, not database ownership or privileges.
     *
     * @param  array<string, mixed>  $connection
     * @param  array{host: string|false, port: string|false, username: string|false}  $expected
     */
    public static function validateIntegrationTarget(array $connection, array $expected, mixed $name = 'pgsql'): void
    {
        self::validateExpectedTarget($expected);
        $allowed = ['driver', 'url', 'host', 'port', 'database', 'username', 'password', 'charset',
            'prefix', 'prefix_indexes', 'search_path', 'sslmode', 'timezone', 'name'];

        if (array_diff(array_keys($connection), $allowed) !== []
            || $name !== 'pgsql'
            || (array_key_exists('name', $connection) && $connection['name'] !== 'pgsql')
            || ($connection['driver'] ?? null) !== 'pgsql'
            || ($connection['url'] ?? null) !== ''
            || ($connection['host'] ?? null) !== $expected['host']
            || (! is_string($connection['port'] ?? null) && ! is_int($connection['port'] ?? null))
            || (string) ($connection['port'] ?? '') !== $expected['port']
            || ($connection['username'] ?? null) !== $expected['username']
            || ($connection['database'] ?? null) !== 'shade_erp_test'
            || ($connection['charset'] ?? null) !== 'utf8'
            || ($connection['prefix'] ?? null) !== ''
            || (array_key_exists('prefix_indexes', $connection) && $connection['prefix_indexes'] !== true)
            || ! is_string($connection['password'] ?? null)
            || $connection['password'] === ''
            || ($connection['search_path'] ?? null) !== 'public'
            || ($connection['timezone'] ?? null) !== 'Asia/Dhaka'
            || ($connection['sslmode'] ?? null) !== 'prefer'
        ) {
            throw new RuntimeException('Database integration target rejected.');
        }
    }

    /** @param array<string, mixed> $expected */
    private static function validateExpectedTarget(array $expected): void
    {
        if (($expected['host'] ?? null) !== '127.0.0.1'
            || ! is_string($expected['port'] ?? null)
            || ! preg_match('/^[1-9][0-9]{0,4}$/D', $expected['port'])
            || (int) $expected['port'] > 65535
            || $expected['port'] === '5432'
            || ($expected['username'] ?? null) !== 'shade_erp_test'
        ) {
            throw new RuntimeException('Database integration target rejected.');
        }
    }
}

/**
 * An in-memory, read-only Laravel environment for ordinary tests only.
 * Uses the installed Env repository seam; native getenv and independent clients are not sandboxed.
 */
final class DefaultTestEnvironment extends Env
{
    private RepositoryInterface $previousRepository;

    private RepositoryInterface $controlledRepository;

    public function __construct()
    {
        $this->previousRepository = Env::getRepository();
        if (Env::get('APP_CONFIG_CACHE') !== null && Env::get('APP_CONFIG_CACHE') !== '') {
            throw new RuntimeException('Test safety refuses cached Laravel configuration.');
        }

        foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'shade_erp_test', 'DB_URL' => ''] as $name => $value) {
            if ($this->previousRepository->get($name) !== $value) {
                throw new RuntimeException('Default tests require the explicit PHPUnit testing configuration.');
            }
        }

        $adapter = ArrayAdapter::create()->get();
        foreach ([
            'APP_ENV' => 'testing', 'APP_NAME' => 'Shade ERP', 'APP_DEBUG' => 'false',
            'APP_URL' => 'http://localhost', 'APP_TIMEZONE' => 'Asia/Dhaka',
            'APP_KEY' => str_repeat('0', 32), 'APP_PREVIOUS_KEYS' => '',
            'APP_MAINTENANCE_DRIVER' => 'file', 'BCRYPT_ROUNDS' => '4',
            'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'shade_erp_test', 'DB_URL' => '',
            'DB_HOST' => '', 'DB_PORT' => '', 'DB_USERNAME' => '', 'DB_PASSWORD' => '',
            'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array',
            'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync',
            'BROADCAST_CONNECTION' => 'null', 'LOG_CHANNEL' => 'null',
            'PULSE_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false', 'NIGHTWATCH_ENABLED' => 'false',
        ] as $name => $value) {
            $adapter->write($name, $value);
        }

        $this->controlledRepository = RepositoryBuilder::createWithNoAdapters()->addReader($adapter)->make();
        self::$repository = $this->controlledRepository;
    }

    public function assertActive(): void
    {
        if (Env::getRepository() !== $this->controlledRepository) {
            throw new RuntimeException('Default test environment boundary was replaced.');
        }
    }

    public function restore(): void
    {
        self::$repository = $this->previousRepository;
    }
}

/**
 * File-derived connectivity settings isolated from ambient Laravel environment adapters.
 * Ownership, hard links, replacement races and infrastructure approval remain external gates.
 */
final class ConnectivityTestEnvironment extends Env
{
    private DefaultTestEnvironment $baseEnvironment;

    private RepositoryInterface $controlledRepository;

    /** @var array<string, mixed> */
    private array $connection;

    private bool $restored = false;

    /** @param array{host: string|false, port: string|false, username: string|false} $expected */
    public static function fromProject(array $expected): self
    {
        $path = dirname(__DIR__).'/.env.testing';

        return new self(static function () use ($path): string|false {
            $resolved = realpath($path);
            if (! is_file($path) || is_link($path) || $resolved === false
                || strcasecmp(str_replace('\\', '/', $resolved), str_replace('\\', '/', $path)) !== 0
            ) {
                return false;
            }

            return @file_get_contents($path, false, null, 0, 65537);
        }, $expected);
    }

    /**
     * The reader seam supports synthetic tests; application creation uses only fromProject().
     *
     * @param  Closure(): (string|false)  $readSource
     * @param  array{host: string|false, port: string|false, username: string|false}  $expected
     */
    public function __construct(Closure $readSource, array $expected)
    {
        self::assertNoNativePostgresEnvironment();
        foreach ([$_SERVER['APP_CONFIG_CACHE'] ?? null, $_ENV['APP_CONFIG_CACHE'] ?? null, getenv('APP_CONFIG_CACHE')] as $override) {
            if ($override !== null && $override !== false && $override !== '') {
                throw new RuntimeException('Test safety refuses cached Laravel configuration.');
            }
        }

        $fixed = [
            'APP_NAME' => 'Shade ERP', 'APP_ENV' => 'testing', 'APP_KEY' => '',
            'APP_DEBUG' => 'false', 'APP_URL' => 'http://localhost', 'APP_TIMEZONE' => 'Asia/Dhaka',
            'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null',
        ];
        $databaseKeys = ['DB_CONNECTION', 'DB_URL', 'DB_HOST', 'DB_PORT', 'DB_DATABASE',
            'DB_USERNAME', 'DB_PASSWORD', 'DB_CHARSET', 'DB_TIMEZONE', 'DB_SSLMODE'];
        try {
            $contents = $readSource();
            if (! is_string($contents) || $contents === '' || strlen($contents) > 65536) {
                throw new RuntimeException;
            }
            $values = [];
            foreach ((new Parser)->parse($contents) as $entry) {
                $name = $entry->getName();
                $value = $entry->getValue()->getOrElse(null);
                if (array_key_exists($name, $values)
                    || (! array_key_exists($name, $fixed) && ! in_array($name, $databaseKeys, true))
                    || $value === null || $value->getVars() !== []
                    || preg_match('/[\x00-\x1F\x7F]/', $value->getChars())
                ) {
                    throw new RuntimeException;
                }
                $values[$name] = $value->getChars();
                if (array_key_exists($name, $fixed) && $values[$name] !== $fixed[$name]) {
                    throw new RuntimeException;
                }
            }
            foreach (['APP_ENV', ...$databaseKeys] as $name) {
                if (! array_key_exists($name, $values)) {
                    throw new RuntimeException;
                }
            }
            $connection = [
                'driver' => $values['DB_CONNECTION'], 'url' => $values['DB_URL'],
                'host' => $values['DB_HOST'], 'port' => $values['DB_PORT'],
                'database' => $values['DB_DATABASE'], 'username' => $values['DB_USERNAME'],
                'password' => $values['DB_PASSWORD'], 'charset' => $values['DB_CHARSET'],
                'prefix' => '', 'prefix_indexes' => true, 'search_path' => 'public',
                'timezone' => $values['DB_TIMEZONE'], 'sslmode' => $values['DB_SSLMODE'],
            ];
            TestCase::validateIntegrationTarget($connection, $expected);
        } catch (Throwable) {
            throw new RuntimeException('Connectivity test-only configuration source rejected.');
        }

        $this->connection = $connection;
        ksort($this->connection);
        self::assertNoNativePostgresEnvironment();
        $this->baseEnvironment = new DefaultTestEnvironment;
        try {
            $adapter = ArrayAdapter::create()->get();
            foreach (['APP_ENV', 'APP_NAME', 'APP_DEBUG', 'APP_URL', 'APP_TIMEZONE', 'APP_KEY',
                'APP_PREVIOUS_KEYS', 'APP_MAINTENANCE_DRIVER', 'BCRYPT_ROUNDS', 'SESSION_DRIVER',
                'CACHE_STORE', 'MAIL_MAILER', 'QUEUE_CONNECTION', 'BROADCAST_CONNECTION',
                'PULSE_ENABLED', 'TELESCOPE_ENABLED', 'NIGHTWATCH_ENABLED'] as $name) {
                $adapter->write($name, Env::getRepository()->get($name));
            }
            $adapter->write('LOG_CHANNEL', '"null"');
            foreach ($databaseKeys as $name) {
                $adapter->write($name, $name === 'DB_PASSWORD' ? '"'.$values[$name].'"' : $values[$name]);
            }
            $this->controlledRepository = RepositoryBuilder::createWithNoAdapters()->addReader($adapter)->make();
            self::$repository = $this->controlledRepository;
        } catch (Throwable) {
            $this->baseEnvironment->restore();
            throw new RuntimeException('Connectivity test environment initialization failed.');
        }
    }

    public function assertActive(): void
    {
        self::assertNoNativePostgresEnvironment();
        if ($this->restored || Env::getRepository() !== $this->controlledRepository) {
            throw new RuntimeException('Connectivity test environment boundary was replaced.');
        }
    }

    /**
     * libpq reads the native process environment independently of Laravel Env.
     * Reject every PG-prefixed name, including empty values and case variants,
     * without clearing variables or exposing their names/values in diagnostics.
     */
    private static function assertNoNativePostgresEnvironment(): void
    {
        $native = getenv();
        if (! is_array($native)) {
            throw new RuntimeException('Connectivity native PostgreSQL environment rejected.');
        }
        foreach ([$native, $_SERVER, $_ENV] as $source) {
            foreach (array_keys($source) as $name) {
                if (str_starts_with(strtoupper((string) $name), 'PG')) {
                    throw new RuntimeException('Connectivity native PostgreSQL environment rejected.');
                }
            }
        }
    }

    /** @param array<string, mixed> $connection */
    public function assertConnection(array $connection): void
    {
        $this->assertActive();
        unset($connection['name']);
        $connection['prefix_indexes'] ??= true;
        if (is_int($connection['port'] ?? null)) {
            $connection['port'] = (string) $connection['port'];
        }
        ksort($connection);
        if ($connection !== $this->connection) {
            throw new RuntimeException('Connectivity configuration differs from its test-only source.');
        }
    }

    public function restore(): void
    {
        if (! $this->restored) {
            $this->baseEnvironment->restore();
            $this->restored = true;
        }
    }
}

/**
 * Restricted connection for the opt-in connectivity test, not a PHP sandbox.
 * The capability is private to this application's guarded factory and manager.
 *
 * The caller-issued probes are exactly SELECT 1 AS ready and SHOW TIME ZONE.
 * This policy covers this wrapper's query APIs, not the entire connection lifecycle.
 * Laravel's PostgresConnector::configureTimezone() and configureSearchPath() use
 * PDO directly to issue set time zone 'Asia/Dhaka' and set search_path to "public".
 * validateIntegrationTarget() fixes those configuration values and rejects extra
 * initialization options; the connector itself is unchanged.
 *
 * The exact-probe policy does not cover exported PDO handles.
 * Retained PDO objects can still prepare/execute SQL, change session settings and
 * start transactions; retained PDOStatement objects can execute again or fetch.
 * Disconnect, purge and opt-in revocation cannot revoke those external references.
 * Independent PostgreSQL isolation and restricted role privileges are mandatory
 * before real connectivity testing. This wrapper is only an additional safeguard.
 */
final class GuardedTestPostgresConnection extends PostgresConnection
{
    private const CONNECTIVITY_PROBES = ['SELECT 1 AS ready', 'SHOW TIME ZONE'];

    /** @param array<string, mixed> $config */
    public function __construct(Closure $pdo, string $database, string $prefix, array $config, private Closure $guard, private object $capability)
    {
        ($this->guard)($config, $config['name'] ?? null);
        parent::__construct($pdo, $database, $prefix, $config);
    }

    /** Reject registration without touching Connection's shared macro registry. */
    public static function macro(mixed $name, mixed $macro): never
    {
        throw new RuntimeException('Database macros are forbidden on the connectivity connection.');
    }

    /** Reject before Laravel reflects on or invokes any mixin methods. */
    public static function mixin(mixed $mixin, mixed $replace = true): never
    {
        throw new RuntimeException('Database macros are forbidden on the connectivity connection.');
    }

    /** Parent registrations, including pre-existing macros, are never available here. */
    public static function hasMacro(mixed $name): bool
    {
        return false;
    }

    /** Never flush the inherited registry: unrelated connections still use it. */
    public static function flushMacros(): never
    {
        throw new RuntimeException('Database macros are forbidden on the connectivity connection.');
    }

    /** Reject before registry lookup, closure rebinding or callback execution. */
    public function __call(mixed $method, mixed $parameters): never
    {
        throw new RuntimeException('Database macros are forbidden on the connectivity connection.');
    }

    public static function __callStatic(mixed $method, mixed $parameters): never
    {
        throw new RuntimeException('Database macros are forbidden on the connectivity connection.');
    }

    private function authorize(): void
    {
        ($this->guard)($this->config, $this->getName());
    }

    private function requireCapability(object $capability): void
    {
        if ($capability !== $this->capability) {
            throw new RuntimeException('Database connection mutation rejected.');
        }
        $this->authorize();
    }

    public function installGuardedReconnector(object $capability, callable $reconnector): void
    {
        $this->requireCapability($capability);
        parent::setReconnector($reconnector);
    }

    public function replaceGuardedPdo(object $capability, Connection $fresh): void
    {
        $this->requireCapability($capability);
        if (! $fresh instanceof self) {
            throw new RuntimeException('Database connection mutation rejected.');
        }
        $fresh->requireCapability($capability);
        parent::setPdo($fresh->getRawPdo());
        parent::setReadPdo($fresh->getRawReadPdo());
        parent::setDirectPdo($fresh->getRawDirectPdo());
    }

    protected function run(mixed $query, mixed $bindings, Closure $callback): mixed
    {
        $this->authorize();
        $this->requireConnectivityProbe($query, $bindings);

        try {
            return parent::run($query, $bindings, $callback);
        } catch (Throwable) {
            throw new RuntimeException('Database integration query failed.');
        }
    }

    /** Exact comparison only: no normalization, SQL parsing or prefix-based permission. */
    private function requireConnectivityProbe(mixed $query, mixed $bindings): void
    {
        if (! in_array($query, self::CONNECTIVITY_PROBES, true) || $bindings !== []) {
            throw new RuntimeException('Connectivity SQL policy rejected the operation.');
        }
    }

    /** @return array<int, mixed> */
    public function select(mixed $query, mixed $bindings = [], mixed $useReadPdo = true, array $fetchUsing = []): array
    {
        $this->authorize();
        $this->requireConnectivityProbe($query, $bindings);
        if ($useReadPdo !== true || $fetchUsing !== []) {
            throw new RuntimeException('Connectivity SQL policy rejected the operation.');
        }

        return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
    }

    public function statement(mixed $query, mixed $bindings = []): never
    {
        throw new RuntimeException('Connectivity SQL policy rejected the operation.');
    }

    public function affectingStatement(mixed $query, mixed $bindings = []): never
    {
        throw new RuntimeException('Connectivity SQL policy rejected the operation.');
    }

    public function unprepared(mixed $query): never
    {
        throw new RuntimeException('Connectivity SQL policy rejected the operation.');
    }

    public function selectResultSets(mixed $query, mixed $bindings = [], mixed $useReadPdo = true, array $fetchUsing = []): never
    {
        throw new RuntimeException('Connectivity SQL policy rejected the operation.');
    }

    public function cursor(mixed $query, mixed $bindings = [], mixed $useReadPdo = true, array $fetchUsing = []): never
    {
        throw new RuntimeException('Connectivity SQL policy rejected the operation.');
    }

    public function getSchemaBuilder(): never
    {
        throw new RuntimeException('Schema operations are forbidden on the connectivity connection.');
    }

    /** Never construct a schema state: its dump/load methods can launch external clients. */
    public function getSchemaState(?Filesystem $files = null, ?callable $processFactory = null): never
    {
        throw new RuntimeException('Schema operations are forbidden on the connectivity connection.');
    }

    /** Suppress database events without changing the application's global dispatcher. */
    protected function event(mixed $event): void
    {
        $this->authorize();
    }

    public function setEventDispatcher(Dispatcher $events): never
    {
        throw new RuntimeException('Database event dispatchers are forbidden in these tests.');
    }

    protected function prepared(PDOStatement $statement): PDOStatement
    {
        $this->authorize();
        $statement = parent::prepared($statement);
        $this->authorize();

        return $statement;
    }

    public function bindValues(mixed $statement, mixed $bindings): void
    {
        $this->authorize();
        if ($bindings !== []) {
            throw new RuntimeException('Connectivity SQL policy rejected the operation.');
        }
        parent::bindValues($statement, $bindings);
        $this->authorize();
    }

    public function getPdo(): ?PDO
    {
        $this->authorize();

        return parent::getPdo();
    }

    public function getReadPdo(): ?PDO
    {
        $this->authorize();

        return parent::getReadPdo();
    }

    public function getDirectPdo(): ?PDO
    {
        $this->authorize();

        return parent::getDirectPdo();
    }

    public function getRawPdo(): PDO|Closure|null
    {
        $this->authorize();

        return parent::getRawPdo();
    }

    public function getRawReadPdo(): PDO|Closure|null
    {
        $this->authorize();

        return parent::getRawReadPdo();
    }

    public function getRawDirectPdo(): PDO|Closure|null
    {
        $this->authorize();

        return parent::getRawDirectPdo();
    }

    public function reconnect(): mixed
    {
        $this->authorize();

        return parent::reconnect();
    }

    /** Transactions are forbidden; cleanup must not invoke transaction callbacks or require opt-in. */
    public function disconnect(): void
    {
        parent::setPdo(null);
        parent::setReadPdo(null);
        parent::setDirectPdo(null);
    }

    public function setPdo(mixed $pdo): static
    {
        if ($pdo !== null) {
            throw new RuntimeException('Database connection mutation rejected.');
        }
        parent::setPdo(null);

        return $this;
    }

    public function setReadPdo(mixed $pdo): static
    {
        if ($pdo !== null) {
            throw new RuntimeException('Database connection mutation rejected.');
        }
        parent::setReadPdo(null);

        return $this;
    }

    public function setDirectPdo(mixed $pdo): static
    {
        if ($pdo !== null) {
            throw new RuntimeException('Database connection mutation rejected.');
        }
        parent::setDirectPdo(null);

        return $this;
    }

    public function setReadPdoConfig(array $config): never
    {
        throw new RuntimeException('Database connection mutation rejected.');
    }

    public function setDirectPdoConfig(array $config): never
    {
        throw new RuntimeException('Database connection mutation rejected.');
    }

    public function setReconnector(callable $reconnector): never
    {
        throw new RuntimeException('Custom database reconnectors are forbidden in these tests.');
    }

    public function beforeExecuting(Closure $callback): never
    {
        throw new RuntimeException('Database callbacks are forbidden in these tests.');
    }

    public function beforeStartingTransaction(Closure $callback): never
    {
        throw new RuntimeException('Database callbacks are forbidden in these tests.');
    }

    public function listen(Closure $callback): never
    {
        throw new RuntimeException('Database callbacks are forbidden in these tests.');
    }

    public function whenQueryingForLongerThan(mixed $threshold, mixed $handler): never
    {
        throw new RuntimeException('Database callbacks are forbidden in these tests.');
    }

    public function pretend(Closure $callback): never
    {
        throw new RuntimeException('Database callbacks are forbidden in these tests.');
    }

    public function withoutPretending(Closure $callback): never
    {
        throw new RuntimeException('Database callbacks are forbidden in these tests.');
    }

    public function withoutTablePrefix(Closure $callback): never
    {
        throw new RuntimeException('Database callbacks are forbidden in these tests.');
    }

    public function transaction(Closure $callback, mixed $attempts = 1): never
    {
        throw new RuntimeException('Database transactions are forbidden in these tests.');
    }

    public function beginTransaction(): never
    {
        throw new RuntimeException('Database transactions are forbidden in these tests.');
    }

    public function commit(): never
    {
        throw new RuntimeException('Database transactions are forbidden in these tests.');
    }

    public function rollBack(mixed $toLevel = null): never
    {
        throw new RuntimeException('Database transactions are forbidden in these tests.');
    }

    public function afterCommit(mixed $callback): never
    {
        throw new RuntimeException('Database transactions are forbidden in these tests.');
    }

    public function afterRollBack(mixed $callback): never
    {
        throw new RuntimeException('Database transactions are forbidden in these tests.');
    }
}
