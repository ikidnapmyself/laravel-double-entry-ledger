<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Database\UtcDateTime;
use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\LedgerTable;
use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\NormalizesTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $ledger
 * @property string $code
 * @property string $owner_key
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $currency
 * @property bool $allows_negative
 * @property int $cached_balance
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Model|null $owner
 */
class LedgerAccount extends Model
{
    use HasUuids, LedgerTable, NormalizesTimestamps;

    public const SYSTEM = 'system';

    protected const LEDGER_TABLE = 'accounts';

    protected $fillable = ['ledger', 'code', 'owner_key', 'owner_type', 'owner_id', 'currency', 'allows_negative', 'cached_balance'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'account_id');
    }

    /**
     * A digest of who the account belongs to and its rules, hashed with every posting that touches it.
     */
    public function identity(): string
    {
        return hash('sha256', Chain::encode([
            'ledger' => $this->ledger,
            'code' => $this->code,
            'owner_key' => $this->owner_key,
            'owner_type' => $this->owner_type,
            'owner_id' => $this->owner_id,
            'currency' => $this->currency,
            'allows_negative' => $this->allows_negative,
        ]));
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
            'allows_negative' => 'boolean',
            'cached_balance' => 'integer',
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
        ];
    }
}
