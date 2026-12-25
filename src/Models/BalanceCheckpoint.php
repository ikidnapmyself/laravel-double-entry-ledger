<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models;

use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\AppendOnly;
use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\LedgerTable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An account's balance after every entry up to and including a closed period.
 *
 * @property string $id
 * @property string $account_id
 * @property string $period_id
 * @property int $balance
 */
class BalanceCheckpoint extends Model
{
    use AppendOnly, HasUuids, LedgerTable;

    public $timestamps = false;

    protected const LEDGER_TABLE = 'balance_checkpoints';

    protected $fillable = ['account_id', 'period_id', 'balance'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'balance' => 'integer',
        ];
    }
}
