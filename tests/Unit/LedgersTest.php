<?php

use Ikidnapmyself\DoubleEntryLedger\Chain\Ledgers;

it('reads the genesis of a ledger with a dot in its name', function () {
    config(['ledger.ledgers' => ['shop.nl' => ['genesis' => str_repeat('a', 64)], 'shop' => null]]);

    expect(app(Ledgers::class)->genesis('shop.nl'))->toBe(str_repeat('a', 64))
        ->and(app(Ledgers::class)->genesis('shop'))->toBe(str_repeat('0', 64));
});
