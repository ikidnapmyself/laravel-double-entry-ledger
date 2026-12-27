<?php

use Ikidnapmyself\DoubleEntryLedger\Audit\Audit;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\IdempotencyConflict;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\FakePosting;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;

function postWith(string $key, array $metadata = [], ?string $fingerprint = null, int $amount = 100): LedgerTransaction
{
    return app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -$amount],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => $amount],
    ], $key, type: 'grant', metadata: $metadata, fingerprint: $fingerprint));
}

it('stores metadata and hashes it with the transaction', function () {
    $metadata = ['order' => 'A-17', 'lines' => [['sku' => 'x', 'qty' => 2]], 'gift' => true, 'note' => null];
    $posted = postWith('m', $metadata);
    $read = LedgerTransaction::query()->with('entries')->findOrFail($posted->id);

    expect($read->metadata)->toEqual($metadata)
        ->and(Chain::hash($read->prev_hash, $read->canonical($read->canonicalEntries())))->toBe($read->hash)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('stores no metadata as null', function () {
    expect(postWith('none')->metadata)->toBeNull();
});

it('finds metadata edited behind the model', function () {
    $posted = postWith('m', ['order' => 'A-17']);

    DB::table('ledger_transactions')->where('id', $posted->id)->update(['metadata' => json_encode(['order' => 'B-99'])]);

    expect(app(Verifier::class)->verify())->toContain('credit seq 1: hash does not match its contents.');
});

it('refuses floats in metadata', function () {
    postWith('m', ['rate' => 1.5]);
})->throws(InvalidArgumentException::class, 'metadata.rate');

it('refuses integer keys in a map, which MySQL can read back as a list', function () {
    postWith('m', ['tiers' => [1 => 'b', 0 => 'a']]);
})->throws(InvalidArgumentException::class, 'metadata.tiers.1');

it('hashes a map with integer keys and a string key after a database round trip', function () {
    $metadata = ['tiers' => [1 => 'b', 0 => 'a', 'label' => 'tiers']];
    $posted = postWith('mixed-keys', $metadata);

    expect($posted->fresh()->metadata)->toEqual($metadata)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses floats in an audit payload', function () {
    app(Audit::class)->record('test.event', payload: ['rate' => 1.5]);
})->throws(InvalidArgumentException::class, 'payload.rate');

it('returns the original for a repeated key with the same fingerprint', function () {
    $first = postWith('k', fingerprint: 'request-1');
    $again = postWith('k', fingerprint: 'request-1', amount: 999);

    expect($again->id)->toBe($first->id)
        ->and($again->wasRecentlyCreated)->toBeFalse()
        ->and($first->fingerprint)->toBe('request-1');
});

it('refuses a repeated key with another fingerprint', function () {
    postWith('k', fingerprint: 'request-1');
    postWith('k', fingerprint: 'request-2');
})->throws(IdempotencyConflict::class, 'another fingerprint');

it('refuses a fingerprint for a key first posted without one', function () {
    postWith('k');
    postWith('k', fingerprint: 'request-1');
})->throws(IdempotencyConflict::class);

it('compares nothing when the repeat has no fingerprint', function () {
    $first = postWith('k', fingerprint: 'request-1');

    expect(postWith('k')->id)->toBe($first->id);
});

it('finds a fingerprint edited behind the model', function () {
    $posted = postWith('k', fingerprint: 'request-1');

    DB::table('ledger_transactions')->where('id', $posted->id)->update(['fingerprint' => 'request-2']);

    expect(app(Verifier::class)->verify())->toContain('credit seq 1: hash does not match its contents.');
});
