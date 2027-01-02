<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Balances;
use Ikidnapmyself\DoubleEntryLedger\Anchors\Anchoring;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\UnknownLedger;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodClose;
use Ikidnapmyself\DoubleEntryLedger\Periods\Periods;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Postings\Reversals;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\Actor;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\FakePosting;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

it('keeps idempotency keys apart that differ in case, accents or trailing spaces', function () {
    foreach (['charge:aB', 'charge:Ab', 'charge:é', 'charge:e', 'charge:e '] as $key) {
        postGrant('ann', 5, $key);
    }

    expect(LedgerTransaction::query()->count())->toBe(5)
        ->and(balanceOf('ann'))->toBe(25)
        ->and(postGrant('ann', 5, 'charge:aB')->wasRecentlyCreated)->toBeFalse();
});

it('keeps owners apart whose keys differ in case', function () {
    $accounts = new Accounts('credit');
    $owner = fn (string $key): Actor => (new Actor)->setKeyType('string')->forceFill(['id' => $key]);

    expect($accounts->of($owner('aB3x'), 'wallet', 'EUR')->id)->not->toBe($accounts->of($owner('Ab3x'), 'wallet', 'EUR')->id);
});

it('keeps one account for a code spelled in another case on MySQL and MariaDB', function () {
    postGrant('ann', 5, 'first');
    postSpend('ann', 2, 'Wallet');

    expect(balanceOf('ann'))->toBe(3)
        ->and(LedgerAccount::query()->where('owner_key', ownerKey('ann'))->count())->toBe(1);
})->skip(fn (): bool => ! DB::connection() instanceof MySqlConnection, 'Other databases compare account codes exactly.');

it('refuses an owner that is not saved', function () {
    $unsaved = new Actor(['name' => 'new']);

    expect(fn () => (new Accounts('credit'))->of($unsaved, 'wallet', 'EUR'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(Balances::class)->balance('credit', 'wallet', 'EUR', $unsaved))->toThrow(InvalidArgumentException::class)
        ->and(LedgerAccount::query()->count())->toBe(0);
});

it('refuses an empty or oversized key or type', function (string $key, string $type) {
    expect(fn () => app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -5],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 5],
    ], $key, $type)))->toThrow(InvalidArgumentException::class)
        ->and(LedgerTransaction::query()->count())->toBe(0);
})->with([['', 'grant'], [str_repeat('k', 192), 'grant'], ['key', ''], ['key', str_repeat('t', 65)]]);

it('books the last day of a period into it in an app timezone east of UTC', function () {
    date_default_timezone_set('Europe/Amsterdam');

    try {
        $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
        postGrant('ann', 5, 'a');
        $this->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
        $last = postGrant('ann', 5, 'b');
        $this->travelTo(CarbonImmutable::parse('2026-02-01 00:00:00', 'UTC'));
        $next = postGrant('ann', 5, 'c');

        expect($last->period->starts_on->toDateString())->toBe('2026-01-01')
            ->and($next->period->starts_on->toDateString())->toBe('2026-02-01');
    } finally {
        date_default_timezone_set('UTC');
    }
});

it('never dates a transaction before the one it follows', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 5, 'a');
    $this->travelTo(CarbonImmutable::parse('2026-02-01 00:00:01', 'UTC'));
    $february = postGrant('ann', 5, 'b');
    $this->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
    $behind = postGrant('ann', 5, 'c');

    expect($behind->period_id)->toBe($february->period_id)
        ->and($behind->created_at->equalTo($february->created_at))->toBeTrue()
        ->and(app(Verifier::class)->verify())->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
});

it('stays in the period of the last transaction when an earlier release opened it a day early', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 5, 'a');
    $this->travelTo(CarbonImmutable::parse('2026-01-31 12:00', 'UTC'));
    $early = app(Periods::class)->current(CarbonImmutable::parse('2026-02-01', 'UTC'));
    $transaction = postGrant('ann', 5, 'b');
    DB::table('ledger_entries')->where('transaction_id', $transaction->id)->update(['period_id' => $early->id]);
    DB::table('ledger_transactions')->where('id', $transaction->id)->update(['period_id' => $early->id]);
    $moved = $transaction->fresh();
    $hash = Chain::hash($moved->prev_hash, $moved->canonical($moved->canonicalEntries()));
    DB::table('ledger_transactions')->where('id', $moved->id)->update(['hash' => $hash]);
    DB::table('ledger_heads')->where('chain', 'credit')->update(['hash' => $hash]);

    expect(postGrant('ann', 5, 'c')->period_id)->toBe($early->id)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('verifies, closes and reverses when the app enforces a morph map', function () {
    Relation::requireMorphMap();

    try {
        $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
        app(Reversals::class)->reverse(postGrant('ann', 5, 'a'), 'mistake', actor('admin'));
        $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
        $this->artisan('ledger:close-period')->assertSuccessful();

        expect(app(Verifier::class)->verify())->toBe([]);

        Relation::morphMap(['ledger_period' => AccountingPeriod::class]);

        expect((new AccountingPeriod)->getMorphClass())->toBe('ledger_period')
            ->and(AuditEntry::query()->where('action', 'period.closed')->value('subject_type'))->toBe(AccountingPeriod::class)
            ->and(app(Verifier::class)->verify())->toBe([]);
    } finally {
        Relation::requireMorphMap(false);
        Relation::morphMap(['actor' => Actor::class], false);
    }
});

it('anchors a closed period even when a later one fails verification', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 5, 'jan');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    postGrant('ann', 5, 'feb');
    DB::table('ledger_transactions')->where('seq', 2)->update(['reason' => 'edited']);

    config(['ledger.anchor.driver' => 'disk', 'ledger.anchor.disk' => 'anchor']);
    Storage::fake('anchor');
    app()->forgetInstance(Anchoring::class);
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertFailed();

    expect(AccountingPeriod::query()->where('starts_on', '2026-01-01')->firstOrFail()->anchored_at)->not->toBeNull()
        ->and(Storage::disk('anchor')->allFiles())->toHaveCount(1);
});

it('verifies a closed period with more accounts than a statement takes parameters', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 5, 'jan');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    $period = AccountingPeriod::query()->where('starts_on', '2026-01-01')->firstOrFail();

    foreach (array_chunk(range(1, 66_000), 2_000) as $numbers) {
        $accounts = array_map(fn (int $number): array => ['id' => (string) Str::uuid7(), 'ledger' => 'credit', 'code' => 'wallet', 'owner_key' => "user:{$number}", 'currency' => 'EUR'], $numbers);
        DB::table('ledger_accounts')->insert($accounts);
        DB::table('ledger_balance_checkpoints')->insert(array_map(fn (array $account): array => ['id' => (string) Str::uuid7(), 'account_id' => $account['id'], 'period_id' => $period->id, 'balance' => 0], $accounts));
    }

    DB::table('ledger_balance_checkpoints')->where('account_id', $accounts[0]['id'])->update(['balance' => 1]);

    expect(app(Verifier::class)->verify())->toBe(["Period 2026-01-01: checkpoint for account wallet/{$accounts[0]['owner_key']}/EUR is 1, entries 0."]);
})->skip(fn (): bool => DB::connection()->getDriverName() === 'sqlite', 'SQLite has no such limit.');

it('keeps the time of a posting that is behind the last one in the same period', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 10:00', 'UTC'));
    $first = postGrant('ann', 5, 'first');
    $this->travelTo(CarbonImmutable::parse('2026-09-02 08:00', 'UTC'));
    $second = postGrant('ann', 5, 'second');

    expect($second->created_at->format('Y-m-d H:i'))->toBe('2026-09-02 08:00')
        ->and($second->period_id)->toBe($first->period_id)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('follows the last transaction when a slow clock points at a closed period', function () {
    config(['ledger.periods.close_grace_days' => 0]);
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 5, 'a');
    $this->travelTo(CarbonImmutable::parse('2026-02-02 00:00:01', 'UTC'));
    $february = postGrant('ann', 5, 'b');
    $this->artisan('ledger:close-period')->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));

    expect(postGrant('ann', 5, 'c')->period_id)->toBe($february->period_id)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('keeps a transaction that locked its ledgers in one period', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-30 23:59:58', 'UTC'));
    $postings = DB::transaction(function (): array {
        app(LedgerWriter::class)->lock('credit');
        $before = postGrant('ann', 5, 'before');
        $this->travelTo(CarbonImmutable::parse('2026-10-01 00:00:01', 'UTC'));

        return [$before, postGrant('ann', 5, 'after')];
    });
    $next = postGrant('ann', 5, 'next');

    expect($postings[1]->period_id)->toBe($postings[0]->period_id)
        ->and($postings[1]->created_at->toDateTimeString())->toBe('2026-09-30 23:59:58')
        ->and($next->period->starts_on->toDateString())->toBe('2026-10-01')
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('forgets the locked period of a transaction that rolled back', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-30 23:59:58', 'UTC'));

    try {
        DB::transaction(function () {
            app(LedgerWriter::class)->lock('credit');
            postGrant('ann', 5, 'before');

            throw new RuntimeException('stop');
        });
    } catch (RuntimeException) {
    }

    $this->travelTo(CarbonImmutable::parse('2026-10-01 00:00:01', 'UTC'));

    expect(postGrant('ann', 5, 'after')->period->starts_on->toDateString())->toBe('2026-10-01');
});

it('moves on when the period a transaction started in closes inside it', function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));

    $after = DB::transaction(function (): LedgerTransaction {
        app(LedgerWriter::class)->lock('credit');
        postGrant('ann', 5, 'before');
        $this->travelTo(CarbonImmutable::parse('2026-10-07 12:00', 'UTC'));
        $this->artisan('ledger:close-period')->assertSuccessful();

        return postGrant('ann', 5, 'after');
    });

    expect($after->period->starts_on->toDateString())->toBe('2026-10-01')
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('locks ledgers only inside a transaction of the caller, and only known ones', function () {
    expect(fn () => DB::transaction(fn () => app(LedgerWriter::class)->lock('credit', 'other')))->toThrow(UnknownLedger::class);

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    expect(fn () => app(LedgerWriter::class)->lock('credit'))->toThrow(LogicException::class);
});

it('keeps a transaction with a slow clock in the period it reached on another ledger', function () {
    $on = fn (string $ledger, string $key): LedgerTransaction => app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1, 'ledger' => $ledger],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1, 'ledger' => $ledger],
    ], $key, ledger: $ledger));
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    $on('cost', 'january');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    $february = $on('credit', 'february');
    $this->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));

    $last = DB::transaction(function () use ($on): LedgerTransaction {
        app(LedgerWriter::class)->lock('cost', 'credit');
        $on('credit', 'slow');

        return $on('cost', 'slow too');
    });

    expect($last->period_id)->toBe($february->period_id)
        ->and($last->created_at->equalTo($february->created_at))->toBeTrue()
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('keeps the locked period and the last time after a nested transaction rolled back', function (bool $closes) {
    $this->travelTo(CarbonImmutable::parse('2026-09-30 12:00:00', 'UTC'));

    $after = DB::transaction(function () use ($closes): LedgerTransaction {
        app(LedgerWriter::class)->lock('credit');
        postGrant('ann', 5, 'before');

        try {
            DB::transaction(function () use ($closes) {
                $this->travelTo(CarbonImmutable::parse($closes ? '2026-10-07 12:00:00' : '2026-09-30 13:00:00', 'UTC'));
                $closes && $this->artisan('ledger:close-period')->assertSuccessful();
                postGrant('ann', 5, 'nested');
                postGrant('ann', 5, 'nested again');

                throw new RuntimeException('stop');
            });
        } catch (RuntimeException) {
        }

        $this->travelTo(CarbonImmutable::parse('2026-11-02 12:00:00', 'UTC'));

        return postGrant('ann', 5, 'after');
    });

    expect($after->period->starts_on->toDateString())->toBe('2026-09-01')
        ->and($after->created_at->toDateTimeString())->toBe('2026-09-30 12:00:00')
        ->and(app(Verifier::class)->verify())->toBe([]);
})->with(['after postings' => [false], 'after a close' => [true]]);

it('keeps the clock of each posting in a transaction that replays history', function () {
    $times = ['2026-01-15 12:00:00', '2026-02-03 08:30:00', '2026-04-20 23:59:59'];

    $postings = DB::transaction(fn (): array => array_merge(...array_map(fn (string $ledger): array => array_map(function (string $time) use ($ledger): LedgerTransaction {
        $this->travelTo(CarbonImmutable::parse($time, 'UTC'));

        return app(LedgerWriter::class)->post(new FakePosting([
            ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1, 'ledger' => $ledger],
            ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1, 'ledger' => $ledger],
        ], "{$ledger}:{$time}", ledger: $ledger));
    }, $times), ['cost', 'credit'])));

    expect(array_map(fn (LedgerTransaction $posting): string => $posting->created_at->toDateTimeString(), $postings))->toBe([...$times, ...$times])
        ->and(array_map(fn (LedgerTransaction $posting): string => $posting->period->starts_on->format('Y-m'), $postings))->toBe(['2026-01', '2026-02', '2026-04', '2026-01', '2026-02', '2026-04'])
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('steps to the next open period when a transaction closes the one it locked', function (string $clock, string $postedAt) {
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    postGrant('ann', 5, 'september');

    [$undone, $after] = DB::transaction(function () use ($clock): array {
        app(LedgerWriter::class)->lock('credit');
        $this->travelTo(CarbonImmutable::parse($clock, 'UTC'));
        $close = fn () => app(PeriodClose::class)->close(AccountingPeriod::query()->where('starts_on', '2026-09-01')->sole());

        try {
            DB::transaction(function () use ($close) {
                $close();
                postGrant('ann', 5, 'nested');

                throw new RuntimeException('stop');
            });
        } catch (RuntimeException) {
        }

        $undone = postGrant('ann', 5, 'undone');
        $close();

        return [$undone, postGrant('ann', 5, 'after')];
    });

    expect($undone->period->starts_on->toDateString())->toBe('2026-09-01')
        ->and($after->period->starts_on->toDateString())->toBe('2026-10-01')
        ->and($after->created_at->toDateTimeString())->toBe($postedAt)
        ->and(app(Verifier::class)->verify())->toBe([]);
})->with(['a clock in it' => ['2026-10-07 12:00:00', '2026-10-07 12:00:00'], 'a clock past it' => ['2026-12-02 12:00:00', '2026-10-31 23:59:59']]);

it('posts in the current period from a listener that runs after a transaction locked its ledgers', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));

    DB::transaction(function () {
        DB::afterCommit(function () {
            $this->travelTo(CarbonImmutable::parse('2026-02-01 00:00:01', 'UTC'));
            DB::transaction(function () {
                app(LedgerWriter::class)->lock('credit');
                postGrant('ann', 1, 'listener');
            });
        });
        app(LedgerWriter::class)->lock('credit');
        postGrant('ann', 1, 'posting');
    });

    $listener = LedgerTransaction::query()->where('idempotency_key', 'listener')->sole();

    expect($listener->period->starts_on->toDateString())->toBe('2026-02-01')
        ->and($listener->created_at->toDateString())->toBe('2026-02-01')
        ->and(app(Verifier::class)->verify())->toBe([]);
});
