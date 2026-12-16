<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models;

use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\AppendOnly;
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
    use AppendOnly, HasUuids;

    public $timestamps = false;

    protected $table = 'ledger_balance_checkpoints';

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
