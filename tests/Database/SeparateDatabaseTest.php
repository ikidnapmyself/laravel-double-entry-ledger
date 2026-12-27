<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Balances;
use Ikidnapmyself\DoubleEntryLedger\Events\TransactionPosted;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodStatus;
use Ikidnapmyself\DoubleEntryLedger\Reports\LedgerOverview;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

it('creates every table with the prefix on the ledger connection', function () {
    $tables = ['periods', 'heads', 'accounts', 'transactions', 'entries', 'balance_checkpoints', 'imported_keys', 'audit_log'];

    foreach ($tables as $table) {
        expect(Schema::connection('ledger')->hasTable("acct_ledger_{$table}"))->toBeTrue();
    }

    expect(Schema::connection('ledger')->hasTable('ledger_transactions'))->toBeFalse()
        ->and((new LedgerTransaction)->getConnectionName())->toBe('ledger')
        ->and((new LedgerTransaction)->getTable())->toBe('acct_ledger_transactions');
});

it('keeps the ledger off the default connection', function () {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Only SQLite gives the second connection a database of its own.');
    }

    expect(Schema::hasTable('acct_ledger_transactions'))->toBeFalse();
});

it('posts, reads, closes and verifies with prefixed tables', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    postGrant('ann', 500, 'sept');
    $this->travelTo(CarbonImmutable::parse('2026-10-07 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    postSpend('ann', 100);

    $activity = app(LedgerOverview::class)->activity(CarbonImmutable::parse('2026-09-01'), CarbonImmutable::parse('2026-10-31'));

    expect(app(Balances::class)->balance('credit', 'wallet', 'EUR', actor('ann')))->toBe(400)
        ->and(app(Balances::class)->history('credit', 'wallet', 'EUR', actor('ann'))->total())->toBe(2)
        ->and($activity['postings'])->toBe(2)
        ->and(AccountingPeriod::query()->where('starts_on', '2026-09-01')->value('status'))->toBe(PeriodStatus::Closed)
        ->and(app(Verifier::class)->verify())->toBe([])
        ->and(app(Verifier::class)->verifySinceLastClose())->toBe([]);
});

it('dispatches after the ledger connection commits', function () {
    Event::fake([TransactionPosted::class]);

    DB::connection('ledger')->transaction(function () {
        postGrant('ann', 500, 'a');

        Event::assertNotDispatched(TransactionPosted::class);
    });

    Event::assertDispatchedTimes(TransactionPosted::class, 1);
});

it('verifies at repeatable read, reading the last closed period in the same snapshot', function () {
    $ledger = DB::connection('ledger');
    $ledger->enableQueryLog();
    app(Verifier::class)->verifySinceLastClose();
    $queries = array_column($ledger->getQueryLog(), 'query');
    $isolation = array_search('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', $queries, true);
    $since = array_key_first(array_filter($queries, fn (string $query): bool => str_contains($query, 'order by') && str_contains($query, 'starts_on') && str_contains($query, 'desc')));

    if ($ledger->getDriverName() === 'sqlite') {
        expect($isolation)->toBeFalse();
    } else {
        expect($isolation)->toBeInt()->and($since)->toBeGreaterThan($isolation);
    }
});
