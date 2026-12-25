<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models;

use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\LedgerTable;
use Illuminate\Database\Eloquent\Model;

/**
 * The latest link of one chain. A cache the verifier checks against the chain.
 *
 * @property string $chain
 * @property int $seq
 * @property string $hash
 */
class LedgerHead extends Model
{
    use LedgerTable;

    public $timestamps = false;

    public $incrementing = false;

    protected const LEDGER_TABLE = 'heads';

    protected $primaryKey = 'chain';

    protected $keyType = 'string';

    protected $fillable = ['chain', 'seq', 'hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
        ];
    }
}
