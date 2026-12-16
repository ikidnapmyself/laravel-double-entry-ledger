<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\AlreadyReversed;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\InsufficientBalance;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Postings\Reversals;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\FakePosting;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Forked writers need a database server.');
    }
});

it('keeps the chain gapless under concurrent postings', function () {
    foreach (range(0, 5) as $worker) {
        actor("worker {$worker}");
    }

    inParallel(6, fn (int $worker) => postGrant("worker {$worker}", 100, "grant:{$worker}"));

    expect(LedgerTransaction::query()->orderBy('seq')->pluck('seq')->all())->toBe([1, 2, 3, 4, 5, 6])
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('posts a repeated key once under concurrency', function () {
    actor('ann');

    inParallel(4, fn () => postGrant('ann', 1000, 'grant:ann'));

    expect(LedgerTransaction::query()->count())->toBe(1)
        ->and(balanceOf('ann'))->toBe(1000);
});

it('never takes a wallet below zero when spends race', function () {
    postGrant('ann', 300, 'grant:ann');

    inParallel(6, function () {
        try {
            postSpend('ann', 100);
        } catch (InsufficientBalance) {
        }
    });

    expect(balanceOf('ann'))->toBe(0)
        ->and(LedgerTransaction::query()->where('type', 'fake')->count())->toBe(3)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('reverses once when reversals race', function () {
    $grant = postGrant('ann', 300, 'grant:ann');

    inParallel(4, function () use ($grant) {
        try {
            app(Reversals::class)->reverse($grant, 'race');
        } catch (AlreadyReversed) {
        }
    });

    expect(LedgerTransaction::query()->where('reverses_id', $grant->id)->count())->toBe(1)
        ->and(balanceOf('ann'))->toBe(0)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('creates each period once when the first postings of a period race', function () {
    config(['ledger.periods.cadence' => 'weekly']);
    $this->travelTo(CarbonImmutable::parse('2026-09-30 12:00', 'UTC'));
    postGrant('ann', 1, 'first');
    $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00', 'UTC'));

    inParallel(6, fn (int $worker) => app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1, 'ledger' => $worker % 2 === 0 ? 'credit' : 'cost'],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1, 'ledger' => $worker % 2 === 0 ? 'credit' : 'cost'],
    ], "race:{$worker}", ledger: $worker % 2 === 0 ? 'credit' : 'cost')));

    expect(AccountingPeriod::query()->count())->toBe(4)
        ->and(LedgerTransaction::query()->count())->toBe(7)
        ->and(app(Verifier::class)->verify())->toBe([]);
});
