<?php

namespace VojtechVanek\IdempotentTools;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use VojtechVanek\IdempotentTools\Contracts\ClaimStore;
use VojtechVanek\IdempotentTools\Stores\DatabaseClaimStore;

class IdempotentToolsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/idempotent-tools.php', 'idempotent-tools');

        $this->app->singleton(ClaimStore::class, fn (Application $app): ClaimStore => new DatabaseClaimStore(
            $app->make('db'),
            $app->make('config')->get('idempotent-tools.connection'),
            $app->make('config')->get('idempotent-tools.table'),
        ));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'idempotent-tools');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/idempotent-tools.php' => $this->app->configPath('idempotent-tools.php'),
        ], 'idempotent-tools-config');

        $this->publishes([
            __DIR__.'/../resources/lang' => $this->app->langPath('vendor/idempotent-tools'),
        ], 'idempotent-tools-lang');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
        ], 'idempotent-tools-migrations');

        $this->commands([
            Console\PendingCommand::class,
            Console\ResolveCommand::class,
            Console\PruneCommand::class,
        ]);
    }
}
