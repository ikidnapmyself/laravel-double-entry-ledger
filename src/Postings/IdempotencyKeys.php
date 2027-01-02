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
     * Pass every key of a posting or import at once: they're reserved in one order, so two imports that share keys
     * can't deadlock. Transactions that claim each other's keys over several calls still can, but only on different
     * ledgers, where one of them has to fail anyway.
     *
     * @param  list<string>  $keys
     */
    public static function reserve(array $keys): void
    {
        sort($keys, SORT_STRING);

        foreach (array_chunk($keys, 500) as $chunk) {
            LedgerDatabase::connection()
                ->table(LedgerDatabase::table('idempotency_keys'))
                ->insertOrIgnore(array_map(fn (string $key): array => ['idempotency_key' => $key], $chunk));
        }
    }
}
