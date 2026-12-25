<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models\Concerns;

use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Illuminate\Database\Eloquent\Model;

/**
 * @phpstan-require-extends Model
 */
trait LedgerTable
{
    public function getTable(): string
    {
        return LedgerDatabase::table(static::LEDGER_TABLE);
    }

    public function getConnectionName(): ?string
    {
        return LedgerDatabase::connectionName();
    }
}
