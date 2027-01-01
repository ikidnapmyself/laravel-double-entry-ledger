<?php

use Ikidnapmyself\DoubleEntryLedger\Chain\Ledgers;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\UnknownLedger;

it('reads the genesis of a ledger with a dot in its name', function () {
    config(['ledger.ledgers' => ['shop.nl' => ['genesis' => str_repeat('a', 64)], 'shop' => null]]);

    expect(app(Ledgers::class)->genesis('shop.nl'))->toBe(str_repeat('a', 64))
        ->and(app(Ledgers::class)->genesis('shop'))->toBe(str_repeat('0', 64));
});

it('reads the decimals of a ledger', function () {
    config(['ledger.ledgers' => ['house.nl' => ['decimals' => 9], 'points' => ['decimals' => 0], 'general' => ['genesis' => null], 'bare' => null]]);

    expect(app(Ledgers::class)->decimals('house.nl'))->toBe(9)
        ->and(app(Ledgers::class)->decimals('points'))->toBe(0)
        ->and(app(Ledgers::class)->decimals('general'))->toBeNull()
        ->and(app(Ledgers::class)->decimals('bare'))->toBeNull();
});

it('refuses decimals that are not a count', function (mixed $decimals) {
    config(['ledger.ledgers' => ['house' => ['decimals' => $decimals]]]);

    app(Ledgers::class)->decimals('house');
})->with([-1, '9', 2.5])->throws(UnknownLedger::class);
