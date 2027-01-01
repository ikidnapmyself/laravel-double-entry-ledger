<?php

namespace Ikidnapmyself\DoubleEntryLedger\Audit;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Chain\Ledgers;
use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerHead;
use Ikidnapmyself\DoubleEntryLedger\Postings\Metadata;
use Illuminate\Database\Eloquent\Model;

/**
 * The ledger's own audit log, a hash chain of its own. Its head is always the last lock a flow takes.
 */
final class Audit
{
    public function __construct(private Ledgers $ledgers) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(string $action, ?Model $subject = null, ?string $reason = null, ?Model $actor = null, array $payload = []): AuditEntry
    {
        Metadata::assertValid($payload, 'payload');

        return LedgerDatabase::connection()->transaction(function () use ($action, $subject, $reason, $actor, $payload): AuditEntry {
            $this->ledgers->ensureHead(Chain::AUDIT);
            $head = LedgerHead::query()->lockForUpdate()->findOrFail(Chain::AUDIT);

            $entry = new AuditEntry([
                'seq' => $head->seq + 1,
                'hash_version' => Chain::AUDIT_VERSION,
                'action' => $action,
                'actor_type' => $actor?->getMorphClass(),
                'actor_id' => self::key($actor),
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => self::key($subject),
                'reason' => $reason,
                'payload' => $payload,
                'prev_hash' => $head->hash,
                'created_at' => CarbonImmutable::now('UTC'),
            ]);
            $entry->hash = Chain::hash($head->hash, $entry->canonical());
            $entry->save();

            $head->update(['seq' => $entry->seq, 'hash' => $entry->hash]);

            return $entry;
        });
    }

    /**
     * Keys are stored as strings, so an integer key hashes the same before and after a round trip.
     */
    public static function key(?Model $model): ?string
    {
        $key = $model?->getKey();

        return $key === null ? null : (string) $key;
    }
}
