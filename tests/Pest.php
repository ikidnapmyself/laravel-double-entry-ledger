<?php

use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Tests\SeparateDatabaseTestCase;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\Actor;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\FakePosting;
use Ikidnapmyself\DoubleEntryLedger\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->use(DatabaseMigrations::class)->in('Concurrency');
pest()->extend(SeparateDatabaseTestCase::class)->use(DatabaseMigrations::class)->in('Database');
pest()->extend(TestCase::class)->in('Unit');

function actor(string $name): Actor
{
    return Actor::query()->firstOrCreate(['name' => $name]);
}

function ownerKey(string $name): string
{
    return 'actor:'.actor($name)->id;
}

function postGrant(string $owner, int $amount, string $key, string $currency = 'EUR'): LedgerTransaction
{
    return app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -$amount, 'currency' => $currency],
        ['code' => 'wallet', 'owner' => $owner, 'amount' => $amount, 'currency' => $currency],
    ], $key, type: 'grant'));
}

function postSpend(string $owner, int $amount, string $code = 'wallet', string $currency = 'EUR'): LedgerTransaction
{
    return app(LedgerWriter::class)->post(new FakePosting([
        ['code' => $code, 'owner' => $owner, 'amount' => -$amount, 'currency' => $currency],
        ['code' => 'revenue', 'owner' => 'system', 'amount' => $amount, 'currency' => $currency],
    ], 'spend:'.Str::uuid()));
}

function balanceOf(string $owner, string $code = 'wallet', string $currency = 'EUR'): int
{
    return (int) LedgerAccount::query()
        ->where('owner_key', $owner === 'system' ? 'system' : ownerKey($owner))
        ->where('code', $code)
        ->where('currency', $currency)
        ->value('cached_balance');
}

/**
 * Runs $work in forked processes at the same time. Children leave through exec so PHPUnit's shutdown handlers
 * never run twice.
 */
function inParallel(int $workers, Closure $work): void
{
    DB::disconnect();
    $children = [];

    for ($worker = 0; $worker < $workers; $worker++) {
        $pid = pcntl_fork();

        if ($pid === 0) {
            try {
                $work($worker);
                pcntl_exec('/usr/bin/true');
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception->getMessage()."\n");
                pcntl_exec('/usr/bin/false');
            }
        }

        $children[] = $pid;
    }

    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        expect(pcntl_wexitstatus($status))->toBe(0);
    }
}
