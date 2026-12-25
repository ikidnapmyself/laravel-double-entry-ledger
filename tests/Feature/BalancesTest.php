<?php

use Ikidnapmyself\DoubleEntryLedger\Accounts\Balances;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerEntry;

it('reads an owner balance and a system balance', function () {
    postGrant('ann', 500, 'a');
    postSpend('ann', 200);
    $balances = app(Balances::class);

    expect($balances->balance('credit', 'wallet', 'EUR', actor('ann')))->toBe(300)
        ->and($balances->balance('credit', 'revenue', 'EUR'))->toBe(200)
        ->and($balances->account('credit', 'wallet', 'EUR', actor('ann'))?->cached_balance)->toBe(300);
});

it('reads 0 for an account that does not exist, without creating it', function () {
    $balances = app(Balances::class);

    expect($balances->balance('credit', 'wallet', 'USD', actor('bob')))->toBe(0)
        ->and($balances->account('credit', 'wallet', 'USD', actor('bob')))->toBeNull()
        ->and($balances->history('credit', 'wallet', 'USD', actor('bob'))->total())->toBe(0)
        ->and(LedgerAccount::query()->count())->toBe(0);
});

it('pages the history newest first, each entry with its transaction', function () {
    postGrant('ann', 500, 'a');
    postSpend('ann', 100);
    postSpend('ann', 50);

    $page = app(Balances::class)->history('credit', 'wallet', 'EUR', actor('ann'), perPage: 2);
    $second = app(Balances::class)->history('credit', 'wallet', 'EUR', actor('ann'), perPage: 2, page: 2);

    expect($page->total())->toBe(3)
        ->and(array_map(fn (LedgerEntry $entry): int => $entry->amount, $page->items()))->toBe([-50, -100])
        ->and($page->items()[0]->transaction->seq)->toBe(3)
        ->and(array_map(fn (LedgerEntry $entry): int => $entry->amount, $second->items()))->toBe([500]);
});

it('keeps currencies apart', function () {
    postGrant('ann', 500, 'eur');
    postGrant('ann', 700, 'usd', 'USD');

    expect(app(Balances::class)->balance('credit', 'wallet', 'USD', actor('ann')))->toBe(700);
});
