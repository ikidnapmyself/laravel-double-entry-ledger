<?php

namespace Ikidnapmyself\DoubleEntryLedger\Postings;

use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;

/**
 * @internal
 */
final class IdempotencyKeys
{
    /**
     * Waits for any other transaction that is claiming one of the keys, on whichever ledger. Locking reads of the
     * transactions and the imported keys then see what it committed.
     *
     * @param  list<string>  $keys
     */
    public static function reserve(array $keys): void
    {
        // In one order, so two imports that share keys can't deadlock.
        sort($keys, SORT_STRING);

        foreach (array_chunk($keys, 500) as $chunk) {
            LedgerDatabase::connection()
                ->table(LedgerDatabase::table('idempotency_keys'))
                ->insertOrIgnore(array_map(fn (string $key): array => ['idempotency_key' => $key], $chunk));
        }
    }
}
