<?php

use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MySQL's and MariaDB's default collations ignore case and accents, so two owners or two idempotency keys that
 * differ only in those would be one. The NO PAD collations also keep trailing spaces apart. Ledger names and
 * account codes keep their collation, because an app may already spell one code in two ways.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return LedgerDatabase::connectionName();
    }

    public function up(): void
    {
        $connection = LedgerDatabase::connection();

        if (! $connection instanceof MySqlConnection) {
            return;
        }

        // Laravel's mysql driver also connects to MariaDB, so ask the server.
        $collation = $connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin';

        $columns = [
            'accounts' => ['owner_key' => 191],
            'transactions' => ['idempotency_key' => 191],
            'imported_keys' => ['idempotency_key' => 191],
        ];

        foreach ($columns as $name => $lengths) {
            Schema::table(LedgerDatabase::table($name), function (Blueprint $table) use ($lengths, $collation) {
                foreach ($lengths as $column => $length) {
                    $table->string($column, $length)->charset('utf8mb4')->collation($collation)->change();
                }
            });
        }
    }

    /**
     * Going back could merge keys that are now distinct, so the columns keep their collation.
     */
    public function down(): void {}
};
