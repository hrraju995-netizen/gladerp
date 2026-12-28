<?php

namespace Tests\Unit;

use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\GuardedTestPostgresConnection;

class TestEnvironmentIsolationTest extends TestCase
{
    #[DataProvider('nativePostgresEnvironmentSources')]
    public function test_native_postgres_settings_are_rejected_before_source_read(string $name, string $source, string $value): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        class_exists(Tests\TestCase::class);
        [$name, $source, $value] = array_slice($argv, 1);
        if ($source === 'getenv') { putenv($name.'='.$value); }
        if ($source === 'server') { $_SERVER[$name] = $value; }
        if ($source === 'env') { $_ENV[$name] = $value; }
        $previous = Illuminate\Support\Env::getRepository();
        $reads = 0;
        $outcome = 'UNEXPECTED_ACCEPTANCE';
        $unchained = false;
        try {
            new Tests\ConnectivityTestEnvironment(static function () use (&$reads): string {
                $reads++;
                return syntheticConnectivitySource();
            }, ['host' => '127.0.0.1', 'port' => '55432', 'username' => 'shade_erp_test']);
        } catch (RuntimeException $exception) {
            $outcome = $exception->getMessage();
            $unchained = $exception->getPrevious() === null;
        }
        $preserved = match ($source) {
            'getenv' => getenv($name) === $value,
            'server' => $_SERVER[$name] === $value,
            'env' => $_ENV[$name] === $value,
        };
        echo json_encode([$outcome, $reads, $unchained, $preserved,
            Illuminate\Support\Env::getRepository() === $previous], JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame(['Connectivity native PostgreSQL environment rejected.', 0, true, true, true],
            json_decode($this->runIsolatedCode($code, [$name, $source, $value]), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{string, string, string}> */
    public static function nativePostgresEnvironmentSources(): array
    {
        $cases = [];
        foreach (['PGHOSTADDR', 'PGSERVICE', 'PGSERVICEFILE', 'PGOPTIONS', 'PGPASSWORD',
            'PGSSLKEY', 'PGSYSCONFDIR', 'pghostaddr', 'PG_SYNTHETIC_UNKNOWN'] as $name) {
            foreach (['getenv', 'server', 'env'] as $source) {
                foreach ($source === 'getenv' ? ['synthetic-only'] : ['', 'synthetic-only'] as $value) {
                    $cases[$name.' '.$source.' '.($value === '' ? 'empty' : 'set')] = [$name, $source, $value];
                }
            }
        }

        return $cases;
    }

    public function test_native_postgres_settings_added_by_source_reader_are_rejected_without_repository_changes(): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        class_exists(Tests\TestCase::class);
        $previous = Illuminate\Support\Env::getRepository();
        $reads = 0;
        $outcome = 'UNEXPECTED_ACCEPTANCE';
        try {
            new Tests\ConnectivityTestEnvironment(static function () use (&$reads): string {
                $reads++;
                putenv('PGHOSTADDR=synthetic-only');
                return syntheticConnectivitySource();
            }, ['host' => '127.0.0.1', 'port' => '55432', 'username' => 'shade_erp_test']);
        } catch (RuntimeException $exception) { $outcome = $exception->getMessage(); }
        echo json_encode([$outcome, $reads, Illuminate\Support\Env::getRepository() === $previous,
            getenv('PGHOSTADDR') === 'synthetic-only'], JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame(['Connectivity native PostgreSQL environment rejected.', 1, true, true],
            json_decode($this->runIsolatedCode($code), true, flags: JSON_THROW_ON_ERROR));
    }

    #[DataProvider('invalidConnectivitySources')]
    public function test_invalid_connectivity_source_fails_without_ambient_fallback(string $scenario): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        class_exists(Tests\TestCase::class);
        $previous = Illuminate\Support\Env::getRepository();
        $reads = 0;
        $reader = static function () use (&$reads, $argv): string|false {
            $reads++;
            $source = syntheticConnectivitySource();
            if (str_starts_with($argv[1], 'missing:')) {
                return preg_replace('/^'.substr($argv[1], 8).'=.*\n/m', '', $source);
            }
            return match ($argv[1]) {
                'absent' => false,
                'empty' => '',
                'unreadable' => throw new RuntimeException('synthetic-private-detail'),
                'oversized' => str_repeat('x', 65537),
                'duplicate' => $source."DB_PORT=55432\n",
                'unknown' => $source."PGSERVICE=synthetic\n",
                'interpolation' => str_replace('synthetic-test-only', '${DB_PASSWORD}', $source),
                'invalid-syntax' => $source."INVALID LINE\n",
                'control-character' => str_replace('synthetic-test-only', "synthetic\0value", $source),
                'blank-port' => str_replace('DB_PORT=55432', 'DB_PORT=', $source),
                'production-port' => str_replace('55432', '5432', $source),
                'unexpected-port' => str_replace('55432', '55433', $source),
                'unexpected-host' => str_replace('127.0.0.1', 'synthetic.invalid', $source),
                'unexpected-user' => str_replace('DB_USERNAME=shade_erp_test', 'DB_USERNAME=synthetic_other', $source),
                'unexpected-database' => str_replace('DB_DATABASE=shade_erp_test', 'DB_DATABASE=synthetic_other', $source),
                'url' => str_replace('DB_URL=', 'DB_URL=pgsql://synthetic.invalid/other', $source),
                'blank-password' => str_replace('synthetic-test-only', '', $source),
                'wrong-environment' => str_replace('APP_ENV=testing', 'APP_ENV=production', $source),
                'application-key' => $source."APP_KEY=synthetic-development-key\n",
            };
        };
        $outcome = 'UNEXPECTED_ACCEPTANCE';
        $unchained = false;
        try {
            new Tests\ConnectivityTestEnvironment($reader,
                ['host' => '127.0.0.1', 'port' => '55432', 'username' => 'shade_erp_test']);
        } catch (RuntimeException $exception) {
            $outcome = $exception->getMessage();
            $unchained = $exception->getPrevious() === null;
        }
        echo json_encode([$outcome, $reads, $unchained,
            Illuminate\Support\Env::getRepository() === $previous], JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame(['Connectivity test-only configuration source rejected.', 1, true, true],
            json_decode($this->runIsolatedCode($code, [$scenario]), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{string}> */
    public static function invalidConnectivitySources(): array
    {
        $cases = [];
        foreach (['absent', 'empty', 'unreadable', 'oversized', 'duplicate', 'unknown',
            'interpolation', 'invalid-syntax', 'control-character', 'blank-port', 'production-port',
            'unexpected-port', 'unexpected-host', 'unexpected-user', 'unexpected-database',
            'url', 'blank-password', 'wrong-environment', 'application-key'] as $scenario) {
            $cases[$scenario] = [$scenario];
        }
        foreach (['APP_ENV', 'DB_CONNECTION', 'DB_URL', 'DB_HOST', 'DB_PORT', 'DB_DATABASE',
            'DB_USERNAME', 'DB_PASSWORD', 'DB_CHARSET', 'DB_TIMEZONE', 'DB_SSLMODE'] as $key) {
            $cases['missing '.$key] = ['missing:'.$key];
        }

        return $cases;
    }

    #[DataProvider('environmentSources')]
    public function test_connectivity_boot_uses_only_synthetic_source_and_never_environment_file_loader(string $source): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        foreach (['DB_HOST' => 'synthetic-development-host', 'DB_PORT' => '5432',
            'DB_USERNAME' => 'synthetic-development-user', 'DB_PASSWORD' => 'synthetic-development-password',
            'DB_URL' => 'pgsql://synthetic.invalid/development',
            'APP_KEY' => 'synthetic-development-key'] as $name => $value) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
            if (in_array($argv[1], ['server', 'all'], true)) { $_SERVER[$name] = $value; }
            if (in_array($argv[1], ['env', 'all'], true)) { $_ENV[$name] = $value; }
            if (in_array($argv[1], ['getenv', 'all'], true)) { putenv($name.'='.$value); }
        }
        $configuration = (new PHPUnit\TextUI\XmlConfiguration\Loader)->load('phpunit.xml');
        (new PHPUnit\TextUI\Configuration\PhpHandler)->handle($configuration->php());
        putenv('SHADE_ERP_RUN_DB_TESTS=1');
        putenv('SHADE_ERP_TEST_HOST=127.0.0.1');
        putenv('SHADE_ERP_TEST_PORT=55432');
        putenv('SHADE_ERP_TEST_USER=shade_erp_test');
        $previous = Illuminate\Support\Env::getRepository();
        $app = new class(getcwd()) extends Illuminate\Foundation\Application {
            public int $fileSelections = 0;
            public function environmentPath(): string {
                $this->fileSelections++;
                throw new RuntimeException('No environment-file selection is permitted.');
            }
        };
        $test = new Tests\Feature\DatabaseConnectivityTest('test_testing_connection_uses_postgresql');
        installSyntheticConnectivityEnvironment($test);
        (new ReflectionMethod(Tests\TestCase::class, 'installTestSafety'))->invoke($test, $app);
        $app->bootstrapWith([Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class,
            Illuminate\Foundation\Bootstrap\LoadConfiguration::class]);
        $connection = $app['config']->get('database.connections.pgsql');
        Illuminate\Support\Env::getRepository()->set('DB_PASSWORD', 'synthetic-mutation');
        $checks = [$app->environment() === 'testing', $app->fileSelections === 0,
            $connection['host'] === '127.0.0.1', $connection['port'] === '55432',
            $connection['database'] === 'shade_erp_test', $connection['username'] === 'shade_erp_test',
            $connection['password'] === 'synthetic-test-only', $connection['url'] === '',
            env('DB_PASSWORD') === 'synthetic-test-only', env('PGPASSWORD') === null,
            $app['config']->get('app.key') === str_repeat('0', 32),
            $app['config']->get('logging.default') === 'null'];
        (new ReflectionMethod(Tests\TestCase::class, 'restoreDefaultTestEnvironment'))->invoke($test);
        $checks[] = Illuminate\Support\Env::getRepository() === $previous;
        echo json_encode($checks, JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame(array_fill(0, 13, true),
            json_decode($this->runIsolatedCode($code, [$source]), true, flags: JSON_THROW_ON_ERROR));
    }

    #[DataProvider('environmentSources')]
    public function test_connectivity_cache_override_is_rejected_before_source_read(string $source): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        class_exists(Tests\TestCase::class);
        if (in_array($argv[1], ['server', 'all'], true)) { $_SERVER['APP_CONFIG_CACHE'] = 'synthetic-cache'; }
        if (in_array($argv[1], ['env', 'all'], true)) { $_ENV['APP_CONFIG_CACHE'] = 'synthetic-cache'; }
        if (in_array($argv[1], ['getenv', 'all'], true)) { putenv('APP_CONFIG_CACHE=synthetic-cache'); }
        $reads = 0;
        $outcome = 'UNEXPECTED_ACCEPTANCE';
        try {
            new Tests\ConnectivityTestEnvironment(static function () use (&$reads): string {
                $reads++;
                return syntheticConnectivitySource();
            }, ['host' => '127.0.0.1', 'port' => '55432', 'username' => 'shade_erp_test']);
        } catch (RuntimeException $exception) { $outcome = $exception->getMessage(); }
        echo json_encode([$outcome, $reads], JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame(['Test safety refuses cached Laravel configuration.', 0],
            json_decode($this->runIsolatedCode($code, [$source]), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_connectivity_snapshot_rejects_password_mutation_and_repository_replacement(): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        class_exists(Tests\TestCase::class);
        $previous = Illuminate\Support\Env::getRepository();
        $environment = new Tests\ConnectivityTestEnvironment(static fn (): string => syntheticConnectivitySource(),
            ['host' => '127.0.0.1', 'port' => '55432', 'username' => 'shade_erp_test']);
        $connection = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
        $environment->assertConnection($connection);
        $connection['password'] = 'synthetic-replacement';
        $results = [];
        try { $environment->assertConnection($connection); }
        catch (RuntimeException $exception) { $results[] = $exception->getMessage(); }
        Illuminate\Support\Env::disablePutenv();
        try { $environment->assertActive(); }
        catch (RuntimeException $exception) { $results[] = $exception->getMessage(); }
        $environment->restore();
        $environment->restore();
        $results[] = Illuminate\Support\Env::getRepository() === $previous;
        try { $environment->assertActive(); }
        catch (RuntimeException $exception) { $results[] = $exception->getMessage(); }
        echo json_encode($results, JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame([
            'Connectivity configuration differs from its test-only source.',
            'Connectivity test environment boundary was replaced.', true,
            'Connectivity test environment boundary was replaced.',
        ], json_decode($this->runIsolatedCode($code, [json_encode(self::syntheticConnection(), JSON_THROW_ON_ERROR)]), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_connectivity_installation_without_source_snapshot_is_rejected(): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        putenv('SHADE_ERP_RUN_DB_TESTS=1');
        $test = new Tests\Feature\DatabaseConnectivityTest('test_testing_connection_uses_postgresql');
        $app = new Illuminate\Foundation\Application(getcwd());
        $outcome = 'UNEXPECTED_ACCEPTANCE';
        try {
            (new ReflectionMethod(Tests\TestCase::class, 'installTestSafety'))->invoke($test, $app);
        } catch (RuntimeException $exception) { $outcome = $exception->getMessage(); }
        echo $outcome;
        PHP;

        $this->assertSame('Connectivity tests require an explicit test-only configuration source.', $this->runIsolatedCode($code));
    }

    #[DataProvider('literalConnectivityPasswords')]
    public function test_connectivity_password_remains_literal_through_laravel_environment_conversion(string $password): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        class_exists(Tests\TestCase::class);
        $previous = Illuminate\Support\Env::getRepository();
        $environment = new Tests\ConnectivityTestEnvironment(
            static fn (): string => str_replace('synthetic-test-only', $argv[1], syntheticConnectivitySource()),
            ['host' => '127.0.0.1', 'port' => '55432', 'username' => 'shade_erp_test']);
        $literal = env('DB_PASSWORD') === $argv[1];
        $environment->restore();
        echo json_encode([$literal, Illuminate\Support\Env::getRepository() === $previous], JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame([true, true], json_decode($this->runIsolatedCode($code, [$password]), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{string}> */
    public static function literalConnectivityPasswords(): array
    {
        return ['literal null' => ['null'], 'literal true' => ['true'], 'literal empty' => ['empty']];
    }

    #[DataProvider('environmentSources')]
    public function test_default_boot_ignores_environment_files_and_inherited_credentials(string $source): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        foreach ([
            'DB_HOST' => 'synthetic-development-host', 'DB_PORT' => '5432',
            'DB_USERNAME' => 'synthetic-development-user', 'DB_PASSWORD' => 'synthetic-development-password',
            'DB_URL' => 'pgsql://synthetic.invalid/development', 'DB_DATABASE' => 'synthetic-development',
            'DATABASE_URL' => 'pgsql://synthetic.invalid/alternate', 'PGPASSWORD' => 'synthetic-pg-password',
            'REDIS_URL' => 'redis://synthetic.invalid', 'APP_KEY' => 'synthetic-development-key',
            'SHADE_ERP_RUN_DB_TESTS' => '1',
        ] as $name => $value) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
            if (in_array($argv[1], ['server', 'all'], true)) {
                $_SERVER[$name] = $value;
            }
            if (in_array($argv[1], ['env', 'all'], true)) {
                $_ENV[$name] = $value;
            }
            if (in_array($argv[1], ['getenv', 'all'], true)) {
                putenv($name.'='.$value);
            }
        }
        $configuration = (new PHPUnit\TextUI\XmlConfiguration\Loader)->load('phpunit.xml');
        (new PHPUnit\TextUI\Configuration\PhpHandler)->handle($configuration->php());
        $previous = Illuminate\Support\Env::getRepository();
        $app = new class(getcwd()) extends Illuminate\Foundation\Application {
            public function environmentPath(): string {
                throw new RuntimeException('Environment files must never be probed or loaded.');
            }
        };
        $test = new class('unused') extends Tests\TestCase {
            public function protect(Illuminate\Foundation\Application $app): void {
                $this->installTestSafety($app);
            }
        };
        $test->protect($app);
        $app->bootstrapWith([
            Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class,
            Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
        ]);
        $connection = $app['config']->get('database.connections.pgsql');
        Illuminate\Support\Env::getRepository()->set('DB_PASSWORD', 'synthetic-mutation');
        Illuminate\Support\Env::getRepository()->clear('APP_ENV');
        $checks = [
            $app->environment() === 'testing',
            $connection['database'] === 'shade_erp_test',
            $connection['url'] === '',
            $connection['host'] === '' && $connection['port'] === '',
            $connection['username'] === '' && $connection['password'] === '',
            $app['config']->get('app.key') === str_repeat('0', 32),
            env('DATABASE_URL') === null && env('PGPASSWORD') === null,
            env('REDIS_URL') === null && env('SHADE_ERP_RUN_DB_TESTS') === null,
            env('DB_PASSWORD') === '',
            env('APP_ENV') === 'testing',
        ];
        (new ReflectionMethod(Tests\TestCase::class, 'restoreDefaultTestEnvironment'))->invoke($test);
        $checks[] = Illuminate\Support\Env::getRepository() === $previous;
        echo json_encode($checks, JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame(array_fill(0, 11, true), json_decode($this->runIsolatedCode($code, [$source]), true, flags: JSON_THROW_ON_ERROR));
    }

    #[DataProvider('invalidDefaultEnvironment')]
    public function test_missing_or_invalid_default_configuration_is_rejected(string $name, ?string $value): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        $configuration = (new PHPUnit\TextUI\XmlConfiguration\Loader)->load('phpunit.xml');
        (new PHPUnit\TextUI\Configuration\PhpHandler)->handle($configuration->php());
        $name = $argv[1];
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);
        if ($argv[2] !== 'missing') {
            $_SERVER[$name] = $_ENV[$name] = $argv[2];
            putenv($name.'='.$argv[2]);
        }
        $test = new class('unused') extends Tests\TestCase {};
        try {
            $test->createApplication();
            echo 'UNEXPECTED_BOOT';
        } catch (RuntimeException $exception) {
            echo $exception->getMessage();
        }
        PHP;

        $this->assertSame(
            'Default tests require the explicit PHPUnit testing configuration.',
            $this->runIsolatedCode($code, [$name, $value ?? 'missing']),
        );
    }

    /** @return array<string, array{string, string|null}> */
    public static function invalidDefaultEnvironment(): array
    {
        return [
            'missing environment' => ['APP_ENV', null],
            'production environment' => ['APP_ENV', 'production'],
            'missing connection' => ['DB_CONNECTION', null],
            'wrong connection' => ['DB_CONNECTION', 'sqlite'],
            'missing database' => ['DB_DATABASE', null],
            'development database' => ['DB_DATABASE', 'synthetic-development'],
            'missing URL boundary' => ['DB_URL', null],
            'development URL' => ['DB_URL', 'pgsql://synthetic.invalid/development'],
        ];
    }

    public function test_replaced_default_environment_is_rejected_before_configuration_loading(): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        $test = new class('unused') extends Tests\TestCase {
            public function protect(Illuminate\Foundation\Application $app): void {
                $this->installTestSafety($app);
            }
        };
        $app = new Illuminate\Foundation\Application(getcwd());
        $test->protect($app);
        Illuminate\Support\Env::disablePutenv();
        try {
            $app->bootstrapWith([Illuminate\Foundation\Bootstrap\LoadConfiguration::class]);
            echo 'UNEXPECTED_BOOT';
        } catch (RuntimeException $exception) {
            echo $exception->getMessage();
        }
        PHP;

        $this->assertSame('Default test environment boundary was replaced.', $this->runIsolatedCode($code));
    }

    public function test_cache_file_is_rejected_even_after_a_negative_cache_result_was_memoized(): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        $app = new class(getcwd()) extends Illuminate\Foundation\Application {
            public function getCachedConfigPath(): string {
                return getcwd().'/tests/TestCase.php';
            }
        };
        $app->instance('config_loaded_from_cache', false);
        $test = new class('unused') extends Tests\TestCase {
            public function protect(Illuminate\Foundation\Application $app): void {
                $this->installTestSafety($app);
            }
        };
        try {
            $test->protect($app);
            echo 'UNEXPECTED_BOOT';
        } catch (RuntimeException $exception) {
            echo $exception->getMessage();
        }
        PHP;

        $this->assertSame('Test safety refuses cached Laravel configuration.', $this->runIsolatedCode($code));
    }

    public function test_default_environment_is_restored_when_application_creation_fails(): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        $previous = Illuminate\Support\Env::getRepository();
        $test = new class('unused') extends Tests\TestCase {
            protected function installTestSafety(Illuminate\Foundation\Application $app): void {
                parent::installTestSafety($app);
                throw new RuntimeException('Synthetic bootstrap failure.');
            }
        };
        try {
            $test->createApplication();
            echo 'UNEXPECTED_BOOT';
        } catch (RuntimeException $exception) {
            echo json_encode([
                $exception->getMessage() === 'Synthetic bootstrap failure.',
                Illuminate\Support\Env::getRepository() === $previous,
            ], JSON_THROW_ON_ERROR);
        }
        PHP;

        $this->assertSame([true, true], json_decode($this->runIsolatedCode($code), true, flags: JSON_THROW_ON_ERROR));
    }

    #[DataProvider('environmentSources')]
    public function test_phpunit_configuration_overrides_inherited_database_settings(string $source): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';

        $inherited = [
            'APP_ENV' => 'production',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => 'unintended_database',
            'DB_URL' => 'pgsql://127.0.0.1/unintended_database',
            'SESSION_DRIVER' => 'database',
            'CACHE_STORE' => 'redis',
            'MAIL_MAILER' => 'smtp',
            'QUEUE_CONNECTION' => 'database',
        ];

        foreach ($inherited as $name => $value) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);

            if (in_array($argv[1], ['server', 'all'], true)) {
                $_SERVER[$name] = $value;
            }
            if (in_array($argv[1], ['env', 'all'], true)) {
                $_ENV[$name] = $value;
            }
            if (in_array($argv[1], ['getenv', 'all'], true)) {
                putenv($name.'='.$value);
            }
        }

        $configuration = (new PHPUnit\TextUI\XmlConfiguration\Loader)->load('phpunit.xml');
        (new PHPUnit\TextUI\Configuration\PhpHandler)->handle($configuration->php());

        $app = new Illuminate\Foundation\Application(getcwd());
        if ($app->configurationIsCached()) {
            throw new RuntimeException('Isolation regression requires uncached configuration.');
        }

        // Load configuration only: no environment files, providers, database manager or PDO.
        (new Illuminate\Foundation\Bootstrap\LoadConfiguration)->bootstrap($app);
        $config = $app->make('config');
        $connection = $config->get('database.connections.pgsql');
        $resolved = (new Illuminate\Database\ConfigurationUrlParser)->parseConfiguration($connection);

        echo json_encode([
            'environment' => $app->environment(),
            'default_connection' => $config->get('database.default'),
            'url' => $connection['url'],
            'resolved_driver' => $resolved['driver'],
            'resolved_database' => $resolved['database'],
            'session' => $config->get('session.driver'),
            'cache' => $config->get('cache.default'),
            'mail' => $config->get('mail.default'),
            'queue' => $config->get('queue.default'),
        ], JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame([
            'environment' => 'testing',
            'default_connection' => 'pgsql',
            'url' => '',
            'resolved_driver' => 'pgsql',
            'resolved_database' => 'shade_erp_test',
            'session' => 'array',
            'cache' => 'array',
            'mail' => 'array',
            'queue' => 'sync',
        ], json_decode($this->runIsolatedCode($code, [$source]), true, flags: JSON_THROW_ON_ERROR));
    }

    #[DataProvider('deniedConnections')]
    public function test_ordinary_tests_deny_database_access_despite_inherited_opt_in(string $operation): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        putenv('SHADE_ERP_RUN_DB_TESTS=1');
        $configuration = (new PHPUnit\TextUI\XmlConfiguration\Loader)->load('phpunit.xml');
        (new PHPUnit\TextUI\Configuration\PhpHandler)->handle($configuration->php());
        $app = new Illuminate\Foundation\Application(getcwd());
        $test = new class('unused') extends Tests\TestCase {
            public function protect(Illuminate\Foundation\Application $app): void {
                $this->installTestSafety($app);
            }
        };
        $test->protect($app);
        $app->bootstrapWith([Illuminate\Foundation\Bootstrap\LoadConfiguration::class]);
        // An unsupported driver ensures even a broken guard cannot reach PDO.
        $connection = ['driver' => 'no_real_database_driver'];
        $app['config']->set('database.connections', ['pgsql' => $connection, 'named' => $connection]);
        (new Illuminate\Database\DatabaseServiceProvider($app))->register();
        try {
            match ($argv[1]) {
                'default' => $app->make('db')->connection(),
                'named' => $app->make('db')->connection('named'),
                'dynamic' => $app->make('db')->build($connection),
                'factory' => $app->make('db.factory')->make($connection),
                'connect-using' => $app->make('db')->connectUsing('pgsql', $connection),
                'reconnect' => $app->make('db')->reconnect(),
                'connector' => $app->make('db.factory')->createConnector($connection),
            };
            echo 'UNEXPECTED_ACCESS';
        } catch (RuntimeException $exception) {
            echo $exception->getMessage();
        }
        PHP;

        $this->assertSame('Database access is forbidden in ordinary tests.', $this->runIsolatedCode($code, [$operation]));
    }

    /** @return array<string, array{string}> */
    public static function deniedConnections(): array
    {
        return [
            'default' => ['default'],
            'named' => ['named'],
            'dynamic' => ['dynamic'],
            'factory' => ['factory'],
            'connect-using' => ['connect-using'],
            'reconnect' => ['reconnect'],
            'connector' => ['connector'],
        ];
    }

    public function test_cached_configuration_is_refused_without_being_loaded_or_deleted(): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        $app = new class(getcwd()) extends Illuminate\Foundation\Application {
            public function getCachedConfigPath(): string {
                return getcwd().'/tests/TestCase.php';
            }
        };
        $path = $app->getCachedConfigPath();
        $before = hash_file('sha256', $path);
        $test = new class('unused') extends Tests\TestCase {
            public function protect(Illuminate\Foundation\Application $app): void {
                $this->installTestSafety($app);
            }
        };
        try {
            $test->protect($app);
            echo 'UNEXPECTED_BOOT';
        } catch (RuntimeException $exception) {
            echo json_encode([$exception->getMessage(), is_file($path), $before === hash_file('sha256', $path)]);
        }
        PHP;

        $this->assertSame([
            'Test safety refuses cached Laravel configuration.', true, true,
        ], json_decode($this->runIsolatedCode($code), true, flags: JSON_THROW_ON_ERROR));
    }

    #[DataProvider('alternateConfigurationSources')]
    public function test_alternate_configuration_is_rejected_without_invoking_or_removing_callback(string $lane, string $timing): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        putenv('SHADE_ERP_RUN_DB_TESTS=1');
        putenv('SHADE_ERP_TEST_HOST=127.0.0.1');
        putenv('SHADE_ERP_TEST_PORT=55432');
        putenv('SHADE_ERP_TEST_USER=shade_erp_test');
        $calls = 0;
        $providerBoots = 0;
        $connection = json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR);
        $callback = static function () use (&$calls, $connection): array {
            $calls++;
            return ['app' => ['env' => 'testing', 'timezone' => 'Asia/Dhaka'],
                'database' => ['default' => 'pgsql', 'connections' => ['pgsql' => $connection]]];
        };
        $app = new Illuminate\Foundation\Application(getcwd());
        $test = $argv[1] === 'connectivity'
            ? new Tests\Feature\DatabaseConnectivityTest('test_testing_connection_uses_postgresql')
            : new class('unused') extends Tests\TestCase {};
        if ($argv[2] === 'before-installation') {
            Illuminate\Foundation\Bootstrap\LoadConfiguration::alwaysUse($callback);
        }
        installSyntheticConnectivityEnvironment($test);
        (new ReflectionMethod(Tests\TestCase::class, 'installTestSafety'))->invoke($test, $app);
        if ($argv[2] === 'before-loading') {
            $app->beforeBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
                static function () use ($callback): void {
                    Illuminate\Foundation\Bootstrap\LoadConfiguration::alwaysUse($callback);
                });
        }
        $app->booting(static function () use (&$providerBoots): void { $providerBoots++; });
        $outcome = 'UNEXPECTED_BOOT';
        try {
            $app->bootstrapWith([Illuminate\Foundation\Bootstrap\LoadConfiguration::class]);
            $app->boot();
        } catch (RuntimeException $exception) {
            $outcome = $exception->getMessage();
        }
        $registry = new ReflectionProperty(Illuminate\Foundation\Bootstrap\LoadConfiguration::class, 'alwaysUseConfig');
        echo json_encode([$outcome, $calls, $providerBoots, $registry->getValue() === $callback], JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame([
            'Test safety refuses alternate configuration sources.', 0, 0, true,
        ], json_decode($this->runIsolatedCode($code, [
            $lane, $timing, json_encode(self::syntheticConnection(), JSON_THROW_ON_ERROR),
        ]), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{string, string}> */
    public static function alternateConfigurationSources(): array
    {
        $cases = [];
        foreach (['default', 'connectivity'] as $lane) {
            foreach (['before-installation', 'before-loading'] as $timing) {
                $cases[$lane.' '.$timing] = [$lane, $timing];
            }
        }

        return $cases;
    }

    #[DataProvider('configurationOriginScenarios')]
    public function test_configuration_origin_is_rechecked_after_loading(string $lane, bool $markCached): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        putenv('SHADE_ERP_RUN_DB_TESTS=1');
        putenv('SHADE_ERP_TEST_HOST=127.0.0.1');
        putenv('SHADE_ERP_TEST_PORT=55432');
        putenv('SHADE_ERP_TEST_USER=shade_erp_test');
        $app = new Illuminate\Foundation\Application(getcwd());
        $providerBoots = 0;
        $configurationCallbacks = 0;
        $markCached = $argv[2] === 'cached';
        $app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
            static function ($app) use ($markCached, &$configurationCallbacks): void {
                $configurationCallbacks++;
                if ($markCached) {
                    $app->instance('config_loaded_from_cache', true);
                }
            });
        $test = $argv[1] === 'connectivity'
            ? new Tests\Feature\DatabaseConnectivityTest('test_testing_connection_uses_postgresql')
            : new class('unused') extends Tests\TestCase {};
        installSyntheticConnectivityEnvironment($test);
        (new ReflectionMethod(Tests\TestCase::class, 'installTestSafety'))->invoke($test, $app);
        $app->booting(static function () use (&$providerBoots): void { $providerBoots++; });
        $outcome = 'SOURCE_CONFIGURATION';
        try {
            $app->bootstrapWith([Illuminate\Foundation\Bootstrap\LoadConfiguration::class]);
            $app->boot();
        } catch (RuntimeException $exception) {
            $outcome = $exception->getMessage();
        }
        echo json_encode([$outcome, $configurationCallbacks, $providerBoots,
            $app->configurationIsCached()], JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame([
            $markCached ? 'Test safety refuses cached Laravel configuration.' : 'SOURCE_CONFIGURATION',
            1, $markCached ? 0 : 1, $markCached,
        ], json_decode($this->runIsolatedCode($code, [$lane, $markCached ? 'cached' : 'source']), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{string, bool}> */
    public static function configurationOriginScenarios(): array
    {
        return [
            'default rejects cached origin' => ['default', true],
            'connectivity rejects cached origin' => ['connectivity', true],
            'default accepts source configuration' => ['default', false],
            'connectivity accepts synthetic source configuration' => ['connectivity', false],
        ];
    }

    public function test_direct_integration_invocation_without_opt_in_skips_before_application_boot(): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        putenv('SHADE_ERP_RUN_DB_TESTS');
        putenv('APP_CONFIG_CACHE='.getcwd().'/tests/TestCase.php');
        $subscriber = new class implements PHPUnit\Event\Test\SkippedSubscriber {
            public int $skipped = 0;
            public function notify(PHPUnit\Event\Test\Skipped $event): void { $this->skipped++; }
        };
        PHPUnit\Event\Facade::instance()->registerSubscriber($subscriber);
        ob_start();
        $exitCode = (new PHPUnit\TextUI\Application)->run([
            'phpunit', '--configuration', 'phpunit.xml', '--do-not-cache-result', '--colors=never',
            'tests/Feature/DatabaseConnectivityTest.php',
        ]);
        ob_end_clean();
        echo json_encode([$exitCode, $subscriber->skipped], JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame([0, 1], json_decode($this->runIsolatedCode($code), true, flags: JSON_THROW_ON_ERROR));
    }

    #[DataProvider('missingTargetVariables')]
    public function test_integration_with_missing_target_is_rejected_before_provider_boot(string $variable, string $value): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        putenv('SHADE_ERP_RUN_DB_TESTS=1');
        putenv('SHADE_ERP_TEST_HOST=127.0.0.1');
        putenv('SHADE_ERP_TEST_PORT=55432');
        putenv('SHADE_ERP_TEST_USER=shade_erp_test');
        putenv($argv[1].$argv[2]);
        $configuration = (new PHPUnit\TextUI\XmlConfiguration\Loader)->load('phpunit.xml');
        (new PHPUnit\TextUI\Configuration\PhpHandler)->handle($configuration->php());
        $app = new Illuminate\Foundation\Application(getcwd());
        $connection = json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR);
        $app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class, function ($app) use ($connection): void {
            $app['config']->set('database.connections.pgsql', $connection);
        });
        $test = new Tests\Feature\DatabaseConnectivityTest('test_testing_connection_uses_postgresql');
        installSyntheticConnectivityEnvironment($test);
        (new ReflectionMethod(Tests\TestCase::class, 'installTestSafety'))->invoke($test, $app);
        $providerBooted = false;
        $app->booting(function () use (&$providerBooted): void { $providerBooted = true; });
        try {
            $app->bootstrapWith([Illuminate\Foundation\Bootstrap\LoadConfiguration::class]);
            $app->boot();
            echo 'UNEXPECTED_BOOT';
        } catch (RuntimeException $exception) {
            echo json_encode([$exception->getMessage(), $providerBooted]);
        }
        PHP;

        $this->assertSame(['Database integration target rejected.', false], json_decode(
            $this->runIsolatedCode($code, [$variable, $value, json_encode(self::syntheticConnection(), JSON_THROW_ON_ERROR)]), true, flags: JSON_THROW_ON_ERROR,
        ));
    }

    /** @return array<string, array{string, string}> */
    public static function missingTargetVariables(): array
    {
        $cases = [];
        foreach (['SHADE_ERP_TEST_HOST', 'SHADE_ERP_TEST_PORT', 'SHADE_ERP_TEST_USER'] as $variable) {
            foreach (['unset' => '', 'empty' => '=', 'malformed' => '=invalid;value'] as $label => $value) {
                $cases[$variable.' '.$label] = [$variable, $value];
            }
        }

        return $cases;
    }

    public function test_valid_explicit_target_can_be_validated_without_connecting(): void
    {
        \Tests\TestCase::validateIntegrationTarget([
            'driver' => 'pgsql', 'url' => '', 'host' => '127.0.0.1', 'port' => '55432',
            'database' => 'shade_erp_test', 'username' => 'shade_erp_test',
            'password' => 'synthetic-test-only',
            'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public',
            'timezone' => 'Asia/Dhaka', 'sslmode' => 'prefer',
        ], ['host' => '127.0.0.1', 'port' => '55432', 'username' => 'shade_erp_test']);

        $this->addToAssertionCount(1);
    }

    #[DataProvider('invalidIntegrationTargets')]
    public function test_incomplete_or_mismatched_integration_targets_are_rejected(string $mutation): void
    {
        $expected = ['host' => '127.0.0.1', 'port' => '55432', 'username' => 'shade_erp_test'];
        $connection = [
            'driver' => 'pgsql', 'url' => '', 'host' => '127.0.0.1', 'port' => '55432',
            'database' => 'shade_erp_test', 'username' => 'shade_erp_test',
            'password' => 'synthetic-test-only',
            'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public',
            'timezone' => 'Asia/Dhaka', 'sslmode' => 'prefer',
        ];

        switch ($mutation) {
            case 'missing-host':
                unset($expected['host']);
                break;
            case 'missing-port':
                unset($expected['port']);
                break;
            case 'missing-user':
                unset($expected['username']);
                break;
            case 'host':
                $connection['host'] = '192.0.2.1';
                break;
            case 'port':
                $connection['port'] = '5432';
                break;
            case 'user':
                $connection['username'] = 'postgres';
                break;
            case 'database':
                $connection['database'] = 'unexpected_database';
                break;
            case 'url':
                $connection['url'] = 'synthetic-url-must-not-be-printed';
                break;
            case 'read':
                $connection['read'] = ['host' => '192.0.2.1'];
                break;
            case 'direct':
                $connection['connect_via_database'] = 'unexpected_database';
                break;
            case 'options':
                $connection['options'] = [];
                break;
            case 'dsn':
                $connection['host'] = '127.0.0.1;dbname=unexpected_database';
                break;
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Database integration target rejected.');

        \Tests\TestCase::validateIntegrationTarget($connection, $expected);
    }

    /** @return array<string, array{string}> */
    public static function invalidIntegrationTargets(): array
    {
        $cases = [];
        foreach (['missing-host', 'missing-port', 'missing-user', 'host', 'port', 'user', 'database', 'url', 'read', 'direct', 'options', 'dsn'] as $mutation) {
            $cases[$mutation] = [$mutation];
        }

        return $cases;
    }

    /**
     * @param  array<string, mixed>  $connectionChanges
     * @param  array<string, mixed>  $expectedChanges
     */
    #[DataProvider('unsafeTargetValues')]
    public function test_strict_target_policy_rejects_unsafe_values(array $connectionChanges, array $expectedChanges, mixed $name): void
    {
        $connection = array_replace(self::syntheticConnection(), $connectionChanges);
        $expected = array_replace([
            'host' => '127.0.0.1', 'port' => '55432', 'username' => 'shade_erp_test',
        ], $expectedChanges);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Database integration target rejected.');

        \Tests\TestCase::validateIntegrationTarget($connection, $expected, $name);
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, mixed}> */
    public static function unsafeTargetValues(): array
    {
        $cases = [
            'matching forbidden port' => [['port' => '5432'], ['port' => '5432'], 'pgsql'],
            'integer forbidden port' => [['port' => 5432], ['port' => '5432'], 'pgsql'],
            'matching application role' => [['username' => 'shade_erp'], ['username' => 'shade_erp'], 'pgsql'],
            'alternate name' => [[], [], 'other'],
            'empty name' => [[], [], ''],
            'embedded name' => [['name' => 'other'], [], 'pgsql'],
        ];
        foreach (['host', 'port', 'username'] as $key) {
            foreach ([null, false, '', [], 'invalid;value'] as $index => $value) {
                $cases['expected '.$key.' '.$index] = [[], [$key => $value], 'pgsql'];
            }
        }
        foreach (['0', '65536', '055432', '55432 ', '55432;dbname=other'] as $port) {
            $cases['invalid port '.$port] = [['port' => $port], ['port' => $port], 'pgsql'];
        }
        foreach ([
            'driver' => 'sqlite', 'url' => 'synthetic-url', 'host' => ['127.0.0.1'],
            'port' => [], 'database' => 'shade_erp', 'username' => 'other',
            'password' => '', 'charset' => 'other', 'prefix' => 'other',
            'prefix_indexes' => false, 'search_path' => 'other', 'timezone' => 'UTC',
            'sslmode' => 'prefer;host=other', 'read' => [], 'write' => [], 'direct' => [],
            'pooled' => true, 'connect_via_port' => 5432, 'connect_via_database' => 'other',
            'options' => [], 'server_options' => [], 'unknown' => true,
        ] as $key => $value) {
            $cases['connection '.$key] = [[$key => $value], [], 'pgsql'];
        }

        return $cases;
    }

    /** @return array<string, mixed> */
    private static function syntheticConnection(): array
    {
        return [
            'driver' => 'pgsql', 'url' => '', 'host' => '127.0.0.1', 'port' => '55432',
            'database' => 'shade_erp_test', 'username' => 'shade_erp_test',
            'password' => 'synthetic-test-only', 'charset' => 'utf8', 'prefix' => '',
            'prefix_indexes' => true, 'search_path' => 'public', 'timezone' => 'Asia/Dhaka',
            'sslmode' => 'prefer', 'name' => 'pgsql',
        ];
    }

    /** @param array<int, mixed> $arguments */
    #[DataProvider('rejectedConnectivityOperations')]
    public function test_connectivity_sql_policy_rejects_before_pdo_or_callback_execution(string $method, array $arguments): void
    {
        class_exists(\Tests\TestCase::class);
        $pdoAttempts = 0;
        $callbackCalls = 0;
        $connection = new GuardedTestPostgresConnection(
            static function () use (&$pdoAttempts): \PDO {
                $pdoAttempts++;
                throw new \RuntimeException('Unexpected synthetic PDO resolution.');
            },
            'shade_erp_test', '', self::syntheticConnection(),
            static function (mixed $config, mixed $name): void {},
            new \stdClass,
        );

        try {
            if ($method === 'run') {
                $callback = static function () use (&$callbackCalls): never {
                    $callbackCalls++;
                    throw new \RuntimeException('Unexpected synthetic query callback.');
                };
                (new \ReflectionMethod($connection, 'run'))->invokeArgs($connection, [...$arguments, $callback]);
            } else {
                $result = $connection->{$method}(...$arguments);
                if ($result instanceof \Generator) {
                    iterator_to_array($result);
                }
            }
            $this->fail('Connectivity SQL policy unexpectedly allowed an operation.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Connectivity SQL policy rejected the operation.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertSame(0, $pdoAttempts);
        $this->assertSame(0, $callbackCalls);
    }

    /** @return array<string, array{string, array<int, mixed>}> */
    public static function rejectedConnectivityOperations(): array
    {
        $cases = [];
        $queries = [
            'unknown read' => 'SELECT 2 AS ready',
            'write' => 'DELETE FROM synthetic_table',
            'DDL' => 'DROP TABLE synthetic_table',
            'begin' => 'BEGIN',
            'commit' => 'COMMIT',
            'rollback' => 'ROLLBACK',
            'role change' => 'SET ROLE synthetic_role',
            'multiple statements' => 'SELECT 1 AS ready; DELETE FROM synthetic_table',
            'multiple reads' => 'SELECT 1 AS ready; SHOW TIME ZONE',
            'comment' => 'SELECT 1 AS ready -- synthetic comment',
            'semicolon' => 'SELECT 1 AS ready;',
            'whitespace' => ' SELECT 1 AS ready',
            'case change' => 'select 1 as ready',
            'null byte' => "SELECT 1 AS ready\0",
            'null query' => null,
            'boolean query' => true,
            'array query' => [],
        ];
        foreach (['select', 'selectOne', 'scalar', 'selectFromWriteConnection', 'selectResultSets', 'cursor',
            'statement', 'affectingStatement', 'insert', 'update', 'delete', 'unprepared', 'run'] as $method) {
            foreach ($queries as $label => $query) {
                $arguments = $method === 'unprepared' ? [$query] : [$query, []];
                $cases[$method.' '.$label] = [$method, $arguments];
            }
        }

        foreach (['statement', 'affectingStatement', 'insert', 'update', 'delete', 'unprepared',
            'selectFromWriteConnection', 'selectResultSets', 'cursor'] as $method) {
            foreach (['SELECT 1 AS ready', 'SHOW TIME ZONE'] as $query) {
                $cases[$method.' approved SQL on forbidden API '.$query] = [$method, [$query]];
            }
        }
        foreach (['select', 'selectOne', 'scalar', 'run'] as $method) {
            foreach ([[1], ['synthetic' => 1], null, false, ''] as $index => $bindings) {
                $cases[$method.' bindings '.$index] = [$method, ['SELECT 1 AS ready', $bindings]];
            }
        }
        foreach (['select', 'selectOne', 'scalar'] as $method) {
            foreach ([false, 0, 1, 'true', null] as $index => $useReadPdo) {
                $cases[$method.' read option '.$index] = [$method, ['SELECT 1 AS ready', [], $useReadPdo]];
            }
        }
        foreach ([[\PDO::FETCH_ASSOC], [\PDO::FETCH_COLUMN, 0], [\PDO::FETCH_CLASS, \stdClass::class]] as $index => $fetchUsing) {
            $cases['fetch options '.$index] = ['select', ['SELECT 1 AS ready', [], true, $fetchUsing]];
        }

        return $cases;
    }

    public function test_connectivity_bindings_are_rejected_before_statement_callbacks(): void
    {
        class_exists(\Tests\TestCase::class);
        $connection = new GuardedTestPostgresConnection(
            static function (): never {
                throw new \RuntimeException('Unexpected PDO resolution.');
            },
            'shade_erp_test', '', self::syntheticConnection(),
            static function (mixed $config, mixed $name): void {},
            new \stdClass,
        );
        $statement = new class
        {
            public int $bindings = 0;

            public function bindValue(mixed ...$arguments): bool
            {
                $this->bindings++;

                return true;
            }
        };

        try {
            $connection->bindValues($statement, [1]);
            $this->fail('Unexpected connectivity binding.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Connectivity SQL policy rejected the operation.', $exception->getMessage());
        }
        $this->assertSame(0, $statement->bindings);
    }

    #[DataProvider('rejectedConnectivitySchemaOperations')]
    public function test_connectivity_schema_operations_reject_before_external_process_creation(string $operation): void
    {
        class_exists(\Tests\TestCase::class);
        $pdoAttempts = 0;
        $processAttempts = 0;
        $connection = new GuardedTestPostgresConnection(
            static function () use (&$pdoAttempts): \PDO {
                $pdoAttempts++;
                throw new \RuntimeException('Unexpected synthetic PDO resolution.');
            },
            'shade_erp_test', '', self::syntheticConnection(),
            static function (mixed $config, mixed $name): void {},
            new \stdClass,
        );
        $processFactory = static function (mixed ...$arguments) use (&$processAttempts): never {
            $processAttempts++;
            throw new \RuntimeException('External process creation was intercepted.');
        };

        try {
            if ($operation === 'builder') {
                $connection->getSchemaBuilder();
            } elseif ($operation === 'builder-drop') {
                $connection->getSchemaBuilder()->drop('synthetic_table');
            } else {
                $state = $connection->getSchemaState(null, $processFactory);
                if ($operation === 'dump') {
                    $state->withMigrationTable(null)->dump($connection, 'synthetic-never-created.dump');
                } elseif ($operation === 'load-sql') {
                    $state->load('synthetic-never-read.sql');
                } elseif ($operation === 'load-dump') {
                    $state->load('synthetic-never-read.dump');
                }
            }
            $this->fail('Connectivity schema operation unexpectedly allowed.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Schema operations are forbidden on the connectivity connection.', $exception->getMessage());
        }

        $this->assertSame(0, $pdoAttempts);
        $this->assertSame(0, $processAttempts);
    }

    /** @return array<string, array{string}> */
    public static function rejectedConnectivitySchemaOperations(): array
    {
        return [
            'schema builder' => ['builder'],
            'schema builder drop' => ['builder-drop'],
            'schema state' => ['state'],
            'schema dump' => ['dump'],
            'SQL schema load' => ['load-sql'],
            'archive schema load' => ['load-dump'],
        ];
    }

    #[DataProvider('guardedMacroOperations')]
    public function test_guarded_macros_are_inert_without_changing_parent_registries(string $operation, string $parentClass, string $registrationStage, bool $revoke, bool $replace): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        class MacroBoundaryPdoDouble extends PDO {
            public function __construct(private stdClass $state) {}
            public function prepare(string $query, array $options = []): PDOStatement|false {
                $this->state->prepares++;
                return new MacroBoundaryStatementDouble($this->state);
            }
        }
        class MacroBoundaryStatementDouble extends PDOStatement {
            public function __construct(private stdClass $state) {}
            public function execute(?array $params = null): bool {
                $this->state->executions++;
                return true;
            }
        }
        $state = (object) [
            'callbacks' => 0, 'mixinFactories' => 0, 'pdoResolutions' => 0,
            'prepares' => 0, 'executions' => 0, 'ordinaryCallbacks' => 0,
        ];
        $pdo = new MacroBoundaryPdoDouble($state);
        $resolver = static function () use ($state, $pdo): PDO {
            $state->pdoResolutions++;
            return $pdo;
        };
        $macro = function () use ($state, $pdo): void {
            $state->callbacks++;
            $pdo->prepare('SELECT 1 AS ready')->execute();
        };
        $mixin = new class {
            public stdClass $state;
            public Closure $macro;
            public function syntheticRejectedMixin(): Closure {
                $this->state->mixinFactories++;
                return $this->macro;
            }
        };
        $mixin->state = $state;
        $mixin->macro = $macro;
        $parentClass = $argv[2];
        $unrelatedMacro = static fn (): string => 'synthetic-unrelated-result';
        $parentClass::macro('syntheticUnrelatedExistingMacro', $unrelatedMacro);
        $register = static function () use ($parentClass, $macro, $state): void {
            $parentClass::macro('syntheticInheritedProbe', $macro);
            $parentClass::macro('syntheticOrdinaryProbe', function () use ($state): string {
                $state->ordinaryCallbacks++;
                return 'synthetic-macro-result';
            });
        };
        if ($argv[3] === 'before') {
            $register();
        }
        $registry = new ReflectionProperty(Illuminate\Database\Connection::class, 'macros');
        $beforeConstructionRegistry = $registry->getValue();
        class_exists(Tests\TestCase::class);
        putenv('SHADE_ERP_RUN_DB_TESTS=1');
        $guarded = new Tests\GuardedTestPostgresConnection(
            $resolver, 'shade_erp_test', '', json_decode($argv[5], true, flags: JSON_THROW_ON_ERROR),
            static function (mixed $config, mixed $name): void {
                if (getenv('SHADE_ERP_RUN_DB_TESTS') !== '1') {
                    throw new RuntimeException('Synthetic authorization revoked.');
                }
            },
            new stdClass,
        );
        $afterConstructionRegistry = $registry->getValue();
        if ($argv[3] === 'after') {
            $register();
        }
        $beforeRegistry = $registry->getValue();
        if ($argv[4] === 'revoked') {
            putenv('SHADE_ERP_RUN_DB_TESTS');
        }
        $outcome = 'NO_REJECTION';
        $unchained = true;
        try {
            switch ($argv[1]) {
                case 'macro':
                    Tests\GuardedTestPostgresConnection::macro('syntheticRejectedMacro', $macro);
                    break;
                case 'mixin':
                    Tests\GuardedTestPostgresConnection::mixin($mixin, $argv[6] === 'replace');
                    break;
                case 'instance':
                    $guarded->syntheticInheritedProbe();
                    break;
                case 'static':
                    Tests\GuardedTestPostgresConnection::syntheticInheritedProbe();
                    break;
                case 'hasMacro':
                    $outcome = Tests\GuardedTestPostgresConnection::hasMacro('syntheticInheritedProbe') ? 'VISIBLE' : 'HIDDEN';
                    break;
                case 'flushMacros':
                    Tests\GuardedTestPostgresConnection::flushMacros();
                    break;
            }
        } catch (RuntimeException $exception) {
            $outcome = $exception->getMessage();
            $unchained = $exception->getPrevious() === null;
        }
        $ordinaryBase = new Illuminate\Database\Connection($resolver);
        $ordinaryPostgres = new Illuminate\Database\PostgresConnection($resolver);
        $ordinaryResults = [
            $ordinaryBase->syntheticOrdinaryProbe(),
            $ordinaryPostgres->syntheticOrdinaryProbe(),
            Illuminate\Database\Connection::syntheticOrdinaryProbe(),
            Illuminate\Database\PostgresConnection::syntheticOrdinaryProbe(),
        ];
        echo json_encode([
            'outcome' => $outcome,
            'unchained' => $unchained,
            'constructionRegistryPreserved' => $beforeConstructionRegistry === $afterConstructionRegistry,
            'preConstructionEntriesPreserved' => $beforeConstructionRegistry === array_intersect_key($registry->getValue(), $beforeConstructionRegistry),
            'unrelatedMacroPreserved' => ($registry->getValue()['syntheticUnrelatedExistingMacro'] ?? null) === $unrelatedMacro,
            'registryPreserved' => $beforeRegistry === $registry->getValue(),
            'parentMacroVisible' => Illuminate\Database\Connection::hasMacro('syntheticInheritedProbe')
                && Illuminate\Database\PostgresConnection::hasMacro('syntheticInheritedProbe'),
            'guardedMacroHidden' => ! Tests\GuardedTestPostgresConnection::hasMacro('syntheticInheritedProbe'),
            'ordinaryResults' => $ordinaryResults,
            'counters' => (array) $state,
        ], JSON_THROW_ON_ERROR);
        PHP;

        $result = json_decode($this->runIsolatedCode($code, [
            $operation, $parentClass, $registrationStage, $revoke ? 'revoked' : 'authorized',
            json_encode(self::syntheticConnection(), JSON_THROW_ON_ERROR),
            $replace ? 'replace' : 'keep-existing',
        ]), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([
            'outcome' => $operation === 'hasMacro' ? 'HIDDEN' : 'Database macros are forbidden on the connectivity connection.',
            'unchained' => true,
            'constructionRegistryPreserved' => true,
            'preConstructionEntriesPreserved' => true,
            'unrelatedMacroPreserved' => true,
            'registryPreserved' => true,
            'parentMacroVisible' => true,
            'guardedMacroHidden' => true,
            'ordinaryResults' => array_fill(0, 4, 'synthetic-macro-result'),
            'counters' => [
                'callbacks' => 0, 'mixinFactories' => 0, 'pdoResolutions' => 0,
                'prepares' => 0, 'executions' => 0, 'ordinaryCallbacks' => 4,
            ],
        ], $result);
    }

    /** @return array<string, array{string, class-string, string, bool, bool}> */
    public static function guardedMacroOperations(): array
    {
        $cases = [];
        foreach (['macro', 'mixin', 'instance', 'static', 'hasMacro', 'flushMacros'] as $operation) {
            foreach ([Connection::class, PostgresConnection::class] as $parentClass) {
                foreach (['before', 'after'] as $registrationStage) {
                    foreach ([false, true] as $revoke) {
                        foreach ($operation === 'mixin' ? [true, false] : [true] as $replace) {
                            $label = $operation.' '.$parentClass.' '.$registrationStage.' '.($revoke ? 'revoked' : 'authorized').' '.($replace ? 'replace' : 'keep-existing');
                            $cases[$label] = [$operation, $parentClass, $registrationStage, $revoke, $replace];
                        }
                    }
                }
            }
        }

        return $cases;
    }

    #[DataProvider('managedConnectionPaths')]
    public function test_managed_paths_reject_before_connector_or_callback_invocation(string $operation, string $message, int $connectorCalls = 0, int $prepares = 0, int $executions = 0): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        class IsolationPdoDouble extends PDO {
            public bool $synthetic;
            public static int $prepares = 0;
            public static bool $fail = false;
            public static ?string $revokeAt = null;
            public function __construct() { $this->synthetic = true; }
            public function prepare(string $query, array $options = []): PDOStatement|false {
                self::$prepares++;
                if (self::$fail) { throw new RuntimeException('synthetic-private-detail'); }
                if (self::$revokeAt === 'prepare') { putenv('SHADE_ERP_RUN_DB_TESTS'); }
                return new IsolationStatementDouble($query);
            }
        }
        class IsolationStatementDouble extends PDOStatement {
            public static int $executions = 0;
            public bool $synthetic;
            public function __construct(private string $query = 'SELECT 1 AS ready') { $this->synthetic = true; }
            public function setFetchMode(int $mode, mixed ...$args): bool {
                if (IsolationPdoDouble::$revokeAt === 'fetch-mode') { putenv('SHADE_ERP_RUN_DB_TESTS'); }
                return true;
            }
            public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool {
                return true;
            }
            public function execute(?array $params = null): bool { self::$executions++; return true; }
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
                return [$this->query === 'SHOW TIME ZONE' ? (object) ['TimeZone' => 'Asia/Dhaka'] : (object) ['ready' => 1]];
            }
        }
        class IsolationConnectorDouble implements Illuminate\Database\Connectors\ConnectorInterface {
            public static int $calls = 0;
            public static bool $fail = false;
            public function connect(array $config): PDO {
                self::$calls++;
                if (self::$fail) {
                    throw new RuntimeException('synthetic-private-detail');
                }
                return new IsolationPdoDouble;
            }
        }
        if (class_exists(Illuminate\Database\Connectors\PostgresConnector::class, false)) {
            throw new RuntimeException('Connector double could not be installed.');
        }
        class_alias(IsolationConnectorDouble::class, Illuminate\Database\Connectors\PostgresConnector::class);
        putenv('SHADE_ERP_RUN_DB_TESTS=1');
        putenv('SHADE_ERP_TEST_HOST=127.0.0.1');
        putenv('SHADE_ERP_TEST_PORT=55432');
        putenv('SHADE_ERP_TEST_USER=shade_erp_test');
        $connection = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
        $app = new Illuminate\Foundation\Application(getcwd());
        $app->afterBootstrapping(Illuminate\Foundation\Bootstrap\LoadConfiguration::class, function ($app) use ($connection): void {
            $app['config']->set('app.env', 'testing');
            $app['config']->set('database.default', 'pgsql');
            $app['config']->set('database.connections', ['pgsql' => $connection, 'other' => $connection]);
        });
        $operation = $argv[1];
        $test = str_starts_with($operation, 'ordinary:')
            ? new class('unused') extends Tests\TestCase {}
            : new Tests\Feature\DatabaseConnectivityTest('test_testing_connection_uses_postgresql');
        installSyntheticConnectivityEnvironment($test);
        (new ReflectionMethod(Tests\TestCase::class, 'installTestSafety'))->invoke($test, $app);
        $app->bootstrapWith([Illuminate\Foundation\Bootstrap\LoadConfiguration::class]);
        (new Illuminate\Database\DatabaseServiceProvider($app))->register();
        $manager = $app->make('db');
        $factory = $app->make('db.factory');
        $callbacks = 0;
        $callback = function (...$arguments) use (&$callbacks): never {
            $callbacks++;
            throw new RuntimeException('Unexpected callback invocation.');
        };
        $unsafe = array_replace($connection, ['port' => '5432']);
        $caught = 'NO_REJECTION';
        if (in_array($operation, ['build', 'connect-using', 'using-connection'], true)) {
            $manager->connection();
            (new ReflectionProperty(Illuminate\Database\DatabaseManager::class, 'dynamicConnectionConfigurations'))
                ->setValue($manager, ['existing' => $connection]);
        }
        $state = static fn (): array => [
            $manager->getConnections(),
            array_map(static fn ($cached): mixed => (new ReflectionProperty(Illuminate\Database\Connection::class, 'pdo'))->getValue($cached), $manager->getConnections()),
            (new ReflectionProperty(Illuminate\Database\DatabaseManager::class, 'dynamicConnectionConfigurations'))->getValue($manager),
            $manager->getDefaultConnection(),
        ];
        $beforeState = $state();
        $preserved = true;
        $held = null;
        $beforePdo = null;
        try {
            if (str_starts_with($operation, 'native-pg:')) {
                [, $path, $variable] = explode(':', $operation);
                $held = $manager->connection();
                $connector = $factory->createConnector($connection);
                putenv($variable.'=synthetic-only');
                try {
                    match ($path) {
                        'lazy' => $held->selectOne('SELECT 1 AS ready'),
                        'connector' => $connector->connect($connection),
                        'reconnect' => $manager->reconnect()->getPdo(),
                    };
                } finally {
                    $preserved = getenv($variable) === 'synthetic-only';
                }
            } elseif (str_starts_with($operation, 'event:')) {
                [, $stage] = explode(':', $operation);
                $events = new Illuminate\Events\Dispatcher($app);
                $app->instance('events', $events);
                if ($stage === 'late') { $manager->connection()->getPdo(); }
                $listener = function ($event) use (&$callbacks): void {
                    $callbacks++;
                    putenv('SHADE_ERP_RUN_DB_TESTS');
                    if ($event instanceof Illuminate\Database\Events\StatementPrepared) {
                        $event->statement->execute();
                    }
                };
                foreach ([Illuminate\Database\Events\ConnectionEstablished::class,
                    Illuminate\Database\Events\StatementPrepared::class,
                    Illuminate\Database\Events\QueryExecuted::class] as $eventClass) {
                    $events->listen($eventClass, $listener);
                }
                $events->listen('Illuminate\\Database\\Events\\*', function () use (&$callbacks): void {
                    $callbacks++;
                    putenv('SHADE_ERP_RUN_DB_TESTS');
                });
                $unrelated = 0;
                $events->listen('safety.unrelated', function () use (&$unrelated): void { $unrelated++; });
                $held = $manager->connection();
                $preserved = $held === $manager->connection() && $held->getEventDispatcher() === null;
                $held->selectOne('SELECT 1 AS ready');
                $manager->reconnect()->selectOne('SELECT 1 AS ready');
                $manager->purge();
                $fresh = $manager->connection();
                $fresh->selectOne('SELECT 1 AS ready');
                $events->dispatch('safety.unrelated');
                $preserved = $preserved && $fresh !== $held && $unrelated === 1
                    && getenv('SHADE_ERP_RUN_DB_TESTS') === '1';
                $caught = 'DOUBLE_ONLY';
            } elseif ($operation === 'event-injection') {
                $events = new Illuminate\Events\Dispatcher($app);
                $events->listen('*', $callback);
                $manager->connection()->setEventDispatcher($events);
            } elseif (str_starts_with($operation, 'schema-revoked:')) {
                $held = $manager->connection();
                putenv('SHADE_ERP_RUN_DB_TESTS');
                $state = $held->getSchemaState(null, $callback);
                if ($operation === 'schema-revoked:dump') {
                    $state->withMigrationTable(null)->dump($held, 'synthetic-never-created.dump');
                } elseif ($operation === 'schema-revoked:load') {
                    $state->load('synthetic-never-read.sql');
                }
            } elseif (str_starts_with($operation, 'preparation:')) {
                [, $phase, $method] = explode(':', $operation);
                IsolationPdoDouble::$revokeAt = $phase;
                $held = $manager->connection();
                $result = $held->$method('SELECT 1 AS ready');
                if ($result instanceof Generator) { iterator_to_array($result); }
            } elseif (str_starts_with($operation, 'ordinary:')) {
                match (substr($operation, 9)) {
                    'connection' => $manager->connection()->getPdo(),
                    'alternate' => $manager->connection('other')->getPdo(),
                    'reconnect' => $manager->reconnect()->getPdo(),
                    'build' => $manager->build($connection)->getPdo(),
                    'connect-using' => $manager->connectUsing('pgsql', $connection)->getPdo(),
                    'factory' => $factory->make($connection, 'pgsql')->getPdo(),
                    'connector' => $factory->createConnector($connection)->connect($connection),
                };
            } elseif (str_starts_with($operation, 'missing:')) {
                unset($connection[substr($operation, 8)]);
                $factory->make($connection, 'pgsql')->getPdo();
            } elseif (str_starts_with($operation, 'inject:')) {
                [, $setter, $kind] = explode(':', $operation);
                $held = $manager->connection();
                $beforePdo = [$held->getRawPdo(), $held->getRawReadPdo(), $held->getRawDirectPdo()];
                $held->$setter($kind === 'pdo' ? new IsolationPdoDouble : $callback);
            } elseif (str_starts_with($operation, 'revoked:')) {
                $held = $manager->connection();
                $held->getPdo();
                putenv('SHADE_ERP_RUN_DB_TESTS');
                $method = substr($operation, 8);
                if ($method === 'query') {
                    $held->selectOne('SELECT 1 AS ready');
                } else {
                    $held->$method();
                }
            } elseif (str_starts_with($operation, 'late:')) {
                [, $registration, $stage, $path] = explode(':', $operation);
                $held = $manager->connection();
                $connector = $factory->createConnector($connection);
                if ($stage === 'resolved') { $held->getPdo(); }
                if ($registration === 'resolver') {
                    Illuminate\Database\Connection::resolverFor('pgsql', $callback);
                } else {
                    $app->bind('db.connector.pgsql', $callback);
                }
                match ($path) {
                    'held' => $held->getPdo(),
                    'manager' => $manager->connection()->getPdo(),
                    'factory' => $factory->make($connection, 'pgsql')->getPdo(),
                    'connector' => $connector->connect($connection),
                };
            } elseif (str_starts_with($operation, 'callback:')) {
                $held = $manager->connection();
                $method = substr($operation, 9);
                if ($method === 'whenQueryingForLongerThan') {
                    $held->$method(0, $callback);
                } else {
                    $held->$method($callback);
                }
            } elseif (str_starts_with($operation, 'transaction:')) {
                $manager->connection()->{substr($operation, 12)}();
            } else {
                switch ($operation) {
                    case 'source-password-mutation':
                        $app['config']->set('database.connections.pgsql.password', 'synthetic-replacement');
                        $manager->connection()->getPdo();
                        break;
                    case 'source-retained-mutation':
                        $held = $manager->connection();
                        $app['config']->set('database.connections.pgsql.password', 'synthetic-replacement');
                        $held->selectOne('SELECT 1 AS ready');
                        break;
                    case 'source-repository-replaced':
                        $held = $manager->connection();
                        Illuminate\Support\Env::disablePutenv();
                        $held->selectOne('SELECT 1 AS ready');
                        break;
                    case 'normal':
                        $app['config']->set('database.connections.pgsql', $unsafe);
                        $manager->connection()->getPdo();
                        break;
                    case 'cached':
                        $manager->connection();
                        $app['config']->set('database.connections.pgsql', $unsafe);
                        $manager->connection()->getPdo();
                        break;
                    case 'cached-object':
                        $cached = $manager->connection();
                        (new ReflectionProperty(Illuminate\Database\Connection::class, 'config'))->setValue($cached, $unsafe);
                        $manager->connection()->getPdo();
                        break;
                    case 'alternate':
                    case 'pgsql::read':
                    case 'pgsql::write':
                    case 'pgsql::direct':
                        $manager->connection($argv[1] === 'alternate' ? 'other' : $argv[1])->getPdo();
                        break;
                    case 'build':
                        $manager->build($connection)->getPdo();
                        break;
                    case 'connect-using':
                        $manager->connectUsing('pgsql', $connection, true)->getPdo();
                        break;
                    case 'reconnect-cached':
                        $manager->connection();
                        $app['config']->set('database.connections.pgsql', $unsafe);
                        $manager->reconnect()->getPdo();
                        break;
                    case 'reconnect-uncached':
                        $app['config']->set('database.connections.pgsql', $unsafe);
                        $manager->reconnect()->getPdo();
                        break;
                    case 'purge':
                        $manager->connection();
                        $manager->purge();
                        $app['config']->set('database.connections.pgsql', $unsafe);
                        $manager->connection()->getPdo();
                        break;
                    case 'factory':
                        $factory->make($unsafe, 'pgsql')->getPdo();
                        break;
                    case 'factory-alternate':
                        $factory->make($connection, 'other')->getPdo();
                        break;
                    case 'connector-create':
                        $factory->createConnector($unsafe)->connect($unsafe);
                        break;
                    case 'connector-connect':
                        $factory->createConnector($connection)->connect($unsafe);
                        break;
                    case 'lazy-opt-in':
                        $lazy = $manager->connection();
                        putenv('SHADE_ERP_RUN_DB_TESTS');
                        $lazy->getPdo();
                        break;
                    case 'lazy-expected':
                        $lazy = $manager->connection();
                        putenv('SHADE_ERP_TEST_PORT=5432');
                        $lazy->getPdo();
                        break;
                    case 'url':
                        $app['config']->set('database.connections.pgsql.url', 'synthetic-url');
                        $manager->connection()->getPdo();
                        break;
                    case 'manager-resolver':
                        $manager->extend('pgsql', $callback);
                        $manager->connection()->getPdo();
                        break;
                    case 'static-resolver':
                        Illuminate\Database\Connection::resolverFor('pgsql', $callback);
                        $manager->connection()->getPdo();
                        break;
                    case 'connector-binding':
                        $app->bind('db.connector.pgsql', $callback);
                        $manager->connection()->getPdo();
                        break;
                    case 'reconnector':
                        $manager->setReconnector($callback);
                        $manager->connection()->reconnect();
                        break;
                    case 'using-connection':
                        $manager->usingConnection('other', $callback);
                        break;
                    case 'foreign-capability':
                        $manager->connection()->installGuardedReconnector(new stdClass, $callback);
                        break;
                    case 'foreign-transfer':
                        $held = $manager->connection();
                        $beforePdo = [$held->getRawPdo(), $held->getRawReadPdo(), $held->getRawDirectPdo()];
                        $held->replaceGuardedPdo(new stdClass, $held);
                        break;
                    case 'read-config':
                        $manager->connection()->setReadPdoConfig($unsafe);
                        break;
                    case 'direct-config':
                        $manager->connection()->setDirectPdoConfig($unsafe);
                        break;
                    case 'query-failure':
                        IsolationPdoDouble::$fail = true;
                        $manager->connection()->selectOne('SELECT 1 AS ready');
                        break;
                    case 'revoked-before-query-hook':
                        $held = $manager->connection();
                        $held->getPdo();
                        (new ReflectionProperty(Illuminate\Database\Connection::class, 'beforeExecutingCallbacks'))->setValue($held, [$callback]);
                        putenv('SHADE_ERP_RUN_DB_TESTS');
                        $held->selectOne('SELECT 1 AS ready');
                        break;
                    case 'cleanup-revoked':
                        $held = $manager->connection();
                        $held->getPdo();
                        putenv('SHADE_ERP_RUN_DB_TESTS');
                        $held->disconnect();
                        $manager->purge('pgsql');
                        $pdoProperty = new ReflectionProperty(Illuminate\Database\Connection::class, 'pdo');
                        $preserved = $pdoProperty->getValue($held) === null && $manager->getConnections() === [];
                        $caught = 'DOUBLE_ONLY';
                        break;
                    case 'positive-lifecycle':
                        $held = $manager->connection();
                        $preserved = IsolationConnectorDouble::$calls === 0;
                        $held->selectOne('SELECT 1 AS ready');
                        $held->disconnect();
                        $held->selectOne('SELECT 1 AS ready');
                        $preserved = $preserved && $held === $manager->connection();
                        $manager->purge('pgsql');
                        $reacquired = $manager->connection();
                        $preserved = $preserved && $reacquired !== $held;
                        $reacquired->selectOne('SELECT 1 AS ready');
                        $held->reconnect();
                        $held->selectOne('SELECT 1 AS ready');
                        $preserved = $preserved && $held->getPdo() instanceof IsolationPdoDouble
                            && $reacquired->getRawPdo() instanceof Closure;
                        $caught = 'DOUBLE_ONLY';
                        break;
                    case 'positive-raw-access':
                        $held = $manager->connection();
                        $preserved = $held->getRawPdo() instanceof Closure
                            && $held->getRawReadPdo() === null && $held->getRawDirectPdo() === null;
                        $preserved = $preserved && $held->getPdo() === $held->getReadPdo()
                            && $held->getPdo() === $held->getDirectPdo();
                        $caught = 'DOUBLE_ONLY';
                        break;
                    case 'positive-factory-defaults':
                        unset($connection['name'], $connection['prefix_indexes']);
                        $factory->make($connection, 'pgsql')->getPdo();
                        $caught = 'DOUBLE_ONLY';
                        break;
                    case 'positive-clear-setters':
                        $held = $manager->connection();
                        $held->getPdo();
                        $held->setPdo(null)->setReadPdo(null)->setDirectPdo(null);
                        $held->selectOne('SELECT 1 AS ready');
                        $caught = 'DOUBLE_ONLY';
                        break;
                    case 'connector-failure':
                        IsolationConnectorDouble::$fail = true;
                        $manager->connection()->getPdo();
                        break;
                    case 'positive-reconnect':
                        $manager->connection();
                        $manager->reconnect()->getPdo();
                        $caught = 'DOUBLE_ONLY';
                        break;
                    case 'positive-double':
                        $manager->connection()->getPdo();
                        $caught = 'DOUBLE_ONLY';
                        break;
                    case 'positive-allowed-probes':
                        $held = $manager->connection();
                        foreach (['SELECT 1 AS ready' => ['ready', 1], 'SHOW TIME ZONE' => ['TimeZone', 'Asia/Dhaka']] as $query => [$field, $value]) {
                            $preserved = $preserved && $held->select($query)[0]->{$field} === $value;
                            $preserved = $preserved && $held->selectOne($query)->{$field} === $value;
                            $preserved = $preserved && $held->scalar($query) === $value;
                        }
                        $caught = 'DOUBLE_ONLY';
                        break;
                }
            }
        } catch (RuntimeException $exception) {
            $caught = $exception->getMessage();
            if ($exception->getPrevious() !== null) {
                $caught = 'UNEXPECTED_EXCEPTION_CHAIN';
            }
        }
        if (in_array($operation, ['build', 'connect-using', 'using-connection'], true)) {
            $preserved = $beforeState === $state();
        }
        if ($beforePdo !== null) {
            $preserved = $preserved && $beforePdo === [$held->getRawPdo(), $held->getRawReadPdo(), $held->getRawDirectPdo()];
        }
        echo json_encode([$caught, IsolationConnectorDouble::$calls, $callbacks,
            IsolationPdoDouble::$prepares, IsolationStatementDouble::$executions, $preserved], JSON_THROW_ON_ERROR);
        PHP;

        $result = json_decode($this->runIsolatedCode($code, [
            $operation, json_encode(self::syntheticConnection(), JSON_THROW_ON_ERROR),
        ]), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([$message, $connectorCalls, 0, $prepares, $executions, true], $result);
    }

    /** @return array<string, array{0: string, 1: string, 2?: int, 3?: int, 4?: int}> */
    public static function managedConnectionPaths(): array
    {
        $cases = [];
        foreach (['PGHOSTADDR', 'PGSERVICE', 'PGOPTIONS'] as $variable) {
            foreach (['lazy', 'connector', 'reconnect'] as $path) {
                $operation = 'native-pg:'.$path.':'.$variable;
                $cases[$operation] = [$operation, 'Connectivity native PostgreSQL environment rejected.'];
            }
        }
        foreach (['source-password-mutation', 'source-retained-mutation'] as $operation) {
            $cases[$operation] = [$operation, 'Connectivity configuration differs from its test-only source.'];
        }
        $cases['source-repository-replaced'] = ['source-repository-replaced', 'Connectivity test environment boundary was replaced.'];
        foreach (['normal', 'cached', 'cached-object', 'alternate', 'pgsql::read', 'pgsql::write', 'pgsql::direct',
            'reconnect-cached', 'reconnect-uncached', 'purge', 'factory', 'factory-alternate',
            'connector-create', 'connector-connect', 'lazy-expected', 'url', 'static-resolver',
            'connector-binding'] as $operation) {
            $cases[$operation] = [$operation, 'Database integration target rejected.'];
        }
        foreach (['build', 'connect-using'] as $operation) {
            $cases[$operation] = [$operation, 'Dynamic database connections are forbidden in these tests.'];
        }
        $cases['lazy-opt-in'] = ['lazy-opt-in', 'Database integration requires explicit process opt-in.'];
        $cases['manager-resolver'] = ['manager-resolver', 'Custom database resolvers are forbidden in these tests.'];
        $cases['reconnector'] = ['reconnector', 'Custom database reconnectors are forbidden in these tests.'];
        $cases['positive-double'] = ['positive-double', 'DOUBLE_ONLY', 1];
        $cases['positive-reconnect'] = ['positive-reconnect', 'DOUBLE_ONLY', 1];
        $cases['connector-failure'] = ['connector-failure', 'Database integration connection failed.', 1];
        $cases['query-failure'] = ['query-failure', 'Database integration query failed.', 1, 1];
        $cases['using-connection'] = ['using-connection', 'Database callbacks are forbidden in these tests.'];
        $cases['cleanup-revoked'] = ['cleanup-revoked', 'DOUBLE_ONLY', 1];
        $cases['positive-lifecycle'] = ['positive-lifecycle', 'DOUBLE_ONLY', 4, 4, 4];
        $cases['positive-raw-access'] = ['positive-raw-access', 'DOUBLE_ONLY', 1];
        $cases['positive-factory-defaults'] = ['positive-factory-defaults', 'DOUBLE_ONLY', 1];
        $cases['positive-clear-setters'] = ['positive-clear-setters', 'DOUBLE_ONLY', 2, 1, 1];
        $cases['positive-allowed-probes'] = ['positive-allowed-probes', 'DOUBLE_ONLY', 1, 6, 6];
        foreach (['early', 'late'] as $stage) {
            $operation = 'event:'.$stage;
            $cases[$operation] = [$operation, 'DOUBLE_ONLY', 3, 3, 3];
        }
        $cases['event-injection'] = ['event-injection', 'Database event dispatchers are forbidden in these tests.'];
        foreach (['state', 'dump', 'load'] as $operation) {
            $cases['schema-revoked:'.$operation] = ['schema-revoked:'.$operation, 'Schema operations are forbidden on the connectivity connection.'];
        }
        foreach (['prepare', 'fetch-mode'] as $phase) {
            foreach (['select', 'selectOne'] as $method) {
                $operation = 'preparation:'.$phase.':'.$method;
                $cases[$operation] = [$operation, 'Database integration query failed.', 1, 1, 0];
            }
        }
        $cases['revoked-before-query-hook'] = ['revoked-before-query-hook', 'Database integration requires explicit process opt-in.', 1];
        foreach (['foreign-capability', 'foreign-transfer', 'read-config', 'direct-config'] as $operation) {
            $cases[$operation] = [$operation, 'Database connection mutation rejected.'];
        }
        foreach (['connection', 'alternate', 'reconnect', 'build', 'connect-using', 'factory', 'connector'] as $path) {
            $cases['ordinary:'.$path] = ['ordinary:'.$path, 'Database access is forbidden in ordinary tests.'];
        }
        foreach (['driver', 'url', 'host', 'port', 'database', 'username', 'password', 'charset', 'prefix', 'search_path', 'timezone', 'sslmode'] as $field) {
            $cases['missing:'.$field] = ['missing:'.$field, 'Database integration target rejected.'];
        }
        foreach (['setPdo', 'setReadPdo', 'setDirectPdo'] as $setter) {
            foreach (['pdo', 'closure'] as $kind) {
                $operation = 'inject:'.$setter.':'.$kind;
                $cases[$operation] = [$operation, 'Database connection mutation rejected.'];
            }
        }
        foreach (['getPdo', 'getReadPdo', 'getDirectPdo', 'getRawPdo', 'getRawReadPdo', 'getRawDirectPdo', 'reconnect', 'query'] as $method) {
            $operation = 'revoked:'.$method;
            $cases[$operation] = [$operation, 'Database integration requires explicit process opt-in.', 1];
        }
        foreach (['resolver', 'binding'] as $registration) {
            foreach (['lazy', 'resolved'] as $stage) {
                foreach (['held', 'manager', 'factory', 'connector'] as $path) {
                    $operation = 'late:'.$registration.':'.$stage.':'.$path;
                    $cases[$operation] = [$operation, 'Database integration target rejected.', $stage === 'resolved' ? 1 : 0];
                }
            }
        }
        foreach (['beforeExecuting', 'beforeStartingTransaction', 'listen', 'whenQueryingForLongerThan', 'pretend', 'withoutPretending', 'withoutTablePrefix'] as $method) {
            $operation = 'callback:'.$method;
            $cases[$operation] = [$operation, 'Database callbacks are forbidden in these tests.'];
        }
        $cases['callback:setReconnector'] = ['callback:setReconnector', 'Custom database reconnectors are forbidden in these tests.'];
        foreach (['transaction', 'afterCommit', 'afterRollBack'] as $method) {
            $operation = 'callback:'.$method;
            $cases[$operation] = [$operation, 'Database transactions are forbidden in these tests.'];
        }
        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $operation = 'transaction:'.$method;
            $cases[$operation] = [$operation, 'Database transactions are forbidden in these tests.'];
        }

        return $cases;
    }

    public function test_subprocess_environment_removes_inherited_credentials(): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        putenv('PGPASSWORD=synthetic-private-detail');
        putenv('SHADE_ERP_RUN_DB_TESTS=1');
        $_ENV['DB_URL'] = 'synthetic-private-detail';
        $_SERVER['UNRELATED_TOKEN'] = 'synthetic-private-detail';
        $environment = (new ReflectionMethod(Tests\Unit\TestEnvironmentIsolationTest::class, 'subprocessEnvironment'))->invoke(null);
        echo json_encode([
            $environment['PGPASSWORD'] === false,
            $environment['SHADE_ERP_RUN_DB_TESTS'] === false,
            $environment['DB_URL'] === '',
            $environment['UNRELATED_TOKEN'] === false,
            $environment['DB_PASSWORD'] === 'synthetic-test-only',
            $environment['DB_PORT'] === '55432',
        ], JSON_THROW_ON_ERROR);
        PHP;

        $this->assertSame(array_fill(0, 6, true), json_decode($this->runIsolatedCode($code), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @param array<int, string> $arguments */
    private function runIsolatedCode(string $code, array $arguments = []): string
    {
        $fixtures = <<<'PHP'
        function syntheticConnectivitySource(): string {
            return "APP_ENV=testing\nDB_CONNECTION=pgsql\nDB_URL=\nDB_HOST=127.0.0.1\nDB_PORT=55432\nDB_DATABASE=shade_erp_test\nDB_USERNAME=shade_erp_test\nDB_PASSWORD=synthetic-test-only\nDB_CHARSET=utf8\nDB_TIMEZONE=Asia/Dhaka\nDB_SSLMODE=prefer\n";
        }
        function installSyntheticConnectivityEnvironment(Tests\TestCase $test): void {
            if (! $test instanceof Tests\Feature\DatabaseConnectivityTest) { return; }
            $environment = new Tests\ConnectivityTestEnvironment(
                static fn (): string => syntheticConnectivitySource(),
                ['host' => '127.0.0.1', 'port' => '55432', 'username' => 'shade_erp_test'],
            );
            (new ReflectionProperty(Tests\TestCase::class, 'connectivityTestEnvironment'))->setValue($test, $environment);
        }
        PHP;
        $wrapped = "ob_start();\ntry {\n".$fixtures."\n".$code.<<<'PHP'

        } catch (Throwable) {
            while (ob_get_level() > 0) { ob_end_clean(); }
            fwrite(STDERR, 'Safety subprocess failed.');
            exit(1);
        }
        $result = ob_get_clean();
        echo "\nSHADE_TEST_RESULT:".base64_encode($result)."\n";
        PHP;
        $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '--', ...$arguments], dirname(__DIR__, 2), self::subprocessEnvironment());
        $process->setInput("<?php\n".$wrapped);
        $process->setTimeout(30);
        $process->run();
        $this->assertTrue($process->getExitCode() === 0, 'Database-free safety subprocess failed.');
        $this->assertTrue($process->getErrorOutput() === '', 'Safety subprocess wrote unexpected diagnostics.');
        $matched = preg_match('/\nSHADE_TEST_RESULT:([A-Za-z0-9+\/=]*)\r?\n\z/D', $process->getOutput(), $matches);
        $this->assertTrue($matched === 1, 'Safety subprocess result marker missing.');
        $result = base64_decode($matches[1], true);
        $this->assertTrue(is_string($result), 'Safety subprocess result malformed.');

        return $result;
    }

    /**
     * Symfony merges inherited variables; explicit false values remove them.
     * Temporary-file destinations remain inherited OS locations requiring execution approval.
     *
     * @return array<string, string|false>
     */
    private static function subprocessEnvironment(): array
    {
        $environment = [];
        $allowed = ['SYSTEMROOT', 'WINDIR', 'COMSPEC', 'PATH', 'PATHEXT', 'TEMP', 'TMP', 'TMPDIR'];
        foreach (array_replace(getenv(), $_SERVER, $_ENV) as $name => $value) {
            $environment[$name] = in_array(strtoupper($name), $allowed, true) && is_string($value) ? $value : false;
        }

        return array_replace($environment, [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '',
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => '55432', 'DB_DATABASE' => 'shade_erp_test',
            'DB_USERNAME' => 'shade_erp_test', 'DB_PASSWORD' => 'synthetic-test-only',
            'APP_CONFIG_CACHE' => false, 'SHADE_ERP_RUN_DB_TESTS' => false,
            'SHADE_ERP_TEST_HOST' => false, 'SHADE_ERP_TEST_PORT' => false, 'SHADE_ERP_TEST_USER' => false,
        ]);
    }

    /** @return array<string, array{string}> */
    public static function environmentSources(): array
    {
        return [
            'process environment' => ['getenv'],
            'server superglobal' => ['server'],
            'environment superglobal' => ['env'],
            'all sources' => ['all'],
        ];
    }
}
