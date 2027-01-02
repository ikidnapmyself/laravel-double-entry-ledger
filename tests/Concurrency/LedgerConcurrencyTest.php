<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Accounts\AccountOwners;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\AlreadyReversed;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\IdempotencyConflict;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\InsufficientBalance;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\OwnerConflict;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\ImportedKey;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerHead;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodClose;
use Ikidnapmyself\DoubleEntryLedger\Periods\Periods;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodStatus;
use Ikidnapmyself\DoubleEntryLedger\Postings\Importer;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Postings\Posting;
use Ikidnapmyself\DoubleEntryLedger\Postings\Reversals;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\FakePosting;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('Forked writers need a database server.');
    }
});

it('keeps the chain gapless under concurrent postings', function () {
    foreach (range(0, 5) as $worker) {
        actor("worker {$worker}");
    }

    inParallel(6, fn (int $worker) => postGrant("worker {$worker}", 100, "grant:{$worker}"));

    expect(LedgerTransaction::query()->orderBy('seq')->pluck('seq')->all())->toBe([1, 2, 3, 4, 5, 6])
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('posts a repeated key once under concurrency', function () {
    actor('ann');

    inParallel(4, fn () => postGrant('ann', 1000, 'grant:ann'));

    expect(LedgerTransaction::query()->count())->toBe(1)
        ->and(balanceOf('ann'))->toBe(1000);
});

it('never takes a wallet below zero when spends race', function () {
    postGrant('ann', 300, 'grant:ann');

    inParallel(6, function () {
        try {
            postSpend('ann', 100);
        } catch (InsufficientBalance) {
        }
    });

    expect(balanceOf('ann'))->toBe(0)
        ->and(LedgerTransaction::query()->where('type', 'fake')->count())->toBe(3)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('reverses once when reversals race', function () {
    $grant = postGrant('ann', 300, 'grant:ann');

    inParallel(4, function () use ($grant) {
        try {
            app(Reversals::class)->reverse($grant, 'race');
        } catch (AlreadyReversed) {
        }
    });

    expect(LedgerTransaction::query()->where('reverses_id', $grant->id)->count())->toBe(1)
        ->and(balanceOf('ann'))->toBe(0)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('creates each period once when the first postings of a period race', function () {
    config(['ledger.periods.cadence' => 'weekly']);
    $this->travelTo(CarbonImmutable::parse('2026-09-30 12:00', 'UTC'));
    postGrant('ann', 1, 'first');
    $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00', 'UTC'));

    inParallel(6, fn (int $worker) => app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1, 'ledger' => $worker % 2 === 0 ? 'credit' : 'cost'],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1, 'ledger' => $worker % 2 === 0 ? 'credit' : 'cost'],
    ], "race:{$worker}", ledger: $worker % 2 === 0 ? 'credit' : 'cost')));

    expect(AccountingPeriod::query()->count())->toBe(4)
        ->and(LedgerTransaction::query()->count())->toBe(7)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses to import a key that a posting commits while the import waits', function () {
    actor('ann');
    postGrant('bob', 1, 'seed');

    inParallel(2, function (int $worker) {
        if ($worker === 0) {
            DB::transaction(function () {
                postGrant('ann', 500, 'grant:ann');
                usleep(800_000);
            });

            return;
        }

        usleep(300_000);

        try {
            app(Importer::class)->import('credit', 'import:1', fn (Accounts $accounts): array => [
                new Line($accounts->system('opening', 'EUR', allowsNegative: true), -500),
                new Line($accounts->of(actor('ann'), 'wallet', 'EUR'), 500),
            ], [['key' => 'grant:ann', 'type' => 'grant']]);
        } catch (IdempotencyConflict) {
        }
    });

    expect(balanceOf('ann'))->toBe(500)
        ->and(ImportedKey::query()->count())->toBe(0)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('keeps the chain in period order when postings race at a boundary', function () {
    actor('ann');
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'seed');

    inParallel(2, function (int $worker) {
        if ($worker === 0) {
            test()->travelTo(CarbonImmutable::parse('2026-02-01 00:00:00.01', 'UTC'));
            DB::transaction(function () {
                postGrant('ann', 5, 'february');
                usleep(800_000);
            });

            return;
        }

        usleep(300_000);
        test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59.99', 'UTC'));
        postGrant('ann', 5, 'january');
    });

    expect(LedgerTransaction::query()->count())->toBe(3)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when writers wait for the head across a period boundary', function () {
    actor('ann');
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'seed');
    $midnight = microtime(true) + 0.6;

    inParallel(3, function (int $worker) use ($midnight) {
        if ($worker === 0) {
            DB::transaction(function () {
                LedgerHead::query()->lockForUpdate()->findOrFail('credit');
                usleep(900_000);
            });

            return;
        }

        usleep(200_000);
        CarbonImmutable::setTestNow(fn (): CarbonImmutable => CarbonImmutable::parse(microtime(true) < $midnight ? '2026-01-31 23:59:59' : '2026-02-01 00:00:01', 'UTC'));

        // Inside a caller's transaction a deadlock isn't retried, so it would fail this worker.
        DB::transaction(fn () => postGrant('ann', 5, "grant:{$worker}"));
    });

    expect(LedgerTransaction::query()->count())->toBe(3)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('keeps every hash valid while an owner is replaced between postings', function () {
    postGrant('ann', 100, 'first');
    $account = LedgerAccount::query()->where('owner_key', ownerKey('ann'))->sole();
    actor('bob');

    inParallel(6, function (int $worker) use ($account) {
        for ($i = 0; $i < 10; $i++) {
            if ($worker === 0) {
                app(AccountOwners::class)->replace($account, "merged:{$i}", 'merge');
            } else {
                app(LedgerWriter::class)->post(new class("{$worker}:{$i}", $account->id) extends Posting
                {
                    public function __construct(private string $key, private string $account) {}

                    public function ledger(): string
                    {
                        return 'credit';
                    }

                    public function type(): string
                    {
                        return 'grant';
                    }

                    public function idempotencyKey(): string
                    {
                        return $this->key;
                    }

                    public function lines(Accounts $accounts): array
                    {
                        return [
                            new Line($accounts->system('system.issuance', 'EUR', allowsNegative: true), -1),
                            new Line($accounts->locked($this->account), 1),
                        ];
                    }
                });
            }
        }
    });

    expect($account->refresh()->owner_key)->toBe('merged:9')
        ->and($account->cached_balance)->toBe(150)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when an owner is replaced and posted to in one transaction across a period boundary', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'seed');
    actor('bob');
    actor('carl');

    inParallel(2, function (int $worker) {
        if ($worker === 0) {
            test()->travelTo(CarbonImmutable::parse('2026-02-01 00:00:01', 'UTC'));
            DB::transaction(function () {
                app(LedgerWriter::class)->lock('credit');
                app(AccountOwners::class)->replace(LedgerAccount::query()->where('owner_key', ownerKey('ann'))->sole(), actor('bob'), 'merged');
                usleep(800_000);
                postGrant('bob', 5, 'february');
            });

            return;
        }

        usleep(300_000);
        test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
        DB::transaction(fn () => postGrant('carl', 5, 'january'));
    });

    expect(LedgerTransaction::query()->count())->toBe(3)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses an owner that another replacement takes while this one waits', function () {
    postGrant('ann', 1, 'a');
    postGrant('bob', 1, 'b');

    inParallel(2, function (int $worker) {
        $account = LedgerAccount::query()->where('owner_key', ownerKey($worker === 0 ? 'ann' : 'bob'))->sole();

        if ($worker === 0) {
            DB::transaction(function () use ($account) {
                app(AccountOwners::class)->replace($account, 'merged:1', 'merge');
                usleep(800_000);
            });

            return;
        }

        usleep(300_000);
        expect(fn () => app(AccountOwners::class)->replace($account, 'merged:1', 'merge'))->toThrow(OwnerConflict::class);
    });

    expect(AuditEntry::query()->count())->toBe(1)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when one transaction posts on both sides of a period boundary', function (bool $replaces) {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'seed');
    array_map(actor(...), ['bob', 'carl', 'dora']);

    inParallel(3, function (int $worker) use ($replaces) {
        if ($worker === 0) {
            test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:58', 'UTC'));
            DB::transaction(function () use ($replaces) {
                app(LedgerWriter::class)->lock('credit');
                $replaces
                    ? app(AccountOwners::class)->replace(LedgerAccount::query()->where('owner_key', ownerKey('ann'))->sole(), actor('bob'), 'merged')
                    : postGrant('bob', 5, 'before');
                usleep(800_000);
                test()->travelTo(CarbonImmutable::parse('2026-02-01 00:00:01', 'UTC'));
                postGrant('bob', 5, 'after');
            });

            return;
        }

        usleep(300_000);
        test()->travelTo(CarbonImmutable::parse($worker === 1 ? '2026-01-31 23:59:59' : '2026-02-01 00:00:00', 'UTC'));
        DB::transaction(fn () => postGrant($worker === 1 ? 'carl' : 'dora', 5, "waits:{$worker}"));
    });

    expect(LedgerTransaction::query()->count())->toBe($replaces ? 4 : 5)
        ->and(app(Verifier::class)->verify())->toBe([]);
})->with(['after a replacement' => [true], 'after a posting' => [false]]);

it('does not deadlock across ledgers when a transaction locks them before it replaces an owner', function () {
    $onCost = fn (string $key) => app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1, 'ledger' => 'cost'],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1, 'ledger' => 'cost'],
    ], $key, ledger: 'cost'));
    $onCost('cost');
    postGrant('bob', 1, 'credit');
    $wallet = fn (string $ledger): LedgerAccount => LedgerAccount::query()->where('ledger', $ledger)->where('code', 'wallet')->sole();

    inParallel(2, function (int $worker) use ($wallet) {
        if ($worker === 0) {
            DB::transaction(function () use ($wallet) {
                app(LedgerWriter::class)->lock('credit', 'cost');
                app(AccountOwners::class)->replace($wallet('cost'), 'merged:1', 'merge');
                usleep(800_000);
                postGrant('bob', 1, 'after');
            });

            return;
        }

        usleep(300_000);
        DB::transaction(fn () => app(AccountOwners::class)->replace($wallet('credit'), 'merged:2', 'merge'));
    });

    expect(AuditEntry::query()->count())->toBe(2)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when a slow clock catches up inside a transaction', function (bool $replaces) {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    postGrant('ann', 1, 'february');
    actor('bob');
    actor('carl');

    inParallel(2, function (int $worker) use ($replaces) {
        if ($worker === 0) {
            test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
            DB::transaction(function () use ($replaces) {
                app(LedgerWriter::class)->lock('credit');
                $replaces
                    ? app(AccountOwners::class)->replace(LedgerAccount::query()->where('owner_key', ownerKey('ann'))->sole(), actor('bob'), 'merged')
                    : postGrant('bob', 1, 'slow');
                usleep(800_000);
                test()->travelTo(CarbonImmutable::parse('2026-03-01 00:00:01', 'UTC'));
                postGrant('bob', 1, 'caught up');
            });

            return;
        }

        usleep(300_000);
        test()->travelTo(CarbonImmutable::parse('2026-02-28 23:59:59', 'UTC'));
        DB::transaction(fn () => postGrant('carl', 1, 'waits'));
    });

    expect(LedgerTransaction::query()->count())->toBe($replaces ? 4 : 5)
        ->and(app(Verifier::class)->verify())->toBe([]);
})->with(['after a replacement' => [true], 'after a posting' => [false]]);

it('does not deadlock after a transaction closes the period it locked its ledgers in', function (bool $postsBetween) {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');
    actor('bob');
    actor('carl');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    DB::transaction(fn () => app(Periods::class)->holding());

    inParallel(2, function (int $worker) use ($postsBetween) {
        if ($worker === 0) {
            test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
            DB::transaction(function () use ($postsBetween) {
                app(LedgerWriter::class)->lock('credit');
                test()->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
                app(PeriodClose::class)->close(AccountingPeriod::query()->where('starts_on', '2026-01-01')->sole());
                $postsBetween && postGrant('bob', 1, 'february');
                usleep(1_500_000);
                test()->travelTo(CarbonImmutable::parse('2026-03-01 00:00:01', 'UTC'));
                postGrant('bob', 1, 'march clock');
            });

            return;
        }

        usleep(1_000_000);
        test()->travelTo(CarbonImmutable::parse('2026-02-28 23:59:59', 'UTC'));
        DB::transaction(fn () => postGrant('carl', 1, 'waits'));
    });

    $last = LedgerTransaction::query()->where('idempotency_key', 'march clock')->sole();

    expect($last->period->starts_on->toDateString())->toBe('2026-02-01')
        ->and($last->created_at->toDateString())->toBe('2026-02-28')
        ->and(LedgerTransaction::query()->count())->toBe($postsBetween ? 4 : 3)
        ->and(app(Verifier::class)->verify())->toBe([]);
})->with(['after a posting in the next one' => [true], 'straight away' => [false]]);

it('lets only one of an import and a posting on another ledger claim a key', function (bool $importsFirst) {
    actor('ann');
    $claim = [
        fn () => app(Importer::class)->import('credit', 'import:1', fn (Accounts $accounts): array => [
            new Line($accounts->system('opening', 'EUR', allowsNegative: true), -500),
            new Line($accounts->of(actor('ann'), 'wallet', 'EUR'), 500),
        ], [['key' => 'grant:ann', 'type' => 'grant']]),
        fn () => app(LedgerWriter::class)->post(new FakePosting([
            ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -500, 'ledger' => 'cost'],
            ['code' => 'wallet', 'owner' => 'ann', 'amount' => 500, 'ledger' => 'cost'],
        ], 'grant:ann', type: 'grant', ledger: 'cost')),
    ];
    [$first, $second] = $importsFirst ? $claim : array_reverse($claim);
    postGrant('ann', 1, 'seed');

    inParallel(2, function (int $worker) use ($first, $second) {
        if ($worker === 0) {
            DB::transaction(function () use ($first) {
                $first();
                usleep(800_000);
            });

            return;
        }

        usleep(300_000);
        expect($second)->toThrow(IdempotencyConflict::class);
    });

    expect(LedgerTransaction::query()->where('idempotency_key', 'grant:ann')->count() + ImportedKey::query()->where('idempotency_key', 'grant:ann')->count())->toBe(1)
        ->and(LedgerTransaction::query()->count())->toBe(2)
        ->and(app(Verifier::class)->verify())->toBe([]);
})->with(['the import first' => [true], 'the posting first' => [false]]);

it('returns the import to a posting that waited for it with one of its keys', function () {
    postGrant('ann', 1, 'seed');

    inParallel(2, function (int $worker) {
        if ($worker === 0) {
            DB::transaction(function () {
                app(Importer::class)->import('credit', 'import:1', fn (Accounts $accounts): array => [
                    new Line($accounts->system('opening', 'EUR', allowsNegative: true), -500),
                    new Line($accounts->of(actor('ann'), 'wallet', 'EUR'), 500),
                ], [['key' => 'grant:ann', 'type' => 'grant']]);
                usleep(800_000);
            });

            return;
        }

        usleep(300_000);
        expect(postGrant('ann', 500, 'grant:ann')->idempotency_key)->toBe('import:1');
    });

    expect(balanceOf('ann'))->toBe(501)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when a slow clock is corrected while another writer opens the next period', function (bool $locks) {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    postGrant('ann', 1, 'february');

    inParallel(2, function (int $worker) use ($locks) {
        if ($worker === 0) {
            test()->travelTo(CarbonImmutable::parse('2026-03-01 00:00:01', 'UTC'));
            DB::transaction(function () {
                app(Periods::class)->holding();
                usleep(800_000);
                postGrant('ann', 1, 'march');
            });

            return;
        }

        usleep(300_000);
        test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
        DB::transaction(function () use ($locks) {
            $locks && app(LedgerWriter::class)->lock('cost', 'credit');
            postGrant('ann', 1, 'slow');
        });
    });

    expect(LedgerTransaction::query()->count())->toBe(4)
        ->and(app(Verifier::class)->verify())->toBe([]);
})->with(['in a posting' => [false], 'in a lock of two ledgers' => [true]]);

it('does not deadlock when a slow clock is corrected in a transaction that read before the last posting', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');

    inParallel(2, function (int $worker) {
        if ($worker === 0) {
            usleep(200_000);
            test()->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
            postGrant('ann', 1, 'february');
            test()->travelTo(CarbonImmutable::parse('2026-03-01 00:00:01', 'UTC'));
            DB::transaction(function () {
                app(Periods::class)->holding();
                usleep(1_000_000);
                postGrant('ann', 1, 'march');
            });

            return;
        }

        test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
        DB::transaction(function () {
            LedgerTransaction::query()->count();
            usleep(700_000);
            postGrant('ann', 1, 'slow');
        });
    });

    expect(LedgerTransaction::query()->count())->toBe(4)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when two imports each use the key of the other', function () {
    postGrant('ann', 1, 'seed');
    $import = fn (string $ledger, string $key, string $used) => app(Importer::class)->import($ledger, $key, function (Accounts $accounts): array {
        usleep(500_000);

        return [
            new Line($accounts->system('opening', 'EUR', allowsNegative: true), -500),
            new Line($accounts->of(actor('ann'), 'wallet', 'EUR'), 500),
        ];
    }, [['key' => $used, 'type' => 'grant']]);

    inParallel(2, function (int $worker) use ($import) {
        if ($worker === 0) {
            DB::transaction(fn () => $import('credit', 'a', 'b'));

            return;
        }

        usleep(200_000);
        expect(fn () => DB::transaction(fn () => $import('cost', 'b', 'a')))->toThrow(IdempotencyConflict::class);
    });

    expect(LedgerTransaction::query()->count())->toBe(2)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock on the oldest period when it holds the last posting of the ledger', function () {
    actor('ann');
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    DB::transaction(fn () => app(Periods::class)->holding());

    inParallel(2, function (int $worker) {
        if ($worker === 0) {
            DB::transaction(function () {
                LedgerHead::query()->lockForUpdate()->findOrFail('credit');
                usleep(800_000);
                postGrant('ann', 1, 'february');
            });

            return;
        }

        usleep(300_000);
        test()->travelTo(CarbonImmutable::parse('2026-03-01 00:00:01', 'UTC'));
        DB::transaction(fn () => postGrant('ann', 1, 'march'));
    });

    expect(LedgerTransaction::query()->count())->toBe(3)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when a transaction closes the period it locked its ledgers in while another opens the next', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    postGrant('ann', 1, 'february');

    inParallel(2, function (int $worker) {
        if ($worker === 0) {
            test()->travelTo(CarbonImmutable::parse('2026-02-28 23:59:59', 'UTC'));
            DB::transaction(function () {
                app(LedgerWriter::class)->lock('credit');
                test()->travelTo(CarbonImmutable::parse('2026-03-10 12:00', 'UTC'));
                usleep(800_000);
                app(PeriodClose::class)->close(AccountingPeriod::query()->where('starts_on', '2026-02-01')->sole());
                postGrant('ann', 1, 'closer');
            });

            return;
        }

        usleep(300_000);
        test()->travelTo(CarbonImmutable::parse('2026-03-10 12:00', 'UTC'));
        DB::transaction(fn () => postGrant('ann', 1, 'opener'));
    });

    expect(LedgerTransaction::query()->count())->toBe(4)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when a transaction closes the oldest period while another locks the same ledger', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    DB::transaction(fn () => app(Periods::class)->holding());

    inParallel(2, function (int $worker) {
        if ($worker === 0) {
            test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
            DB::transaction(function () {
                app(LedgerWriter::class)->lock('credit');
                test()->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
                usleep(800_000);
                app(PeriodClose::class)->close(AccountingPeriod::query()->where('starts_on', '2026-01-01')->sole());
                postGrant('ann', 1, 'closer');
            });

            return;
        }

        usleep(300_000);
        DB::transaction(function () {
            app(LedgerWriter::class)->lock('credit');
            postGrant('ann', 1, 'waits');
        });
    });

    expect(LedgerTransaction::query()->count())->toBe(3)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when a transaction opens the next period while a slow clock waits in the oldest', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    postGrant('ann', 1, 'february');

    inParallel(2, function (int $worker) {
        if ($worker === 0) {
            test()->travelTo(CarbonImmutable::parse('2026-02-28 23:59:59', 'UTC'));
            DB::transaction(function () {
                app(LedgerWriter::class)->lock('credit');
                test()->travelTo(CarbonImmutable::parse('2026-03-10 12:00', 'UTC'));
                usleep(800_000);
                app(PeriodClose::class)->close(AccountingPeriod::query()->where('starts_on', '2026-02-01')->sole());
                postGrant('ann', 1, 'closer');
            });

            return;
        }

        usleep(300_000);
        test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
        DB::transaction(fn () => postGrant('ann', 1, 'slow'));
    });

    expect(LedgerTransaction::query()->count())->toBe(4)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses an earlier period close after locking while another writer waits in that period', function (bool $successorExists) {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    postGrant('ann', 1, 'february');

    if ($successorExists) {
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00', 'UTC'));
        DB::transaction(fn () => app(Periods::class)->holding());
    }

    inParallel(2, function (int $worker) use ($successorExists) {
        if ($worker === 0) {
            test()->travelTo(CarbonImmutable::parse('2026-03-10 12:00', 'UTC'));
            DB::transaction(function () {
                app(LedgerWriter::class)->lock('credit');
                usleep(800_000);
                expect(fn () => app(PeriodClose::class)->close(AccountingPeriod::query()->where('starts_on', '2026-02-01')->sole()))
                    ->toThrow(LogicException::class, 'Close earlier periods before calling LedgerWriter::lock().');
                postGrant('ann', 1, 'march');
            });

            return;
        }

        usleep(300_000);
        test()->travelTo(CarbonImmutable::parse('2026-02-28 23:59:59', 'UTC'));
        DB::transaction(function () use ($successorExists) {
            app(LedgerWriter::class)->lock($successorExists ? 'credit' : 'cost');
        });
    });

    expect(AccountingPeriod::query()->orderBy('starts_on')->pluck('status')->all())->toBe([PeriodStatus::Closed, PeriodStatus::Open, PeriodStatus::Open])
        ->and(LedgerTransaction::query()->count())->toBe(3)
        ->and(app(Verifier::class)->verify())->toBe([]);
})->with([false, true]);

it('keeps one of two transactions whose keys cross on different ledgers', function () {
    postGrant('ann', 1, 'seed');
    $onCost = fn (string $key) => app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1, 'ledger' => 'cost'],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1, 'ledger' => 'cost'],
    ], $key, type: 'grant', ledger: 'cost'));

    inParallel(2, function (int $worker) use ($onCost) {
        try {
            if ($worker === 0) {
                DB::transaction(function () use ($onCost) {
                    app(LedgerWriter::class)->lock('cost');
                    $onCost('c');
                    usleep(800_000);
                    $onCost('b');
                });

                return;
            }

            usleep(300_000);
            DB::transaction(function () {
                app(LedgerWriter::class)->lock('credit');
                app(Importer::class)->import('credit', 'import:1', fn (Accounts $accounts): array => [
                    new Line($accounts->system('opening', 'EUR', allowsNegative: true), -500),
                    new Line($accounts->of(actor('ann'), 'wallet', 'EUR'), 500),
                ], array_map(fn (string $key): array => ['key' => $key, 'type' => 'grant'], ['a', 'b', 'c']));
            });
        } catch (IdempotencyConflict|DeadlockException) {
            // One of them claims a key of the other, so it can't succeed. Which error it gets depends on the order.
        }
    });

    $posted = LedgerTransaction::query()->where('ledger', 'cost')->orderBy('seq')->pluck('idempotency_key')->all();
    $imported = ImportedKey::query()->orderBy('idempotency_key')->pluck('idempotency_key')->all();

    expect([$posted, $imported])->toBeIn([[['c', 'b'], []], [[], ['a', 'b', 'c']]])
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when two transactions locked in a closed period open the next one', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    AccountingPeriod::query()->where('starts_on', '>', '2026-01-01')->delete();
    expect(AccountingPeriod::query()->pluck('status')->all())->toBe([PeriodStatus::Closed]);

    inParallel(2, function (int $worker) {
        $ledger = ['credit', 'cost'][$worker];
        test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
        DB::listen(function (QueryExecuted $query) {
            if (preg_match('/^select .*ledger_periods.*starts_on. <= .*(for share|lock in share mode)/', $query->sql) === 1) {
                usleep(500_000);
            }
        });

        DB::transaction(function () use ($ledger) {
            app(LedgerWriter::class)->lock($ledger);
            usleep(300_000);
            app(LedgerWriter::class)->post(new FakePosting([
                ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1, 'ledger' => $ledger],
                ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1, 'ledger' => $ledger],
            ], "slow-{$ledger}", type: 'grant', ledger: $ledger));
        });
    });

    expect(AccountingPeriod::query()->orderBy('starts_on')->get()->map(fn (AccountingPeriod $period) => $period->starts_on->toDateString())->all())->toBe(['2026-01-01', '2026-02-01'])
        ->and(LedgerTransaction::query()->count())->toBe(3)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when an older snapshot misses the period that another transaction closes', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    AccountingPeriod::query()->where('starts_on', '>', '2026-01-01')->delete();
    $onLedger = fn (string $ledger) => app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1, 'ledger' => $ledger],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1, 'ledger' => $ledger],
    ], "on-{$ledger}", type: 'grant', ledger: $ledger));

    inParallel(2, function (int $worker) use ($onLedger) {
        if ($worker === 0) {
            test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));
            DB::transaction(function () use ($onLedger) {
                AccountingPeriod::query()->count();
                usleep(1_200_000);
                app(LedgerWriter::class)->lock('credit');
                $onLedger('credit');
            });

            return;
        }

        usleep(300_000);
        test()->travelTo(CarbonImmutable::parse('2026-02-28 23:59:59', 'UTC'));
        DB::transaction(fn () => app(Periods::class)->holding());
        DB::transaction(function () use ($onLedger) {
            app(LedgerWriter::class)->lock('cost');
            test()->travelTo(CarbonImmutable::parse('2026-03-10 12:00', 'UTC'));
            app(PeriodClose::class)->close(AccountingPeriod::query()->where('starts_on', '2026-02-01')->sole());
            usleep(1_500_000);
            $onLedger('cost');
        });
    });

    expect(AccountingPeriod::query()->orderBy('starts_on')->pluck('status')->all())->toBe([PeriodStatus::Closed, PeriodStatus::Closed, PeriodStatus::Open])
        ->and(LedgerTransaction::query()->count())->toBe(3)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('does not deadlock when one of two transactions locked in a closed period closes the next one', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-15 12:00', 'UTC'));
    postGrant('ann', 1, 'january');
    $this->travelTo(CarbonImmutable::parse('2026-02-10 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    DB::transaction(fn () => app(Periods::class)->holding());

    inParallel(2, function (int $worker) {
        $ledger = ['cost', 'credit'][$worker];
        test()->travelTo(CarbonImmutable::parse('2026-01-31 23:59:59', 'UTC'));

        DB::transaction(function () use ($worker, $ledger) {
            app(LedgerWriter::class)->lock($ledger);

            if ($worker === 0) {
                test()->travelTo(CarbonImmutable::parse('2026-03-10 12:00', 'UTC'));
                app(PeriodClose::class)->close(AccountingPeriod::query()->where('starts_on', '2026-02-01')->sole());
                usleep(1_500_000);
            } else {
                usleep(800_000);
            }

            app(LedgerWriter::class)->post(new FakePosting([
                ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1, 'ledger' => $ledger],
                ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1, 'ledger' => $ledger],
            ], "on-{$ledger}", type: 'grant', ledger: $ledger));
        });
    });

    expect(AccountingPeriod::query()->orderBy('starts_on')->pluck('status')->all())->toBe([PeriodStatus::Closed, PeriodStatus::Closed, PeriodStatus::Open])
        ->and(LedgerTransaction::query()->count())->toBe(3)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses a key that a posting on another ledger commits while this one waits', function () {
    postGrant('ann', 1, 'seed');
    $post = fn (string $ledger) => app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1, 'ledger' => $ledger],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1, 'ledger' => $ledger],
    ], 'shared', type: 'grant', ledger: $ledger));

    inParallel(2, function (int $worker) use ($post) {
        if ($worker === 0) {
            DB::transaction(function () use ($post) {
                $post('cost');
                usleep(800_000);
            });

            return;
        }

        usleep(300_000);
        expect(fn () => $post('credit'))->toThrow(IdempotencyConflict::class);
    });

    expect(LedgerTransaction::query()->where('idempotency_key', 'shared')->pluck('ledger')->all())->toBe(['cost'])
        ->and(app(Verifier::class)->verify())->toBe([]);
});
