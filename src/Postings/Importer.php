<?php

namespace Ikidnapmyself\DoubleEntryLedger\Postings;

use Closure;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Audit\Audit;
use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\IdempotencyConflict;
use Ikidnapmyself\DoubleEntryLedger\Models\ImportedKey;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Moves an app onto the ledger: one posting with the opening balances, and the idempotency keys the old system
 * already used. Posting one of those keys again returns the import instead of posting twice.
 */
final class Importer
{
    public function __construct(private LedgerWriter $writer, private Audit $audit) {}

    /**
     * @param  Closure(Accounts): list<Line>  $lines  the opening balances, balanced per currency like any posting
     * @param  list<array{key: string, type: string, fingerprint?: string|null}>  $usedKeys  keys the old system used, with the posting type each belonged to
     */
    public function import(string $ledger, string $key, Closure $lines, array $usedKeys = [], ?string $reason = null, ?Model $actor = null): LedgerTransaction
    {
        $keys = self::normalize($usedKeys);

        return LedgerDatabase::connection()->transaction(function () use ($ledger, $key, $lines, $keys, $reason, $actor): LedgerTransaction {
            $import = $this->writer->post(new Import($ledger, $key, $lines, $keys, $reason));

            if (! $import->wasRecentlyCreated) {
                return $import;
            }

            $names = array_column($keys, 'key');
            IdempotencyKeys::reserve($names);

            // Locking reads see postings that committed while the import waited for the head. MySQL's plain reads don't.
            foreach (array_chunk($names, 500) as $chunk) {
                if (LedgerTransaction::query()->whereIn('idempotency_key', $chunk)->sharedLock()->first() !== null || ImportedKey::query()->whereIn('idempotency_key', $chunk)->sharedLock()->first() !== null) {
                    throw new IdempotencyConflict('An imported key is already in use.');
                }
            }

            foreach (array_chunk($keys, 500) as $chunk) {
                ImportedKey::query()->insert(array_map(fn (array $used): array => [
                    'id' => (string) Str::uuid7(),
                    'idempotency_key' => $used['key'],
                    'ledger' => $ledger,
                    'type' => $used['type'],
                    'fingerprint' => $used['fingerprint'],
                    'transaction_id' => $import->id,
                ], $chunk));
            }

            $this->audit->record('ledger.imported', $import, $reason, $actor, ['keys' => count($keys)]);

            return $import;
        }, LedgerWriter::ATTEMPTS);
    }

    /**
     * @param  list<array{key: string, type: string, fingerprint?: string|null}>  $usedKeys
     * @return list<array{key: string, type: string, fingerprint: string|null}>
     */
    private static function normalize(array $usedKeys): array
    {
        $keys = [];

        foreach ($usedKeys as $used) {
            $key = $used['key'];
            $fingerprint = $used['fingerprint'] ?? null;

            if ($key === '' || strlen($key) > 191 || $used['type'] === '' || strlen($used['type']) > 64) {
                throw new InvalidArgumentException('An imported key needs a key of 1 to 191 characters and a type of 1 to 64.');
            }

            if ($fingerprint !== null && ($fingerprint === '' || strlen($fingerprint) > 191)) {
                throw new InvalidArgumentException("The fingerprint of imported key {$key} must be 1 to 191 characters long.");
            }

            if (isset($keys[$key])) {
                throw new InvalidArgumentException("Key {$key} is imported twice.");
            }

            $keys[$key] = ['key' => $key, 'type' => $used['type'], 'fingerprint' => $fingerprint];
        }

        return array_values($keys);
    }
}
