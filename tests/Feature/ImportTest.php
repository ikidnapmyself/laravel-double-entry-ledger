<?php

use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Balances;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\IdempotencyConflict;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\ImportedKey;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Postings\Import;
use Ikidnapmyself\DoubleEntryLedger\Postings\Importer;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\FakePosting;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;

function importOpening(array $usedKeys = [['key' => 'grant:ann', 'type' => 'grant']], string $key = 'import:1'): LedgerTransaction
{
    return app(Importer::class)->import('credit', $key, fn (Accounts $accounts): array => [
        new Line($accounts->system('opening', 'EUR', allowsNegative: true), -750),
        new Line($accounts->of(actor('ann'), 'wallet', 'EUR'), 500),
        new Line($accounts->of(actor('bob'), 'wallet', 'EUR'), 250),
    ], $usedKeys, 'moved from the old system');
}

it('posts opening balances and records the used keys', function () {
    $import = importOpening([['key' => 'grant:ann', 'type' => 'grant'], ['key' => 'grant:bob', 'type' => 'grant', 'fingerprint' => 'old-1']]);
    $balances = app(Balances::class);

    expect($import->type)->toBe(Import::TYPE)
        ->and($import->metadata['imported_keys']['count'])->toBe(2)
        ->and($balances->balance('credit', 'wallet', 'EUR', actor('ann')))->toBe(500)
        ->and($balances->balance('credit', 'opening', 'EUR'))->toBe(-750)
        ->and(ImportedKey::query()->pluck('idempotency_key')->sort()->values()->all())->toBe(['grant:ann', 'grant:bob'])
        ->and(AuditEntry::query()->where('action', 'ledger.imported')->value('subject_id'))->toBe($import->id)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('never posts an imported key again', function () {
    $import = importOpening();

    $again = postGrant('ann', 500, 'grant:ann');

    expect($again->id)->toBe($import->id)
        ->and($again->wasRecentlyCreated)->toBeFalse()
        ->and(LedgerTransaction::query()->count())->toBe(1)
        ->and(app(Balances::class)->balance('credit', 'wallet', 'EUR', actor('ann')))->toBe(500);
});

it('refuses an imported key from another posting type', function () {
    importOpening();

    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1],
    ], 'grant:ann', type: 'refund'));
})->throws(IdempotencyConflict::class);

it('refuses an imported key with another fingerprint', function () {
    importOpening([['key' => 'grant:ann', 'type' => 'grant', 'fingerprint' => 'old-1']]);

    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1],
    ], 'grant:ann', type: 'grant', fingerprint: 'new-1'));
})->throws(IdempotencyConflict::class);

it('returns the same import when it runs again', function () {
    $first = importOpening();
    $again = importOpening();

    expect($again->id)->toBe($first->id)
        ->and(ImportedKey::query()->count())->toBe(1);
});

it('refuses the same import key with other used keys', function () {
    importOpening();
    importOpening([['key' => 'grant:carl', 'type' => 'grant']]);
})->throws(IdempotencyConflict::class);

it('refuses a used key that is already posted, and writes nothing', function () {
    postGrant('ann', 100, 'grant:ann');

    expect(fn () => importOpening())->toThrow(IdempotencyConflict::class)
        ->and(LedgerTransaction::query()->count())->toBe(1)
        ->and(ImportedKey::query()->count())->toBe(0);
});

it('refuses a key imported twice', function () {
    importOpening([['key' => 'a', 'type' => 'grant'], ['key' => 'a', 'type' => 'grant']]);
})->throws(InvalidArgumentException::class);

it('finds imported keys changed behind the model', function () {
    $import = importOpening();

    DB::table('ledger_imported_keys')->update(['idempotency_key' => 'grant:someone-else']);

    expect(app(Verifier::class)->verify())->toContain("credit seq {$import->seq}: imported keys differ from the import.");
});

it('finds an imported key removed behind the model', function () {
    $import = importOpening();

    DB::table('ledger_imported_keys')->delete();

    expect(app(Verifier::class)->verify())->toContain("credit seq {$import->seq}: imported keys differ from the import.");
});
