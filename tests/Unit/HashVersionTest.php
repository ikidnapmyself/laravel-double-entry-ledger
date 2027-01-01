<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;

// The expected hashes come from outside this package, so a change to a layout that rows already use fails here.
it('keeps the layout of each hash version', function (int $version, string $hash) {
    $account = new LedgerAccount(['ledger' => 'credit', 'code' => 'wallet', 'owner_key' => 'user:42', 'owner_type' => 'user', 'owner_id' => '42', 'currency' => 'EUR', 'allows_negative' => false]);
    $transaction = new LedgerTransaction(['ledger' => 'credit', 'seq' => 7, 'hash_version' => $version, 'type' => 'grant', 'idempotency_key' => 'grant:1', 'period_id' => 'p', 'metadata' => ['b' => 1, 'a' => 'é/x'], 'created_at' => CarbonImmutable::parse('2026-12-28 17:45:13', 'UTC')]);

    expect($account->identity())->toBe('313624911514793873d17ddea6f1a951e6f6369b16a0a549a2167d663d64ba5b')
        ->and(Chain::hash(str_repeat('a', 64), $transaction->canonical([
            ['account' => 'b', 'amount' => 5, 'overdraws' => false, 'identity' => $account->identity()],
            ['account' => 'a', 'amount' => -5, 'overdraws' => true, 'identity' => $account->identity()],
        ])))->toBe($hash);
})->with([
    'version 1' => [1, '9e147bccbfb7e2f6955d0ae5212c985a11325dd8db36bf55b9e9fa2a05718f2c'],
    'version 2' => [2, 'f60d040b0fabc1bda59d319a465cb3f0e1eb1534067967a83fd0017afdbedba6'],
]);

it('refuses to hash a version 2 entry without its account identity', function () {
    (new LedgerTransaction(['hash_version' => 2, 'created_at' => now()]))->canonical([['account' => 'a', 'amount' => 1, 'overdraws' => false]]);
})->throws(LogicException::class, 'needs the identity of every account');
