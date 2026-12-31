<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models\Concerns;

use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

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

    /**
     * The app's alias if it maps one, else the class name, also when the app enforces a morph map.
     */
    public function getMorphClass(): string
    {
        $alias = array_search(static::class, Relation::morphMap(), true);

        return $alias === false ? static::class : (string) $alias;
    }
}
