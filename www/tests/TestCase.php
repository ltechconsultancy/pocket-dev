<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Test database settings, applied before the application boots.
     *
     * config/database.php reads PD_DB_* (not DB_*). The real values come from the
     * process environment and from .env, and a cached config ignores the environment
     * completely. So the test values are written into $_SERVER, $_ENV and putenv here,
     * and the config cache is pointed to a file that does not exist.
     *
     * PD_DB_DATABASE is shared by the sqlite and the pgsql connections. ':memory:' makes
     * sqlite run in memory and points every pgsql connection to a database that does not
     * exist, so even code that uses DB::connection('pgsql') cannot reach live data.
     */
    private const TEST_ENV = [
        'PD_APP_ENV' => 'testing',
        'APP_ENV' => 'testing',
        'APP_CONFIG_CACHE' => 'bootstrap/cache/config.phpunit-never-cached.php',
        'PD_DB_CONNECTION' => 'sqlite',
        'PD_DB_DATABASE' => ':memory:',
        'PD_DB_URL' => '',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'DB_URL' => '',
        'PD_CACHE_STORE' => 'array',
        'PD_QUEUE_CONNECTION' => 'sync',
        'PD_SESSION_DRIVER' => 'array',
        'PD_MAIL_MAILER' => 'array',
        'PD_REDIS_HOST' => '127.0.0.1',
        'PD_REDIS_URL' => '',
    ];

    /** Database names that must never be used by a test run. */
    private const LIVE_DATABASES = ['pocket-dev', 'pocketdev', 'laravel'];

    public function createApplication()
    {
        foreach (self::TEST_ENV as $name => $value) {
            // An explicit test database (PD_DB_TEST_DATABASE, e.g. pocket-dev-test) may
            // replace the in-memory sqlite database. The guard below still checks it.
            if (in_array($name, ['PD_DB_CONNECTION', 'PD_DB_DATABASE'], true) && $this->explicitTestDatabase()) {
                $value = $name === 'PD_DB_CONNECTION' ? 'pgsql' : $this->explicitTestDatabase();
            }
            $_SERVER[$name] = $value;
            $_ENV[$name] = $value;
            putenv("{$name}={$value}");
        }

        $app = parent::createApplication();

        $this->assertNotLiveDatabase($app['config']->get('database'));

        return $app;
    }

    private function explicitTestDatabase(): ?string
    {
        $name = getenv('PD_DB_TEST_DATABASE');

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Stop the whole test run when any connection could reach the live database.
     *
     * Incident 2026-11-28: phpunit with RefreshDatabase ran migrate:fresh on the live
     * PocketDev database, because phpunit.xml set DB_* while the app reads PD_DB_*.
     */
    private function assertNotLiveDatabase(array $database): void
    {
        $problems = [];
        $default = $database['default'] ?? null;

        foreach ($database['connections'] ?? [] as $name => $connection) {
            $driver = $connection['driver'] ?? '';
            $db = strtolower((string) ($connection['database'] ?? ''));
            $url = (string) ($connection['url'] ?? '');

            if ($url !== '') {
                $problems[] = "connection '{$name}' has a URL set";
            }
            if (in_array($db, self::LIVE_DATABASES, true)) {
                $problems[] = "connection '{$name}' points to database '{$db}'";
            }
            if ($name === $default && $driver !== 'sqlite' && ! str_contains($db, 'test')) {
                $problems[] = "default connection '{$name}' ({$driver}) uses database '{$db}', which is not a test database";
            }
            if ($name === $default && $driver === 'sqlite' && $db !== ':memory:' && ! str_contains($db, 'test')) {
                $problems[] = "default sqlite connection uses file '{$db}' instead of :memory:";
            }
        }

        if ($problems === []) {
            return;
        }

        $message = "\n\nREFUSING TO RUN TESTS: they could reach the live PocketDev database.\n  - "
            .implode("\n  - ", $problems)
            ."\nTests must use sqlite :memory: (default) or a separate test database"
            ." (PD_DB_TEST_DATABASE=pocket-dev-test). See tests/TestCase.php.\n\n";

        fwrite(STDERR, $message);
        exit(1);
    }
}
