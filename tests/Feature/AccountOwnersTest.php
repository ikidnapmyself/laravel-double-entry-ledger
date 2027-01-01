<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Accounts\AccountOwners;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Balances;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\OwnerConflict;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;

function walletOf(string $name): LedgerAccount
{
    return LedgerAccount::query()->where('code', 'wallet')->where('owner_key', ownerKey($name))->sole();
}

/**
 * Turns every posting after a seq into one that release 0.2.0 wrote.
 */
function asVersionOne(int $after = 0): void
{
    $previous = null;

    foreach (LedgerTransaction::query()->where('ledger', 'credit')->where('seq', '>', $after)->orderBy('seq')->get() as $transaction) {
        $transaction->hash_version = 1;
        $transaction->prev_hash = $previous ?? $transaction->prev_hash;
        $previous = Chain::hash($transaction->prev_hash, $transaction->canonical($transaction->canonicalEntries()));
        DB::table('ledger_transactions')->where('id', $transaction->id)->update(['hash_version' => 1, 'prev_hash' => $transaction->prev_hash, 'hash' => $previous]);
    }

    DB::table('ledger_heads')->where('chain', 'credit')->update(['hash' => $previous]);
}

it('finds an account changed behind the model', function (array $change) {
    postGrant('ann', 500, 'a');

    DB::table('ledger_accounts')->where('id', walletOf('ann')->id)->update($change);

    expect(app(Verifier::class)->verify())->toContain('credit seq 1: hash does not match its contents.');
})->with([
    'owner key' => [['owner_key' => 'actor:999']],
    'owner type' => [['owner_type' => 'other']],
    'owner id' => [['owner_id' => '999']],
    'code' => [['code' => 'bonus']],
    'currency' => [['currency' => 'USD']],
    'negative balance rule' => [['allows_negative' => true]],
]);

it('replaces an owner and still verifies', function () {
    postGrant('ann', 500, 'a');
    $account = app(AccountOwners::class)->replace(walletOf('ann'), actor('bob'), 'merged accounts', actor('admin'));
    postSpend('bob', 200);
    $record = AuditEntry::query()->where('action', AccountOwners::ACTION)->sole();

    expect($account->owner->is(actor('bob')))->toBeTrue()
        ->and(app(Balances::class)->balance('credit', 'wallet', 'EUR', actor('bob')))->toBe(300)
        ->and(app(Balances::class)->balance('credit', 'wallet', 'EUR', actor('ann')))->toBe(0)
        ->and($record->reason)->toBe('merged accounts')
        ->and($record->actor_id)->toBe((string) actor('admin')->id)
        ->and($record->subject_id)->toBe($account->id)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('replaces an owner more than once, with postings in between and before a first one', function () {
    postGrant('ann', 500, 'a');
    app(AccountOwners::class)->replace(walletOf('ann'), actor('bob'), 'merged');
    app(AccountOwners::class)->replace(walletOf('bob'), actor('carl'), 'merged again');
    postGrant('carl', 100, 'b');
    app(AccountOwners::class)->replace(walletOf('carl'), 'erased:1', 'erasure request');

    $account = LedgerAccount::query()->where('owner_key', 'erased:1')->sole();
    expect($account->owner_type)->toBeNull()
        ->and($account->owner_id)->toBeNull()
        ->and($account->cached_balance)->toBe(600)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('leaves the erased owner out of the audit log', function () {
    postGrant('ann', 500, 'a');
    $key = ownerKey('ann');
    app(AccountOwners::class)->replace(walletOf('ann'), 'erased:1', 'erasure request');

    expect(json_encode(DB::table('ledger_audit_log')->get()))->not->toContain($key)
        ->and(array_keys(AuditEntry::query()->sole()->payload))->toEqualCanonicalizing(['seq', 'from', 'to']);
});

it('verifies a replaced owner from the last close', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    postGrant('ann', 500, 'sept');
    app(AccountOwners::class)->replace(walletOf('ann'), actor('bob'), 'merged');
    $this->travelTo(CarbonImmutable::parse('2026-10-07 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    postSpend('bob', 100);
    app(AccountOwners::class)->replace(walletOf('bob'), 'erased:1', 'erasure request');

    expect(app(Verifier::class)->verify())->toBe([])
        ->and(app(Verifier::class)->verifySinceLastClose())->toBe([]);
});

it('finds an owner changed after a recorded replacement', function () {
    postGrant('ann', 500, 'a');
    $account = app(AccountOwners::class)->replace(walletOf('ann'), 'erased:1', 'erasure request');
    DB::table('ledger_accounts')->where('id', $account->id)->update(['owner_key' => 'actor:999']);

    expect(app(Verifier::class)->verify())->toBe(['Account wallet/actor:999/EUR: differs from its last recorded owner replacement.']);
});

it('refuses a replacement it cannot record or keep apart', function () {
    postGrant('ann', 500, 'a');
    postGrant('bob', 500, 'b');
    $owners = app(AccountOwners::class);
    $issuance = LedgerAccount::query()->where('code', 'system.issuance')->sole();

    expect(fn () => $owners->replace(walletOf('ann'), actor('bob'), 'merged'))->toThrow(OwnerConflict::class)
        ->and(fn () => $owners->replace(walletOf('ann'), 'erased:1', ' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $owners->replace(walletOf('ann'), 'system', 'take over'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $owners->replace(walletOf('ann'), '', 'empty'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $owners->replace($issuance, actor('carl'), 'take over'))->toThrow(InvalidArgumentException::class);
    $owners->replace(walletOf('ann'), actor('ann'), 'no change');
    expect(AuditEntry::query()->count())->toBe(0)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('continues a version 1 chain with version 2 postings', function () {
    postGrant('ann', 500, 'a');
    asVersionOne();
    DB::table('ledger_accounts')->where('id', walletOf('ann')->id)->update(['owner_key' => 'closed:1', 'owner_type' => null, 'owner_id' => null]);
    expect(app(Verifier::class)->verify())->toBe([]);

    $next = postGrant('bob', 100, 'b');

    expect($next->hash_version)->toBe(2)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('accepts version 1 postings for a day after the first version 2 one, for servers still on the old release', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    postGrant('ann', 500, 'a');
    $this->travelTo(CarbonImmutable::parse('2026-09-16 12:00', 'UTC'));
    postGrant('ann', 100, 'b');
    asVersionOne(after: 1);
    expect(app(Verifier::class)->verify())->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-09-16 12:01', 'UTC'));
    postGrant('ann', 100, 'c');
    asVersionOne(after: 2);
    expect(app(Verifier::class)->verify())->toBe(['credit seq 3: hashed with version 1 after the ledger moved to version 2.']);

    $this->travelTo(CarbonImmutable::parse('2026-09-17 12:00', 'UTC'));
    postGrant('ann', 100, 'd');
    expect(app(Verifier::class)->verify())->toBe(['credit seq 3: hashed with version 1 after the ledger moved to version 2.']);
});

it('unlinks a model when its key is kept as a plain one, and links it again', function () {
    postGrant('ann', 500, 'a');
    $key = ownerKey('ann');
    $unlinked = app(AccountOwners::class)->replace(walletOf('ann'), $key, 'unlink');

    expect([$unlinked->owner_key, $unlinked->owner_type, $unlinked->owner_id])->toBe([$key, null, null])
        ->and(AuditEntry::query()->count())->toBe(1)
        ->and(app(Verifier::class)->verify())->toBe([]);

    $linked = app(AccountOwners::class)->replace($unlinked, actor('ann'), 'link');

    expect($linked->owner->is(actor('ann')))->toBeTrue()
        ->and(AuditEntry::query()->count())->toBe(2)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not cover up an owner changed behind the model', function () {
    postGrant('ann', 500, 'a');
    DB::table('ledger_accounts')->where('id', walletOf('ann')->id)->update(['owner_id' => '999']);
    app(AccountOwners::class)->replace(walletOf('ann'), actor('ann'), 'repair');

    expect(app(Verifier::class)->verify())->toContain('credit seq 1: hash does not match its contents.');
});

it('verifies with the same number of queries however many owners were replaced', function () {
    foreach (['ann', 'bob', 'carl', 'dora'] as $name) {
        postGrant($name, 100, $name);
    }

    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(app(Verifier::class)->verify())->toBe([]);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    app(AccountOwners::class)->replace(walletOf('ann'), 'erased:ann', 'erasure request');
    $one = $queries();

    foreach (['bob', 'carl', 'dora'] as $name) {
        app(AccountOwners::class)->replace(walletOf($name), "erased:{$name}", 'erasure request');
    }

    expect($queries())->toBe($one);
});

it('checks replacements recorded before the last close against the audit chain', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    postGrant('ann', 500, 'sept');
    app(AccountOwners::class)->replace(walletOf('ann'), actor('bob'), 'merged');
    $this->travelTo(CarbonImmutable::parse('2026-10-07 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    $posting = postSpend('bob', 100);
    expect(app(Verifier::class)->verifySinceLastClose())->toBe([]);

    $account = walletOf('bob');
    $from = $account->identity();
    $account->fill(['owner_key' => ownerKey('carl'), 'owner_id' => (string) actor('carl')->id]);
    DB::table('ledger_accounts')->where('id', $account->id)->update($account->only('owner_key', 'owner_id'));
    DB::table('ledger_audit_log')->where('action', AccountOwners::ACTION)->update(['payload' => json_encode(['seq' => $posting->seq, 'from' => $from, 'to' => $account->identity()])]);

    expect(app(Verifier::class)->verifySinceLastClose())->toBe(['audit seq 1: hash does not match its contents.']);
});

it('refuses a version 1 posting backdated into the day after the first version 2 one', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    postGrant('ann', 500, 'a');
    $this->travelTo(CarbonImmutable::parse('2026-09-20 12:00', 'UTC'));
    postGrant('ann', 100, 'b');
    $backdated = postGrant('ann', 100, 'c');
    DB::table('ledger_transactions')->where('id', $backdated->id)->update(['created_at' => '2026-09-16 11:00:00.000000']);
    asVersionOne(after: 2);

    expect(app(Verifier::class)->verify())->toBe(['credit seq 3: hashed with version 1 after the ledger moved to version 2.']);
});

it('reports a replacement record with values of the wrong type instead of stopping', function (array $change) {
    postGrant('ann', 500, 'a');
    app(AccountOwners::class)->replace(walletOf('ann'), 'erased:1', 'erasure request');
    $record = AuditEntry::query()->sole();
    DB::table('ledger_audit_log')->where('id', $record->id)->update(['payload' => json_encode([...$record->payload, ...$change])]);

    expect(app(Verifier::class)->verify())->toContain('audit seq 1: hash does not match its contents.')
        ->and(AuditEntry::query()->where('action', 'ledger.verification_failed')->exists())->toBeTrue();
})->with([
    'from' => [['from' => ['x']]],
    'to' => [['to' => ['x']]],
    'seq' => [['seq' => ['x']]],
]);

it('reports a replacement record that names no account', function (?string $subject) {
    postGrant('ann', 500, 'a');
    app(AccountOwners::class)->replace(walletOf('ann'), 'erased:1', 'erasure request');
    DB::table('ledger_audit_log')->update(['subject_id' => $subject]);

    expect(app(Verifier::class)->verify())->toContain('audit seq 1: hash does not match its contents.');
})->with(['none' => [null], 'not a uuid' => ['x']]);
