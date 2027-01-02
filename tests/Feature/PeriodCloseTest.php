<?php

use Ikidnapmyself\DoubleEntryLedger\Audit\Audit;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Events\LedgerVerified;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\BalanceCheckpoint;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodClose;
use Ikidnapmyself\DoubleEntryLedger\Periods\Periods;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodStatus;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\FakePosting;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function closeSeptember(): void
{
    test()->travelTo(now()->setDate(2026, 9, 15));
    postGrant('ann', 500, 'sept');

    test()->travelTo(now()->setDate(2026, 10, 7));
    test()->artisan('ledger:close-period')->assertSuccessful();
}

function period(string $startsOn): AccountingPeriod
{
    return AccountingPeriod::query()->where('starts_on', $startsOn)->firstOrFail();
}

it('closes a finished period with checkpoints and its chain heads', function () {
    $this->travelTo(now()->setDate(2026, 9, 15));
    $september = postGrant('ann', 500, 'sept');

    $this->travelTo(now()->setDate(2026, 10, 7));
    postGrant('ann', 100, 'oct');
    app(Audit::class)->record('test.event', reason: 'before the close');

    $this->artisan('ledger:close-period')->assertSuccessful();

    $period = period('2026-09-01');
    $wallet = LedgerAccount::query()->where('owner_key', ownerKey('ann'))->firstOrFail();
    $closeRecord = AuditEntry::query()->where('action', 'period.closed')->firstOrFail();

    expect($period->status)->toBe(PeriodStatus::Closed)
        ->and($period->closed_at)->not->toBeNull()
        ->and($period->signature)->toBeNull()
        ->and($period->heads['credit'] ?? null)->toEqual(['seq' => 1, 'hash' => $september->hash])
        ->and($period->heads['cost'] ?? null)->toEqual(['seq' => 0, 'hash' => Chain::GENESIS])
        ->and($period->heads[Chain::AUDIT]['seq'] ?? null)->toBe($closeRecord->seq - 1)
        ->and($closeRecord->subject_id)->toBe($period->id)
        ->and(BalanceCheckpoint::query()->where('period_id', $period->id)->where('account_id', $wallet->id)->value('balance'))->toBe(500)
        ->and(period('2026-10-01')->status)->toBe(PeriodStatus::Open)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('records who closed the period', function () {
    $this->travelTo(now()->setDate(2026, 9, 15));
    postGrant('ann', 500, 'sept');
    $this->travelTo(now()->setDate(2026, 10, 7));

    $period = app(PeriodClose::class)->close(period('2026-09-01'), actor('admin'));

    expect($period->closedBy->is(actor('admin')))->toBeTrue()
        ->and(AuditEntry::query()->where('action', 'period.closed')->sole()->actor_id)->toBe((string) actor('admin')->id);
});

it('refuses to close an earlier period after locking ledgers', function (bool $nested) {
    $this->travelTo(now()->setDate(2026, 2, 15));
    postGrant('ann', 1, 'february');
    $this->travelTo(now()->setDate(2026, 3, 10));
    DB::transaction(fn () => app(Periods::class)->holding());

    DB::transaction(function () use ($nested) {
        app(LedgerWriter::class)->lock('credit');
        $close = fn () => app(PeriodClose::class)->close(period('2026-02-01'));

        expect(fn () => $nested ? DB::transaction($close) : $close())
            ->toThrow(LogicException::class, 'Close earlier periods before calling LedgerWriter::lock().');
        expect($close)->toThrow(LogicException::class, 'Close earlier periods before calling LedgerWriter::lock().');
    });

    expect(period('2026-02-01')->status)->toBe(PeriodStatus::Open)
        ->and(BalanceCheckpoint::query()->exists())->toBeFalse()
        ->and(AuditEntry::query()->where('action', PeriodClose::ACTION)->exists())->toBeFalse()
        ->and(app(Verifier::class)->verify())->toBe([]);
})->with([false, true]);

it('allows closing an earlier period before locking ledgers', function () {
    $this->travelTo(now()->setDate(2026, 2, 15));
    postGrant('ann', 1, 'february');
    $this->travelTo(now()->setDate(2026, 3, 10));
    DB::transaction(fn () => app(Periods::class)->holding());

    DB::transaction(function () {
        app(PeriodClose::class)->close(period('2026-02-01'));
        app(LedgerWriter::class)->lock('credit');
        postGrant('ann', 1, 'march');
    });

    expect(period('2026-02-01')->status)->toBe(PeriodStatus::Closed)
        ->and(period('2026-03-01')->status)->toBe(PeriodStatus::Open)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('allows closing the pinned period and posting in its successor', function () {
    $this->travelTo(now()->setDate(2026, 2, 15));
    postGrant('ann', 1, 'february');

    DB::transaction(function () {
        app(LedgerWriter::class)->lock('credit');
        test()->travelTo(now()->setDate(2026, 3, 10));
        app(PeriodClose::class)->close(period('2026-02-01'));
        $posting = postGrant('ann', 1, 'march');

        expect($posting->period_id)->toBe(period('2026-03-01')->id);
    });

    expect(period('2026-02-01')->status)->toBe(PeriodStatus::Closed)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('checks close ordering again if a verification listener locks ledgers', function () {
    $this->travelTo(now()->setDate(2026, 2, 15));
    postGrant('ann', 1, 'february');
    $this->travelTo(now()->setDate(2026, 3, 10));
    DB::transaction(fn () => app(Periods::class)->holding());
    Event::listen(LedgerVerified::class, fn () => app(LedgerWriter::class)->lock('credit'));

    DB::transaction(function () {
        expect(fn () => app(PeriodClose::class)->close(period('2026-02-01')))
            ->toThrow(LogicException::class, 'Close earlier periods before calling LedgerWriter::lock().');
    });

    expect(period('2026-02-01')->status)->toBe(PeriodStatus::Open)
        ->and(BalanceCheckpoint::query()->exists())->toBeFalse();
});

it('closes and verifies a period with numeric ledger names', function () {
    config(['ledger.ledgers' => ['0' => [], '1' => [], '2026' => [], 'credit' => []]]);
    $this->travelTo(now()->setDate(2026, 9, 15));

    $transactions = [];
    foreach (['0', '1', '2026', 'credit'] as $ledger) {
        $transactions[$ledger] = app(LedgerWriter::class)->post(new FakePosting([
            ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -100],
            ['code' => 'wallet', 'owner' => 'ann', 'amount' => 100],
        ], "numeric:{$ledger}", ledger: $ledger));
    }

    $this->travelTo(now()->setDate(2026, 10, 7));
    $this->artisan('ledger:close-period')->assertSuccessful();

    $period = period('2026-09-01');
    $closeRecord = AuditEntry::query()->where('action', 'period.closed')->sole();

    expect($period->status)->toBe(PeriodStatus::Closed);
    foreach ($transactions as $ledger => $transaction) {
        expect($period->heads[$ledger])->toEqual(['seq' => 1, 'hash' => $transaction->hash])
            ->and($closeRecord->payload['heads'][$ledger])->toEqual($period->heads[$ledger]);
    }
    expect(app(Verifier::class)->verify())->toBe([])
        ->and(app(Verifier::class)->verifySinceLastClose())->toBe([]);
});

it('closes on the first day after the grace days', function () {
    $this->travelTo(now()->setDate(2026, 9, 15));
    postGrant('ann', 500, 'sept');

    $this->travelTo(now()->setDate(2026, 10, 5));
    $this->artisan('ledger:close-period')->assertSuccessful();
    expect(period('2026-09-01')->status)->toBe(PeriodStatus::Open);

    $this->travelTo(now()->setDate(2026, 10, 6));
    $this->artisan('ledger:close-period')->assertSuccessful();
    expect(period('2026-09-01')->status)->toBe(PeriodStatus::Closed);
});

it('refuses to close a period that has not ended', function () {
    $this->travelTo(now()->setDate(2026, 9, 15));
    postGrant('ann', 500, 'sept');

    app(PeriodClose::class)->close(period('2026-09-01'));
})->throws(LogicException::class, 'A period can close only after it ends.');

it('refuses to close a period twice', function () {
    closeSeptember();

    app(PeriodClose::class)->close(period('2026-09-01'));
})->throws(LogicException::class, 'Only an open period can close.');

it('refuses to close a period while an earlier one is open', function () {
    $this->travelTo(now()->setDate(2026, 9, 15));
    postGrant('ann', 500, 'sept');
    $this->travelTo(now()->setDate(2026, 10, 15));
    postGrant('ann', 100, 'oct');
    $this->travelTo(now()->setDate(2026, 11, 7));

    app(PeriodClose::class)->close(period('2026-10-01'));
})->throws(LogicException::class, 'Close earlier periods first.');

it('keeps the period open when verification fails', function () {
    $this->travelTo(now()->setDate(2026, 9, 15));
    $transaction = postGrant('ann', 500, 'sept');
    DB::table('ledger_entries')->where('transaction_id', $transaction->id)->update(['amount' => DB::raw('amount * 2')]);

    $this->travelTo(now()->setDate(2026, 10, 7));
    $this->artisan('ledger:close-period')->assertFailed();

    expect(period('2026-09-01')->status)->toBe(PeriodStatus::Open)
        ->and(BalanceCheckpoint::query()->exists())->toBeFalse();
});

it('finds published heads edited after the close', function () {
    closeSeptember();

    DB::table('ledger_periods')->where('starts_on', '2026-09-01')->update([
        'heads' => json_encode([
            'credit' => ['seq' => 1, 'hash' => str_repeat('f', 64)],
            'cost' => ['seq' => 0, 'hash' => Chain::GENESIS],
            Chain::AUDIT => ['seq' => 0, 'hash' => Chain::GENESIS],
        ]),
    ]);

    expect(app(Verifier::class)->verify())->toContain('credit seq 1: differs from a published period head.')
        ->toContain('Period 2026-09-01: heads differ from its close record.');
});

it('finds a closed period without a close record', function () {
    closeSeptember();

    DB::table('ledger_audit_log')->where('action', 'period.closed')->update(['action' => 'test.event']);

    expect(app(Verifier::class)->verify())->toContain('Period 2026-09-01: no close record.');
});

it('finds a chain truncated before a published head', function () {
    $this->travelTo(now()->setDate(2026, 9, 15));
    $transaction = postGrant('ann', 500, 'sept');
    $this->travelTo(now()->setDate(2026, 10, 7));
    $this->artisan('ledger:close-period')->assertSuccessful();

    DB::table('ledger_entries')->where('transaction_id', $transaction->id)->delete();
    DB::table('ledger_transactions')->where('id', $transaction->id)->delete();
    DB::table('ledger_heads')->where('chain', 'credit')->update(['seq' => 0, 'hash' => Chain::GENESIS]);
    DB::table('ledger_accounts')->update(['cached_balance' => 0]);
    DB::table('ledger_balance_checkpoints')->delete();

    expect(app(Verifier::class)->verify())->toBe(['credit: chain ends before published head seq 1.']);
});

it('finds a transaction written into a period after it closed', function () {
    closeSeptember();

    DB::table('ledger_periods')->where('starts_on', '2026-09-01')->update(['closed_at' => '2026-09-01 00:00:00']);

    expect(app(Verifier::class)->verify())->toContain('1 transactions were written into a period after it closed.');
});

it('finds a closed period without a close time', function () {
    closeSeptember();

    DB::table('ledger_periods')->where('starts_on', '2026-09-01')->update(['closed_at' => null]);

    expect(app(Verifier::class)->verify())->toContain('Period 2026-09-01: closed without a close time.');
});

it('finds a checkpoint that disagrees with the entries', function () {
    closeSeptember();

    $wallet = LedgerAccount::query()->where('owner_key', ownerKey('ann'))->firstOrFail();
    $issuance = LedgerAccount::query()->where('code', 'system.issuance')->firstOrFail();
    DB::table('ledger_balance_checkpoints')->where('account_id', $wallet->id)->update(['balance' => 499]);
    DB::table('ledger_balance_checkpoints')->where('account_id', $issuance->id)->delete();

    expect(app(Verifier::class)->verify())->toContain('Period 2026-09-01: checkpoint for account wallet/'.ownerKey('ann').'/EUR is 499, entries 500.')
        ->toContain('Period 2026-09-01: missing checkpoint for account system.issuance/system/EUR.');
});

it('finds closed periods that publish different hashes for one seq', function () {
    closeSeptember();
    $this->travelTo(now()->setDate(2026, 11, 7));
    postGrant('ann', 1, 'nov');
    $this->artisan('ledger:close-period')->assertSuccessful();

    expect(app(Verifier::class)->verify())->toBe([]);

    $october = period('2026-10-01');
    DB::table('ledger_periods')->where('id', $october->id)->update([
        'heads' => json_encode([...$october->heads ?? [], 'credit' => ['seq' => 1, 'hash' => str_repeat('f', 64)]]),
    ]);

    expect(app(Verifier::class)->verify())->toContain('credit: published heads disagree at seq 1.');
});

it('finds a transaction dated in an earlier period than the one before it', function () {
    $this->travelTo(now()->setDate(2026, 9, 15));
    $first = postGrant('ann', 500, 'sept');
    $this->travelTo(now()->setDate(2026, 10, 15));
    $second = postGrant('ann', 100, 'oct');

    DB::table('ledger_transactions')->where('id', $first->id)->update(['period_id' => $second->period_id]);
    DB::table('ledger_transactions')->where('id', $second->id)->update(['period_id' => $first->period_id]);

    expect(app(Verifier::class)->verify())->toContain('credit seq 2: dated in an earlier period than the transaction before it.');
});

it('closes nothing while the cadence is none', function () {
    config(['ledger.periods.cadence' => 'none']);
    $this->travelTo(now()->setDate(2026, 9, 15));
    postGrant('ann', 500, 'sept');
    $this->travelTo(now()->setDate(2027, 3, 1));

    $this->artisan('ledger:close-period')->assertSuccessful();

    expect(AccountingPeriod::query()->sole()->status)->toBe(PeriodStatus::Open)
        ->and(fn () => app(PeriodClose::class)->close(AccountingPeriod::query()->sole()))->toThrow(LogicException::class, 'A period without an end never closes.');
});
