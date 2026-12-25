<?php

use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return LedgerDatabase::connectionName();
    }

    public function up(): void
    {
        $periods = LedgerDatabase::table('periods');
        $accounts = LedgerDatabase::table('accounts');
        $transactions = LedgerDatabase::table('transactions');

        Schema::create($periods, function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->date('starts_on')->unique();
            $table->date('ends_on')->nullable();
            $table->string('cadence', 16);
            $table->string('status', 16);
            $table->json('heads')->nullable();
            $table->text('signature')->nullable();
            $table->string('signing_key_id', 64)->nullable();
            $table->dateTime('closed_at', 6)->nullable();
            $table->string('closed_by_type')->nullable();
            $table->string('closed_by_id', 64)->nullable();
            $table->string('anchor_ref')->nullable();
            $table->dateTime('anchored_at', 6)->nullable();
            $table->timestamps(6);
        });

        Schema::create(LedgerDatabase::table('heads'), function (Blueprint $table) {
            $table->string('chain', 64)->primary();
            $table->unsignedBigInteger('seq');
            $table->char('hash', 64);
        });

        Schema::create($accounts, function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('ledger', 64);
            $table->string('code', 64);
            $table->string('owner_key', 191);
            $table->string('owner_type')->nullable();
            $table->string('owner_id', 64)->nullable();
            $table->char('currency', 3);
            $table->boolean('allows_negative')->default(false);
            $table->bigInteger('cached_balance')->default(0);
            $table->timestamps(6);
            $table->unique(['ledger', 'code', 'owner_key', 'currency']);
            $table->index(['owner_type', 'owner_id']);
        });

        Schema::create($transactions, function (Blueprint $table) use ($periods) {
            $table->uuid('id')->primary();
            $table->string('ledger', 64);
            $table->unsignedBigInteger('seq');
            $table->unsignedSmallInteger('hash_version');
            $table->string('type', 64);
            $table->string('idempotency_key', 191)->unique();
            $table->string('fingerprint', 191)->nullable();
            $table->foreignUuid('period_id')->constrained($periods);
            $table->string('ref_type')->nullable();
            $table->string('ref_id', 64)->nullable();
            $table->uuid('reverses_id')->nullable()->unique();
            $table->string('reason')->nullable();
            $table->string('actor_type')->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->char('prev_hash', 64);
            $table->char('hash', 64);
            $table->dateTime('created_at', 6);
            $table->unique(['ledger', 'seq']);
            $table->index(['ref_type', 'ref_id']);
        });

        // PostgreSQL adds the primary key after the create, so a key that points back at this table comes after.
        Schema::table($transactions, function (Blueprint $table) use ($transactions) {
            $table->foreign('reverses_id')->references('id')->on($transactions);
        });

        Schema::create(LedgerDatabase::table('entries'), function (Blueprint $table) use ($transactions, $accounts, $periods) {
            $table->uuid('id')->primary();
            $table->foreignUuid('transaction_id')->constrained($transactions);
            $table->foreignUuid('account_id')->constrained($accounts);
            $table->bigInteger('amount');
            $table->boolean('overdraws')->default(false);
            $table->foreignUuid('period_id')->constrained($periods);
            $table->index(['account_id', 'period_id']);
        });

        Schema::create(LedgerDatabase::table('balance_checkpoints'), function (Blueprint $table) use ($accounts, $periods) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained($accounts);
            $table->foreignUuid('period_id')->constrained($periods);
            $table->bigInteger('balance');
            $table->unique(['account_id', 'period_id']);
        });

        Schema::create(LedgerDatabase::table('imported_keys'), function (Blueprint $table) use ($transactions) {
            $table->uuid('id')->primary();
            $table->string('idempotency_key', 191)->unique();
            $table->string('ledger', 64);
            $table->string('type', 64);
            $table->string('fingerprint', 191)->nullable();
            $table->foreignUuid('transaction_id')->constrained($transactions);
        });

        Schema::create(LedgerDatabase::table('audit_log'), function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('seq')->unique();
            $table->unsignedSmallInteger('hash_version');
            $table->string('action', 64);
            $table->string('actor_type')->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->string('subject_type')->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->string('reason')->nullable();
            $table->json('payload');
            $table->char('prev_hash', 64);
            $table->char('hash', 64);
            $table->dateTime('created_at', 6);
        });
    }

    public function down(): void
    {
        foreach (['audit_log', 'imported_keys', 'balance_checkpoints', 'entries', 'transactions', 'accounts', 'heads', 'periods'] as $table) {
            Schema::dropIfExists(LedgerDatabase::table($table));
        }
    }
};
