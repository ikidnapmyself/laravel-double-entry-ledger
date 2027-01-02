<?php

use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Postings and imports reserve their keys here, so two at once can't claim the same one. Keys used before this table
 * existed need no row, because every claim also looks at the transactions and the imported keys.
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

        Schema::create(LedgerDatabase::table('idempotency_keys'), function (Blueprint $table) use ($connection) {
            $key = $table->string('idempotency_key', 191)->primary();

            // As exact as the keys of transactions and imports.
            if ($connection instanceof MySqlConnection) {
                $key->charset('utf8mb4')->collation($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(LedgerDatabase::table('idempotency_keys'));
    }
};
