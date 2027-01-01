<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Database\UtcDateTime;
use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\AppendOnly;
use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\LedgerTable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * @property string $id
 * @property string $ledger
 * @property int $seq
 * @property int $hash_version
 * @property string $type
 * @property string $idempotency_key
 * @property string $period_id
 * @property string|null $ref_type
 * @property string|null $ref_id
 * @property string|null $reverses_id
 * @property string|null $reason
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property array<string, mixed>|null $metadata
 * @property string|null $fingerprint
 * @property string $prev_hash
 * @property string $hash
 * @property CarbonImmutable $created_at
 * @property-read Collection<int, LedgerEntry> $entries
 * @property-read AccountingPeriod $period
 */
class LedgerTransaction extends Model
{
    use AppendOnly, HasUuids, LedgerTable;

    public $timestamps = false;

    protected const LEDGER_TABLE = 'transactions';

    protected $fillable = ['ledger', 'seq', 'hash_version', 'type', 'idempotency_key', 'period_id', 'ref_type', 'ref_id', 'reverses_id', 'reason', 'actor_type', 'actor_id', 'metadata', 'fingerprint', 'prev_hash', 'hash', 'created_at'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'transaction_id');
    }

    /**
     * @return BelongsTo<AccountingPeriod, $this>
     */
    public function period(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class, 'period_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function ref(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function actor(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<LedgerTransaction, $this>
     */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }

    public function knowsHashVersion(): bool
    {
        return in_array($this->hash_version, [1, 2], true);
    }

    /**
     * The hashed form: every column except id and the hashes, created_at in UTC to the microsecond, and the
     * entries sorted by account, amount and overdraw flag. Version 2 adds each account's identity to its entry.
     *
     * @param  list<array{account: string, amount: int, overdraws: bool, identity?: string}>  $entries
     * @return array<string, mixed>
     */
    public function canonical(array $entries): array
    {
        if (! $this->knowsHashVersion()) {
            throw new LogicException("Unknown hash version {$this->hash_version}.");
        }

        usort($entries, fn (array $a, array $b): int => [$a['account'], $a['amount'], $a['overdraws']] <=> [$b['account'], $b['amount'], $b['overdraws']]);

        $entries = array_map(fn (array $entry): array => [
            'account' => $entry['account'],
            'amount' => $entry['amount'],
            'overdraws' => $entry['overdraws'],
            ...($this->hash_version === 1 ? [] : ['identity' => $entry['identity'] ?? throw new LogicException("Hash version {$this->hash_version} needs the identity of every account.")]),
        ], $entries);

        return [
            'v' => $this->hash_version,
            'ledger' => $this->ledger,
            'seq' => $this->seq,
            'type' => $this->type,
            'idempotency_key' => $this->idempotency_key,
            'period_id' => $this->period_id,
            'ref_type' => $this->ref_type,
            'ref_id' => $this->ref_id,
            'reverses_id' => $this->reverses_id,
            'reason' => $this->reason,
            'actor_type' => $this->actor_type,
            'actor_id' => $this->actor_id,
            'metadata' => $this->metadata,
            'fingerprint' => $this->fingerprint,
            'created_at' => $this->created_at->utc()->format('Y-m-d\TH:i:s.u'),
            'entries' => $entries,
        ];
    }

    /**
     * @param  array<string, string>  $identities  account id => the identity it had at this posting, if its owner was replaced since
     * @return list<array{account: string, amount: int, overdraws: bool, identity: string}>
     */
    public function canonicalEntries(array $identities = []): array
    {
        $this->loadMissing('entries.account');

        return array_values($this->entries->map(fn (LedgerEntry $entry): array => [
            'account' => $entry->account_id,
            'amount' => $entry->amount,
            'overdraws' => $entry->overdraws,
            'identity' => $identities[$entry->account_id] ?? $entry->account->identity(),
        ])->all());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'hash_version' => 'integer',
            'metadata' => 'array',
            'created_at' => UtcDateTime::class,
        ];
    }
}
