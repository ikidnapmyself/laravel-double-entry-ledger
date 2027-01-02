<?php

namespace Ikidnapmyself\DoubleEntryLedger\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The connection and table names from config `ledger.database`, used by every model, transaction and the migration.
 */
final class LedgerDatabase
{
    public static function connectionName(): ?string
    {
        $name = config('ledger.database.connection');

        return is_string($name) && $name !== '' ? $name : null;
    }

    public static function connection(): Connection
    {
        return DB::connection(self::connectionName());
    }

    /**
     * @param  'periods'|'heads'|'accounts'|'transactions'|'entries'|'balance_checkpoints'|'imported_keys'|'idempotency_keys'|'locks'|'audit_log'  $name
     */
    public static function table(string $name): string
    {
        $prefix = config('ledger.database.table_prefix', '');

        return (is_string($prefix) ? $prefix : '').'ledger_'.$name;
    }
}
