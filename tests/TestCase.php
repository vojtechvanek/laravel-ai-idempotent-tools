<?php

namespace VojtechVanek\IdempotentTools\Tests;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Laravel\Ai\AiServiceProvider;
use Orchestra\Testbench\TestCase as Base;
use VojtechVanek\IdempotentTools\IdempotentToolsServiceProvider;

abstract class TestCase extends Base
{
    // Not RefreshDatabase: it wraps each test in a transaction, which the database store refuses.
    use DatabaseMigrations;

    private static ?string $sqliteFile = null;

    protected function getPackageProviders($app): array
    {
        return [AiServiceProvider::class, IdempotentToolsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app->afterResolving('migrator', fn ($migrator) => $migrator->path(__DIR__.'/../database/migrations'));

        if (env('DB_CONNECTION', 'sqlite') !== 'sqlite') {
            return;
        }

        // A file, so the forked processes of the race test share one database.
        if (self::$sqliteFile === null) {
            self::$sqliteFile = sys_get_temp_dir().'/idempotent-tools-'.getmypid().'.sqlite';
            touch(self::$sqliteFile);
            register_shutdown_function(fn () => @unlink((string) self::$sqliteFile));
        }

        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => self::$sqliteFile,
            'busy_timeout' => 5000,
        ]);
    }
}
