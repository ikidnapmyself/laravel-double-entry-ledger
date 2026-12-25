<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models;

use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\AppendOnly;
use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\LedgerTable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $transaction_id
 * @property string $account_id
 * @property int $amount
 * @property bool $overdraws
 * @property string $period_id
 * @property-read LedgerAccount $account
 * @property-read LedgerTransaction $transaction
 */
class LedgerEntry extends Model
{
    use AppendOnly, HasUuids, LedgerTable;

    public $timestamps = false;

    protected const LEDGER_TABLE = 'entries';

    protected $fillable = ['transaction_id', 'account_id', 'amount', 'overdraws', 'period_id'];

    /**
     * @return BelongsTo<LedgerAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /**
     * @return BelongsTo<LedgerTransaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(LedgerTransaction::class, 'transaction_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'overdraws' => 'boolean',
        ];
    }
}
