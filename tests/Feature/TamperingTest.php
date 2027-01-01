<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\AppendOnlyViolation;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\SigningKeyMissing;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\VerificationFailed;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodClose;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodStatus;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Signing\Signer;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\FakePosting;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->keys = Signer::generate();
    config(['ledger.signing.secret_key' => $this->keys['secret_key']]);
});

function signedSeptember(): AccountingPeriod
{
    test()->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    postGrant('ann', 500, 'sept');
    test()->travelTo(CarbonImmutable::parse('2026-10-07 12:00', 'UTC'));
    test()->artisan('ledger:close-period')->assertSuccessful();

    return AccountingPeriod::query()->where('starts_on', '2026-09-01')->firstOrFail();
}

/**
 * Rewrites a transaction and every hash that depends on it, as someone with write access to the tables could.
 */
function rewriteChain(string $ledger = 'credit'): void
{
    $previous = Chain::GENESIS;

    foreach (LedgerTransaction::query()->where('ledger', $ledger)->orderBy('seq')->get() as $transaction) {
        $transaction->prev_hash = $previous;
        $previous = Chain::hash($previous, $transaction->canonical($transaction->canonicalEntries()));
        DB::table('ledger_transactions')->where('id', $transaction->id)->update(['prev_hash' => $transaction->prev_hash, 'hash' => $previous]);
    }

    DB::table('ledger_heads')->where('chain', $ledger)->update(['hash' => $previous]);
}

/**
 * Rewrites every audit hash after an edit to the log.
 */
function rewriteAudit(): void
{
    $previous = Chain::GENESIS;

    foreach (AuditEntry::query()->orderBy('seq')->get() as $entry) {
        $entry->prev_hash = $previous;
        $previous = Chain::hash($previous, $entry->canonical());
        DB::table('ledger_audit_log')->where('id', $entry->id)->update(['prev_hash' => $entry->prev_hash, 'hash' => $previous]);
    }

    DB::table('ledger_heads')->where('chain', Chain::AUDIT)->update(['hash' => $previous]);
}

function reopenSeptember(): void
{
    DB::table('ledger_balance_checkpoints')->delete();
    DB::table('ledger_periods')->where('starts_on', '2026-09-01')->update(['status' => 'open', 'heads' => null, 'signature' => null, 'signing_key_id' => null, 'closed_at' => null]);
}

it('finds a closed period set back to open', function () {
    signedSeptember();
    reopenSeptember();

    expect(app(Verifier::class)->verify())->toContain('Period 2026-09-01: has a close record but is open.')
        ->and(app(Verifier::class)->verifySinceLastClose())->toContain('Period 2026-09-01: has a close record but is open.');
});

it('compares the chain with the heads in the close record', function () {
    $period = signedSeptember();
    reopenSeptember();
    DB::table('ledger_entries')->update(['amount' => DB::raw('amount * 2')]);
    DB::table('ledger_accounts')->update(['cached_balance' => DB::raw('cached_balance * 2')]);
    rewriteChain();

    expect(app(Verifier::class)->verify())->toContain('credit seq 1: differs from a published period head.')
        ->and(fn () => app(PeriodClose::class)->close($period->refresh()))->toThrow(VerificationFailed::class);
    $this->artisan('ledger:close-period')->assertFailed();
    expect($period->refresh()->status)->toBe(PeriodStatus::Open);
});

it('finds a period closed twice', function () {
    $period = signedSeptember();
    $record = (array) DB::table('ledger_audit_log')->where('action', 'period.closed')->first();
    DB::table('ledger_audit_log')->insert([...$record, 'id' => '00000000-0000-7000-8000-000000000001', 'seq' => $record['seq'] + 1]);
    DB::table('ledger_heads')->where('chain', Chain::AUDIT)->update(['seq' => $record['seq'] + 1]);
    rewriteAudit();

    expect(app(Verifier::class)->verify())->toBe(["{$period->label()}: has 2 close records."]);
});

it('finds a close record whose period is gone', function () {
    signedSeptember();
    DB::table('ledger_audit_log')->where('action', 'period.closed')->update(['subject_id' => '00000000-0000-7000-8000-000000000002']);

    expect(app(Verifier::class)->verify())->toContain('The close record of period 00000000-0000-7000-8000-000000000002 has no period.');
});

it('finds a transaction added to a closed period with a backdated time', function (string $type, int $seq) {
    $period = signedSeptember();
    $late = $type === 'known' ? postGrant('ann', 100, 'late') : app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -100],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 100],
    ], 'late', ledger: 'cost'));
    $ledger = $late->ledger;
    DB::table('ledger_entries')->where('transaction_id', $late->id)->update(['period_id' => $period->id]);
    DB::table('ledger_transactions')->where('id', $late->id)->update(['period_id' => $period->id, 'created_at' => '2026-09-20 12:00:00.000000']);
    DB::table('ledger_balance_checkpoints')->delete();
    foreach (DB::table('ledger_entries')->selectRaw('account_id, sum(amount) as balance')->groupBy('account_id')->get() as $i => $row) {
        DB::table('ledger_balance_checkpoints')->insert(['id' => "00000000-0000-7000-8000-00000000001{$i}", 'account_id' => $row->account_id, 'period_id' => $period->id, 'balance' => $row->balance]);
    }
    rewriteChain($ledger);

    expect(app(Verifier::class)->verify())->toBe(["{$ledger} seq {$seq}: written into a closed period after its head."]);
})->with([['known', 2], ['empty at the close', 1]]);

it('finds a signature stripped from a period and its close record', function () {
    $period = signedSeptember();
    DB::table('ledger_periods')->where('id', $period->id)->update(['signature' => null, 'signing_key_id' => null]);
    DB::table('ledger_audit_log')->where('action', 'period.closed')->update(['payload' => json_encode(['heads' => $period->heads, 'signature' => null, 'key_id' => null])]);
    rewriteAudit();

    $failure = ['Period 2026-09-01: not signed. If it closed before you had a key, set ledger.signing.required_from to the first period that was signed.'];
    expect(app(Verifier::class)->verify())->toBe($failure);

    config(['ledger.signing.secret_key' => null, 'ledger.signing.public_key' => $this->keys['public_key']]);
    expect(app(Verifier::class)->verify())->toBe($failure);

    config(['ledger.signing.public_key' => null, 'ledger.signing.required_from' => '2026-09-01']);
    expect(app(Verifier::class)->verify())->toBe($failure);
});

it('accepts periods closed before the first one that must be signed', function () {
    config(['ledger.signing.secret_key' => null]);
    signedSeptember();
    config(['ledger.signing.secret_key' => $this->keys['secret_key'], 'ledger.signing.required_from' => '2026-10-01']);

    expect(app(Verifier::class)->verify())->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-10-15 12:00', 'UTC'));
    postGrant('ann', 100, 'oct');
    $this->travelTo(CarbonImmutable::parse('2026-11-07 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();

    expect(AccountingPeriod::query()->where('starts_on', '2026-10-01')->sole()->signature)->not->toBeNull()
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses to close a period unsigned when it must be signed', function () {
    config(['ledger.signing.secret_key' => null, 'ledger.signing.public_key' => $this->keys['public_key']]);
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    postGrant('ann', 500, 'sept');
    $this->travelTo(CarbonImmutable::parse('2026-10-07 12:00', 'UTC'));
    $period = AccountingPeriod::query()->sole();

    expect(fn () => app(PeriodClose::class)->close($period))->toThrow(SigningKeyMissing::class);
    $this->artisan('ledger:close-period')->expectsOutputToContain('must be signed')->assertFailed();
    expect($period->refresh()->status)->toBe(PeriodStatus::Open)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses a first signed period that is not a date', function (string $date) {
    config(['ledger.signing.required_from' => $date]);
    signedSeptember();
})->with(['October', '2026-02-29', '2026-13-01'])
    ->throws(InvalidArgumentException::class, 'ledger.signing.required_from');

it('reports rows with an unknown hash version', function () {
    signedSeptember();
    DB::table('ledger_transactions')->update(['hash_version' => 99]);
    DB::table('ledger_audit_log')->update(['hash_version' => 99]);

    expect(app(Verifier::class)->verify())->toBe([
        'credit seq 1: unknown hash version 99.',
        'audit seq 1: unknown hash version 99.',
    ]);
});

it('refuses bulk edits of append-only rows through the model', function (Closure $edit) {
    postGrant('ann', 500, 'a');

    expect(fn () => $edit(LedgerTransaction::query()->sole()))->toThrow(AppendOnlyViolation::class)
        ->and(app(Verifier::class)->verify())->toBe([]);
})->with([
    'update' => [fn () => LedgerTransaction::query()->where('seq', 1)->update(['reason' => 'edited'])],
    'update of a relation' => [fn (LedgerTransaction $transaction) => $transaction->entries()->update(['amount' => 0])],
    'quiet update' => [fn (LedgerTransaction $transaction) => $transaction->forceFill(['reason' => 'edited'])->saveQuietly()],
    'quiet delete' => [fn (LedgerTransaction $transaction) => $transaction->deleteQuietly()],
    'delete' => [fn () => LedgerEntry::query()->delete()],
    'force delete' => [fn () => LedgerEntry::query()->forceDelete()],
    'truncate' => [fn () => LedgerEntry::query()->truncate()],
    'increment' => [fn () => LedgerEntry::query()->increment('amount')],
    'decrement' => [fn () => LedgerEntry::query()->decrement('amount')],
    'increment each' => [fn () => LedgerEntry::query()->incrementEach(['amount' => 1])],
    'upsert' => [fn () => LedgerEntry::query()->upsert([['id' => 'a']], ['id'], ['amount'])],
    'update or insert' => [fn () => LedgerEntry::query()->updateOrInsert(['amount' => 500], ['amount' => 1])],
    'touch' => [fn () => LedgerTransaction::query()->touch('created_at')],
]);

it('reads the close records once per run, however many ledgers there are', function () {
    config(['ledger.ledgers' => array_fill_keys(['credit', 'cost', 'points', 'tips'], null)]);
    signedSeptember();
    $verifier = app(Verifier::class);

    DB::enableQueryLog();
    expect($verifier->verify())->toBe([]);
    $reads = array_filter(DB::getQueryLog(), fn (array $query): bool => in_array(PeriodClose::ACTION, $query['bindings'], true));
    DB::disableQueryLog();
    expect($reads)->toHaveCount(1);

    reopenSeptember();
    expect($verifier->verify())->toContain('Period 2026-09-01: has a close record but is open.');
});

it('reports heads of the wrong type instead of stopping', function (string $table, string $column, Closure $edit) {
    signedSeptember();
    $row = DB::table($table)->where($table === 'ledger_periods' ? 'starts_on' : 'action', $table === 'ledger_periods' ? '2026-09-01' : PeriodClose::ACTION)->first();
    DB::table($table)->where('id', $row->id)->update([$column => json_encode($edit(json_decode($row->{$column}, true)))]);

    expect(app(Verifier::class)->verify())->not->toBe([])
        ->and(app(Verifier::class)->verifySinceLastClose())->not->toBe([])
        ->and(AuditEntry::query()->where('action', 'ledger.verification_failed')->count())->toBe(2);
})->with([
    'hash in the period' => ['ledger_periods', 'heads', fn (array $heads): array => array_replace_recursive($heads, ['credit' => ['hash' => ['x']]])],
    'hash in the close record' => ['ledger_audit_log', 'payload', fn (array $payload): array => array_replace_recursive($payload, ['heads' => ['credit' => ['hash' => ['x']]]])],
    'no seq in the period' => ['ledger_periods', 'heads', fn (array $heads): array => ['credit' => ['hash' => $heads['credit']['hash']]] + $heads],
    'no audit seq in the period' => ['ledger_periods', 'heads', fn (array $heads): array => ['audit' => ['hash' => $heads['audit']['hash']]] + $heads],
    'seq of the wrong type in the period' => ['ledger_periods', 'heads', fn (array $heads): array => array_replace_recursive($heads, ['credit' => ['seq' => ['x']]])],
    'no seq in the close record' => ['ledger_audit_log', 'payload', fn (array $payload): array => ['heads' => ['credit' => ['hash' => 'x']] + $payload['heads']] + $payload],
    'one head in the period' => ['ledger_periods', 'heads', fn (array $heads): array => ['credit' => 'x'] + $heads],
    'heads in the period' => ['ledger_periods', 'heads', fn (): string => 'x'],
    'heads in the close record' => ['ledger_audit_log', 'payload', fn (array $payload): array => ['heads' => 'x'] + $payload],
]);

it('decides from the stored period whether it must be signed', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    postGrant('ann', 500, 'sept');
    $this->travelTo(CarbonImmutable::parse('2026-10-07 12:00', 'UTC'));
    config(['ledger.signing.secret_key' => null, 'ledger.signing.required_from' => '2026-09-01']);
    $period = AccountingPeriod::query()->sole();
    $period->starts_on = CarbonImmutable::parse('2026-08-01');

    expect(fn () => app(PeriodClose::class)->close($period))->toThrow(SigningKeyMissing::class)
        ->and(AccountingPeriod::query()->sole()->status)->toBe(PeriodStatus::Open);
});

it('finds a changed head of a ledger that was empty at the close', function (mixed $hash) {
    config(['ledger.signing.secret_key' => null]);
    $period = signedSeptember();
    $heads = ['cost' => ['seq' => 0, 'hash' => $hash]] + $period->heads;
    DB::table('ledger_periods')->where('id', $period->id)->update(['heads' => json_encode($heads)]);
    $record = AuditEntry::query()->where('action', PeriodClose::ACTION)->sole();
    DB::table('ledger_audit_log')->where('id', $record->id)->update(['payload' => json_encode(['heads' => $heads] + $record->payload)]);
    rewriteAudit();

    expect(app(Verifier::class)->verify())->toContain("cost: a published head at seq 0 isn't the ledger's genesis.");
})->with(['another hash' => [str_repeat('a', 64)], 'no hash' => [null], 'not a hash' => [['x']]]);

it('accepts a genesis that was set while the ledger was still empty', function () {
    signedSeptember();
    config(['ledger.ledgers.cost.genesis' => str_repeat('a', 64)]);
    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -5, 'ledger' => 'cost'],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 5, 'ledger' => 'cost'],
    ], 'cost:1', ledger: 'cost'));

    expect(app(Verifier::class)->verify())->toBe([])
        ->and(app(Verifier::class)->verifySinceLastClose())->toBe([]);
});

it('finds a signature stripped from a period whose start was moved before the first signed one', function () {
    config(['ledger.signing.required_from' => '2026-09-01']);
    $period = signedSeptember();
    DB::table('ledger_periods')->where('id', $period->id)->update(['starts_on' => '2026-08-01', 'signature' => null, 'signing_key_id' => null]);
    DB::table('ledger_audit_log')->where('action', PeriodClose::ACTION)->update(['payload' => json_encode(['heads' => $period->heads, 'signature' => null, 'key_id' => null])]);
    rewriteAudit();

    expect(implode(' ', app(Verifier::class)->verify()))->toContain('Period 2026-08-01: not signed.')
        ->and(implode(' ', app(Verifier::class)->verifySinceLastClose()))->toContain('Period 2026-08-01: not signed.');
});

it('finds a head without a valid seq in a period and its close record', function (array $head) {
    config(['ledger.signing.secret_key' => null]);
    $period = signedSeptember();
    $heads = ['cost' => $head + $period->heads['cost']] + $period->heads;
    DB::table('ledger_periods')->where('id', $period->id)->update(['heads' => json_encode($heads)]);
    $record = AuditEntry::query()->where('action', PeriodClose::ACTION)->sole();
    DB::table('ledger_audit_log')->where('id', $record->id)->update(['payload' => json_encode(['heads' => $heads] + $record->payload)]);
    rewriteAudit();

    expect(app(Verifier::class)->verify())->toContain("Period 2026-09-01: its head of cost isn't valid.")
        ->and(app(Verifier::class)->verifySinceLastClose())->toContain("Period 2026-09-01: its head of cost isn't valid.");
})->with(['none' => [['seq' => null]], 'negative' => [['seq' => -1]], 'a string' => [['seq' => '0']], 'a list' => [['seq' => ['x']]]]);

it('finds a head removed from a period and its close record', function (string $chain) {
    config(['ledger.signing.secret_key' => null]);
    $period = signedSeptember();
    $heads = array_diff_key($period->heads, [$chain => true]);
    expect(count($heads))->toBe(count($period->heads) - 1);
    DB::table('ledger_periods')->where('id', $period->id)->update(['heads' => json_encode($heads)]);
    $record = AuditEntry::query()->where('action', PeriodClose::ACTION)->sole();
    DB::table('ledger_audit_log')->where('id', $record->id)->update(['payload' => json_encode(['heads' => $heads] + $record->payload)]);
    rewriteAudit();

    expect(app(Verifier::class)->verify())->toContain("Period 2026-09-01: has no head of {$chain}.")
        ->and(app(Verifier::class)->verifySinceLastClose())->toContain("Period 2026-09-01: has no head of {$chain}.");
})->with(['the audit log' => ['audit'], 'a ledger with postings' => ['credit']]);

it('accepts a close from before a ledger had postings', function () {
    signedSeptember();
    config(['ledger.ledgers' => [...config('ledger.ledgers'), 'later' => []]]);
    $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00', 'UTC'));
    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1, 'ledger' => 'later'],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1, 'ledger' => 'later'],
    ], 'later', ledger: 'later'));

    expect(app(Verifier::class)->verify())->toBe([])
        ->and(app(Verifier::class)->verifySinceLastClose())->toBe([]);
});
