<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Database\UtcDateTime;
use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\AppendOnly;
use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\LedgerTable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * @property string $id
 * @property int $seq
 * @property int $hash_version
 * @property string $action
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string|null $reason
 * @property array<string, mixed> $payload
 * @property string $prev_hash
 * @property string $hash
 * @property CarbonImmutable $created_at
 */
class AuditEntry extends Model
{
    use AppendOnly, HasUuids, LedgerTable;

    public $timestamps = false;

    protected const LEDGER_TABLE = 'audit_log';

    protected $fillable = ['seq', 'hash_version', 'action', 'actor_type', 'actor_id', 'subject_type', 'subject_id', 'reason', 'payload', 'prev_hash', 'hash', 'created_at'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * @return MorphTo<Model, $this>
     */
    public function actor(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function knowsHashVersion(): bool
    {
        return $this->hash_version === 1;
    }

    /**
     * @return array<string, mixed>
     */
    public function canonical(): array
    {
        if (! $this->knowsHashVersion()) {
            throw new LogicException("Unknown hash version {$this->hash_version}.");
        }

        return [
            'v' => 1,
            'seq' => $this->seq,
            'action' => $this->action,
            'actor_type' => $this->actor_type,
            'actor_id' => $this->actor_id,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'reason' => $this->reason,
            'payload' => $this->payload,
            'created_at' => $this->created_at->utc()->format('Y-m-d\TH:i:s.u'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'hash_version' => 'integer',
            'payload' => 'array',
            'created_at' => UtcDateTime::class,
        ];
    }
}
