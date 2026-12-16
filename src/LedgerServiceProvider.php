<?php

namespace Ikidnapmyself\DoubleEntryLedger;

use Ikidnapmyself\DoubleEntryLedger\Anchors\Anchor;
use Ikidnapmyself\DoubleEntryLedger\Anchors\Anchoring;
use Ikidnapmyself\DoubleEntryLedger\Anchors\DiskAnchor;
use Ikidnapmyself\DoubleEntryLedger\Console\LedgerClosePeriod;
use Ikidnapmyself\DoubleEntryLedger\Console\LedgerKeygen;
use Ikidnapmyself\DoubleEntryLedger\Console\LedgerReverse;
use Ikidnapmyself\DoubleEntryLedger\Console\LedgerVerify;
use Ikidnapmyself\DoubleEntryLedger\Fx\ExchangeRates;
use Ikidnapmyself\DoubleEntryLedger\Fx\FixedExchangeRates;
use Ikidnapmyself\DoubleEntryLedger\Signing\Signer;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class LedgerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ledger.php', 'ledger');

        $this->app->singleton(Anchoring::class, fn (Application $app): Anchoring => new Anchoring($this->anchor($app), $app->make(Signer::class)));

        $this->app->bind(ExchangeRates::class, function (Application $app): ExchangeRates {
            $class = $app->make(Repository::class)->get('ledger.exchange_rates');

            if ($class === null) {
                return new FixedExchangeRates;
            }

            $rates = is_string($class) ? $app->make($class) : null;

            return $rates instanceof ExchangeRates ? $rates : throw new InvalidArgumentException('ledger.exchange_rates must be null or a class that implements '.ExchangeRates::class.'.');
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/ledger.php' => config_path('ledger.php')], 'ledger-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'ledger-migrations');

            $this->commands([LedgerVerify::class, LedgerReverse::class, LedgerClosePeriod::class, LedgerKeygen::class]);
        }
    }

    private function anchor(Application $app): ?Anchor
    {
        $config = $app->make(Repository::class);
        $driver = $config->get('ledger.anchor.driver');

        if ($driver === null || $driver === '') {
            return null;
        }

        if ($driver === 'disk') {
            $disk = $config->get('ledger.anchor.disk');
            $path = $config->get('ledger.anchor.path', 'ledger-heads');

            if (! is_string($disk) || $disk === '') {
                throw new InvalidArgumentException('Set ledger.anchor.disk to anchor heads on a disk.');
            }

            return new DiskAnchor(Storage::disk($disk), is_string($path) ? $path : 'ledger-heads');
        }

        $anchor = is_string($driver) ? $app->make($driver) : null;

        return $anchor instanceof Anchor ? $anchor : throw new InvalidArgumentException('ledger.anchor.driver must be disk, null or a class that implements '.Anchor::class.'.');
    }
}
