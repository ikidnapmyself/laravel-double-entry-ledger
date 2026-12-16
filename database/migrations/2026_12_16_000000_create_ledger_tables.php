<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_periods', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->date('starts_on')->unique();
            $table->date('ends_on')->nullable();
            $table->string('cadence', 16);
            $table->string('status', 16);
            $table->json('heads')->nullable();
            $table->text('signature')->nullable();
            $table->dateTime('closed_at', 6)->nullable();
            $table->string('closed_by_type')->nullable();
            $table->string('closed_by_id', 64)->nullable();
            $table->string('anchor_ref')->nullable();
            $table->dateTime('anchored_at', 6)->nullable();
            $table->timestamps(6);
        });

        Schema::create('ledger_heads', function (Blueprint $table) {
            $table->string('chain', 64)->primary();
            $table->unsignedBigInteger('seq');
            $table->char('hash', 64);
        });

        Schema::create('ledger_accounts', function (Blueprint $table) {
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

        Schema::create('ledger_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('ledger', 64);
            $table->unsignedBigInteger('seq');
            $table->unsignedSmallInteger('hash_version');
            $table->string('type', 64);
            $table->string('idempotency_key', 191)->unique();
            $table->foreignUuid('period_id')->constrained('ledger_periods');
            $table->string('ref_type')->nullable();
            $table->string('ref_id', 64)->nullable();
            $table->uuid('reverses_id')->nullable()->unique();
            $table->string('reason')->nullable();
            $table->string('actor_type')->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->char('prev_hash', 64);
            $table->char('hash', 64);
            $table->dateTime('created_at', 6);
            $table->unique(['ledger', 'seq']);
            $table->index(['ref_type', 'ref_id']);
        });

        // PostgreSQL adds the primary key after the create, so a key that points back at this table comes after.
        Schema::table('ledger_transactions', function (Blueprint $table) {
            $table->foreign('reverses_id')->references('id')->on('ledger_transactions');
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('transaction_id')->constrained('ledger_transactions');
            $table->foreignUuid('account_id')->constrained('ledger_accounts');
            $table->bigInteger('amount');
            $table->boolean('overdraws')->default(false);
            $table->foreignUuid('period_id')->constrained('ledger_periods');
            $table->index(['account_id', 'period_id']);
        });

        Schema::create('ledger_balance_checkpoints', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained('ledger_accounts');
            $table->foreignUuid('period_id')->constrained('ledger_periods');
            $table->bigInteger('balance');
            $table->unique(['account_id', 'period_id']);
        });

        Schema::create('ledger_audit_log', function (Blueprint $table) {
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
        foreach (['ledger_audit_log', 'ledger_balance_checkpoints', 'ledger_entries', 'ledger_transactions', 'ledger_accounts', 'ledger_heads', 'ledger_periods'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
