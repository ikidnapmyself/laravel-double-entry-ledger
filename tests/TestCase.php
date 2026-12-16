<?php

namespace Ikidnapmyself\DoubleEntryLedger\Tests;

use Ikidnapmyself\DoubleEntryLedger\LedgerServiceProvider;
use Illuminate\Database\Eloquent\Relations\Relation;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [LedgerServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $driver = env('DB_CONNECTION', 'sqlite');

        $app['config']->set('database.default', $driver);
        $app['config']->set("database.connections.{$driver}.database", env('DB_DATABASE', $driver === 'sqlite' ? ':memory:' : 'ledger_test'));

        foreach (['host' => 'DB_HOST', 'port' => 'DB_PORT', 'username' => 'DB_USERNAME', 'password' => 'DB_PASSWORD'] as $key => $variable) {
            if (env($variable) !== null) {
                $app['config']->set("database.connections.{$driver}.{$key}", env($variable));
            }
        }

        $app['config']->set('ledger.ledgers', ['credit' => ['genesis' => null], 'cost' => ['genesis' => null]]);
        $app['config']->set('ledger.reversible_types', ['grant']);
        $app['config']->set('ledger.actor_model', Support\Actor::class);

        Relation::morphMap(['actor' => Support\Actor::class]);

        $app->afterResolving('migrator', fn ($migrator) => $migrator->path(__DIR__.'/Support/migrations'));
    }
}
