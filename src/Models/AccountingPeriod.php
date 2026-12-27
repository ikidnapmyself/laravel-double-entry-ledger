<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Database\UtcDateTime;
use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\LedgerTable;
use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\NormalizesTimestamps;
use Ikidnapmyself\DoubleEntryLedger\Periods\Cadence;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property Cadence $cadence
 * @property PeriodStatus $status
 * @property array<string, array{seq: int, hash: string}>|null $heads
 * @property string|null $signature
 * @property string|null $signing_key_id
 * @property CarbonImmutable|null $closed_at
 * @property string|null $closed_by_type
 * @property string|null $closed_by_id
 * @property string|null $anchor_ref
 * @property CarbonImmutable|null $anchored_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class AccountingPeriod extends Model
{
    use HasUuids, LedgerTable, NormalizesTimestamps;

    protected const LEDGER_TABLE = 'periods';

    protected $fillable = ['starts_on', 'ends_on', 'cadence', 'status', 'heads', 'signature', 'signing_key_id', 'closed_at', 'closed_by_type', 'closed_by_id', 'anchor_ref', 'anchored_at'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * @return MorphTo<Model, $this>
     */
    public function closedBy(): MorphTo
    {
        return $this->morphTo('closed_by');
    }

    public function label(): string
    {
        return "Period {$this->starts_on->toDateString()}";
    }

    public function freshTimestamp(): Carbon
    {
        return Carbon::now('UTC');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'cadence' => Cadence::class,
            'status' => PeriodStatus::class,
            'heads' => 'array',
            'closed_at' => UtcDateTime::class,
            'anchored_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
        ];
    }
}
