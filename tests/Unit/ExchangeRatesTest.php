<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Fx\ExchangeRates;
use Ikidnapmyself\DoubleEntryLedger\Fx\FixedExchangeRates;

it('binds the source config names', function () {
    config(['ledger.exchange_rates' => FixedExchangeRates::class]);
    app()->bind(FixedExchangeRates::class, fn () => new FixedExchangeRates(['EUR/USD' => '1.08']));

    expect(app(ExchangeRates::class)->rate('EUR', 'USD', CarbonImmutable::now()))->toBe('1.08');
});

it('knows only that a currency equals itself without a source', function () {
    $rates = app(ExchangeRates::class);

    expect($rates->rate('EUR', 'EUR', CarbonImmutable::now()))->toBe('1')
        ->and($rates->rate('EUR', 'USD', CarbonImmutable::now()))->toBeNull();
});
