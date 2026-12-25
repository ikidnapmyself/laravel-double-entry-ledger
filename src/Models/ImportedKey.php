<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models;

use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\AppendOnly;
use Ikidnapmyself\DoubleEntryLedger\Models\Concerns\LedgerTable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An idempotency key a previous ledger already used, brought in with an import so it can't be posted again.
 *
 * @property string $id
 * @property string $idempotency_key
 * @property string $ledger
 * @property string $type
 * @property string|null $fingerprint
 * @property string $transaction_id
 * @property-read LedgerTransaction $transaction
 */
class ImportedKey extends Model
{
    use AppendOnly, HasUuids, LedgerTable;

    public $timestamps = false;

    protected const LEDGER_TABLE = 'imported_keys';

    protected $fillable = ['idempotency_key', 'ledger', 'type', 'fingerprint', 'transaction_id'];

    /**
     * @return BelongsTo<LedgerTransaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(LedgerTransaction::class, 'transaction_id');
    }
}
