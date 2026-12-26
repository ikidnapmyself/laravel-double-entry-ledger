<?php

use Ikidnapmyself\DoubleEntryLedger\Audit\Audit;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\FakePosting;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('passes a healthy ledger', function () {
    postGrant('ann', 500, 'a');
    postSpend('ann', 200);
    app(Audit::class)->record('test.event', reason: 'healthy');

    expect(app(Verifier::class)->verify())->toBe([]);
    $this->artisan('ledger:verify')->assertSuccessful();
});

it('passes an empty ledger', function () {
    expect(app(Verifier::class)->verify())->toBe([]);
});

it('finds an amount changed behind the model, even when it still balances', function () {
    $transaction = postGrant('ann', 500, 'a');
    postGrant('ann', 100, 'b');

    DB::table('ledger_entries')->where('transaction_id', $transaction->id)->update(['amount' => DB::raw('amount * 2')]);

    expect(app(Verifier::class)->verify())->toContain('credit seq 1: hash does not match its contents.')
        ->and(AuditEntry::query()->where('action', 'ledger.verification_failed')->exists())->toBeTrue();
    $this->artisan('ledger:verify')->assertFailed();
});

it('finds an overdraw flag set behind the model', function () {
    $transaction = postGrant('ann', 500, 'a');

    DB::table('ledger_entries')->where('transaction_id', $transaction->id)->update(['overdraws' => true]);

    expect(app(Verifier::class)->verify())->toContain('credit seq 1: hash does not match its contents.');
});

it('finds a transaction deleted behind the model', function () {
    postGrant('ann', 100, 'a');
    $middle = postGrant('ann', 100, 'b');
    postGrant('ann', 100, 'c');

    DB::table('ledger_entries')->where('transaction_id', $middle->id)->delete();
    DB::table('ledger_transactions')->where('id', $middle->id)->delete();

    expect(app(Verifier::class)->verify())->toContain('credit: expected seq 2, found 3.')
        ->toContain('Account wallet/'.ownerKey('ann').'/EUR: cached 300, entries 200.');
});

it('finds a missing ledger head', function () {
    postGrant('ann', 100, 'a');

    DB::table('ledger_heads')->where('chain', 'credit')->delete();

    expect(app(Verifier::class)->verify())->toContain('credit: head missing.');
});

it('refuses to post onto a chain whose head was deleted', function () {
    postGrant('ann', 100, 'a');

    DB::table('ledger_heads')->where('chain', 'credit')->delete();

    expect(fn () => postGrant('ann', 100, 'b'))->toThrow(UniqueConstraintViolationException::class);
});

it('finds a ledger head that does not match the chain', function () {
    postGrant('ann', 100, 'a');

    DB::table('ledger_heads')->where('chain', 'credit')->update(['hash' => str_repeat('f', 64)]);

    expect(app(Verifier::class)->verify())->toContain('credit: head does not match the chain.');
});

it('walks past a ledger head moved back to an earlier transaction', function () {
    postGrant('ann', 100, 'a');
    $second = postGrant('ann', 100, 'b');
    postGrant('ann', 100, 'c');

    DB::table('ledger_heads')->where('chain', 'credit')->update(['seq' => 2, 'hash' => $second->hash]);

    expect(app(Verifier::class)->verify())->toContain('credit: head does not match the chain.');
});

it('finds an account driven negative behind the model', function () {
    $transaction = app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -100],
        ['code' => 'purchased', 'owner' => 'ann', 'amount' => 100],
    ], 'purchased'));
    $account = LedgerAccount::query()->where('code', 'purchased')->firstOrFail();

    DB::table('ledger_entries')->where('transaction_id', $transaction->id)->where('account_id', $account->id)->update(['amount' => -100]);
    DB::table('ledger_accounts')->where('id', $account->id)->update(['cached_balance' => -100]);

    expect(app(Verifier::class)->verify())->toContain('credit seq 1: takes account purchased/'.ownerKey('ann').'/EUR to -100 without an overdraw.');
});

it('finds an unauthorized overdraft on an account that once overdrew with leave', function () {
    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => -50, 'overdraws' => true],
        ['code' => 'revenue', 'owner' => 'system', 'amount' => 50],
    ], 'charge'));
    postGrant('ann', 60, 'top-up');
    $spend = postSpend('ann', 5);
    $wallet = LedgerAccount::query()->where('code', 'wallet')->firstOrFail();

    DB::table('ledger_entries')->where('transaction_id', $spend->id)->update(['amount' => DB::raw('amount * 8')]);
    DB::table('ledger_accounts')->where('id', $wallet->id)->update(['cached_balance' => -30]);

    expect(app(Verifier::class)->verify())->toContain('credit seq 3: takes account wallet/'.ownerKey('ann').'/EUR to -30 without an overdraw.');
});

it('verifies rows written under another app timezone', function () {
    date_default_timezone_set('Europe/Amsterdam');

    try {
        postGrant('ann', 500, 'a');
        app(Audit::class)->record('test.event');
    } finally {
        date_default_timezone_set('UTC');
    }

    expect(app(Verifier::class)->verify())->toBe([]);

    date_default_timezone_set('America/New_York');

    try {
        expect(app(Verifier::class)->verify())->toBe([]);
    } finally {
        date_default_timezone_set('UTC');
    }
});

it('reads the whole run, the last closed period included, at repeatable read', function () {
    DB::enableQueryLog();
    app(Verifier::class)->verifySinceLastClose();
    $queries = array_column(DB::getQueryLog(), 'query');

    expect(in_array('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', $queries, true))->toBe(DB::getDriverName() !== 'sqlite');
});

it('finds a ledger that does not sum to zero in a currency', function () {
    $transaction = postGrant('ann', 100, 'a', 'USD');
    $account = LedgerAccount::query()->where('owner_key', ownerKey('ann'))->firstOrFail();

    DB::table('ledger_entries')->where('transaction_id', $transaction->id)->where('account_id', $account->id)->update(['amount' => 150]);

    expect(app(Verifier::class)->verify())->toContain('Ledger credit sums to 50 USD, not zero.')
        ->toContain('credit seq 1: USD entries do not sum to zero.');
});

it('finds a deleted audit entry', function () {
    app(Audit::class)->record('test.event', reason: 'first');
    app(Audit::class)->record('test.event', reason: 'second');
    app(Audit::class)->record('test.event', reason: 'third');

    DB::table('ledger_audit_log')->where('seq', 2)->delete();

    expect(app(Verifier::class)->verify())->toContain('audit: expected seq 2, found 3.');
});

it('walks past an audit head moved back to an earlier entry', function () {
    app(Audit::class)->record('test.event', reason: 'first');
    $second = app(Audit::class)->record('test.event', reason: 'second');
    app(Audit::class)->record('test.event', reason: 'third');

    DB::table('ledger_heads')->where('chain', 'audit')->update(['seq' => 2, 'hash' => $second->hash]);

    expect(app(Verifier::class)->verify())->toContain('audit: head does not match the chain.');
    $this->artisan('ledger:verify')->assertFailed();
});

it('still verifies after an owner key is replaced', function () {
    postGrant('ann', 100, 'a');

    LedgerAccount::query()->where('owner_key', ownerKey('ann'))->update(['owner_key' => 'closed:'.Str::random(16)]);

    expect(app(Verifier::class)->verify())->toBe([]);
});

it('finds a changed audit entry', function () {
    app(Audit::class)->record('test.event', reason: 'original');

    DB::table('ledger_audit_log')->update(['reason' => 'edited']);

    expect(app(Verifier::class)->verify())->toContain('audit seq 1: hash does not match its contents.');
});

it('hashes an audit payload the same after the database reorders its keys', function () {
    app(Audit::class)->record('test.event', payload: ['zeta' => 1, 'alpha' => ['b' => 2, 'a' => 1]]);

    DB::table('ledger_audit_log')->update(['payload' => json_encode(['alpha' => ['a' => 1, 'b' => 2], 'zeta' => 1])]);

    expect(app(Verifier::class)->verify())->toBe([]);
});

it('finds a cached balance that disagrees with the entries', function () {
    postGrant('ann', 100, 'a');

    LedgerAccount::query()->where('owner_key', ownerKey('ann'))->update(['cached_balance' => 999]);

    expect(app(Verifier::class)->verify())->toContain('Account wallet/'.ownerKey('ann').'/EUR: cached 999, entries 100.');
});
