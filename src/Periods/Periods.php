<?php

namespace Ikidnapmyself\DoubleEntryLedger\Periods;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\ClosedPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerHead;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use LogicException;
use WeakMap;

/**
 * Periods follow one another without gaps or overlap. Each new period ends where the cadence in config ends
 * the unit it starts in, so a cadence change shapes the period after the open one.
 */
final class Periods
{
    /** @var WeakMap<DatabaseTransactionRecord, array{period: AccountingPeriod, at: CarbonImmutable}>|null the period a transaction locked its ledgers in */
    private static ?WeakMap $pinned = null;

    public function __construct(private Repository $config) {}

    public function cadence(): Cadence
    {
        return Cadence::fromConfig($this->config->get('ledger.periods.cadence', 'monthly'));
    }

    public function graceDays(): int
    {
        return (int) $this->config->get('ledger.periods.close_grace_days', 5);
    }

    /**
     * The open period holding the moment, created along with any periods missing before it. Returned with a
     * shared lock, which a close waits for.
     */
    public function current(?CarbonImmutable $at = null): AccountingPeriod
    {
        return self::assertOpen($this->holding($at));
    }

    public static function assertOpen(AccountingPeriod $period): AccountingPeriod
    {
        if ($period->status !== PeriodStatus::Open) {
            throw new ClosedPeriod("{$period->label()} is closed.");
        }

        return $period;
    }

    /**
     * Like current(), but the period may be closed.
     */
    public function holding(?CarbonImmutable $at = null): AccountingPeriod
    {
        $day = ($at ?? CarbonImmutable::now('UTC'))->utc()->startOfDay();
        $cadence = $this->cadence();

        $last = AccountingPeriod::query()->where('starts_on', '<=', $day->toDateString())->orderByDesc('starts_on')->first()
            ?? $this->first($cadence->startOf($day), $cadence);

        if ($last->ends_on === null && $cadence !== Cadence::None) {
            AccountingPeriod::query()
                ->whereKey($last->id)
                ->whereNull('ends_on')
                ->update(['ends_on' => $cadence->endOf($day)?->toDateString(), 'updated_at' => self::now()]);
            $last = AccountingPeriod::query()->lockForUpdate()->findOrFail($last->id);
        }

        for ($guard = 0; $last->ends_on !== null && $last->ends_on->toDateString() < $day->toDateString(); $guard++) {
            if ($guard > 10_000) {
                throw new LogicException('Too many periods to create at once.');
            }

            $last = $this->next($last, $cadence);
        }

        return AccountingPeriod::query()->whereKey($last->id)->sharedLock()->firstOrFail();
    }

    /**
     * The period a posting goes into, which may be closed, and its time.
     *
     * @return array{AccountingPeriod, CarbonImmutable}
     */
    public function forPosting(): array
    {
        $now = CarbonImmutable::now('UTC');
        $transaction = self::transaction();
        $pin = $transaction === null ? null : (self::$pinned[$transaction] ?? null);

        if ($pin === null) {
            return [$this->holding($now), $now];
        }

        $period = AccountingPeriod::query()->whereKey($pin['period']->id)->sharedLock()->firstOrFail();

        if ($period->status === PeriodStatus::Open) {
            return [$period, self::covers($period, $now) ? $now : $pin['at']];
        }

        // The transaction closed it itself. One period at a time, because a writer waiting for a head may hold any
        // later one, and nobody else can hold one that this transaction closed.
        while ($period->status === PeriodStatus::Closed && $period->ends_on !== null) {
            $period = $this->holding($period->ends_on->addDay());
        }

        $now = $now->max($period->starts_on->startOfDay());

        return [$period, $period->ends_on === null ? $now : $now->min($period->ends_on->endOfDay())];
    }

    /**
     * Keeps every later posting of the open transaction in this period. The transaction holds ledger heads, so
     * asking for the next period would deadlock with a writer that holds this one and waits for a head.
     */
    public function pin(AccountingPeriod $period, CarbonImmutable $at): void
    {
        $transaction = self::transaction();
        $pinned = self::$pinned ??= new WeakMap;

        if ($transaction === null || isset($pinned[$transaction])) {
            return;
        }

        $pinned[$transaction] = ['period' => $period, 'at' => $at];

        // A rollback to a savepoint ends the locks, but not the transaction.
        LedgerDatabase::connection()->afterRollBack(function () use ($pinned): void {
            $transaction = self::transaction();

            if ($transaction !== null) {
                unset($pinned[$transaction]);
            }
        });
    }

    /**
     * Keeps other writers from opening a period until the transaction ends. A transaction that closes its own period
     * may open the next one while it holds ledger heads, which another writer that opens one would wait for.
     */
    public function holdOpening(): void
    {
        self::oldest()->sharedLock()->firstOrFail();
    }

    /**
     * Moves a posting up to the period of the ledger's last transaction if that is later, so seq order is period
     * order. That period exists, so this creates none: writers that wait for the ledger's head may hold the lock that
     * creating one needs.
     *
     * @return array{AccountingPeriod, CarbonImmutable}
     */
    public function afterLast(LedgerHead $head, AccountingPeriod $period, CarbonImmutable $now): array
    {
        $last = LedgerTransaction::query()->where('ledger', $head->chain)->where('seq', $head->seq)->sharedLock()->first();

        if ($last === null) {
            return [$period, $now];
        }

        if ($last->period_id === $period->id) {
            // Outside the period only in a pinned one, where the last transaction may be newer than the pin.
            return [$period, self::covers($period, CarbonImmutable::now('UTC')) ? $now : $now->max($last->created_at->utc())];
        }

        // An earlier period isn't locked, because a writer that opens a period may hold the oldest one and wait for
        // this head. A start never changes, so a plain read will do. It misses only a period newer than its snapshot.
        $startsOn = AccountingPeriod::query()->find($last->period_id)?->starts_on;

        if ($startsOn !== null && ! $startsOn->gt($period->starts_on)) {
            return [$period, $now];
        }

        return [AccountingPeriod::query()->sharedLock()->findOrFail($last->period_id), $now->max($last->created_at->utc())];
    }

    /**
     * The open transaction. Listeners that run after its commit no longer see it.
     */
    private static function transaction(): ?DatabaseTransactionRecord
    {
        $connection = LedgerDatabase::connection()->getName();

        return app('db.transactions')->callbackApplicableTransactions()->first(fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $connection);
    }

    private static function covers(AccountingPeriod $period, CarbonImmutable $at): bool
    {
        $day = $at->utc()->toDateString();

        return $period->starts_on->toDateString() <= $day && ($period->ends_on === null || $period->ends_on->toDateString() >= $day);
    }

    /**
     * Creators of a period first lock the oldest one, so they take turns. Otherwise their inserts into the same index
     * gap deadlock in MySQL. They then wait for a ledger's head, so they must not lock any period that afterLast() can
     * ask for while it holds that head. It only asks for a later period than another, which the oldest never is.
     */
    private function next(AccountingPeriod $previous, Cadence $cadence): AccountingPeriod
    {
        self::oldest()->lockForUpdate()->firstOrFail();
        $startsOn = $previous->ends_on?->addDay() ?? throw new LogicException('An open-ended period has no next one.');

        $existing = AccountingPeriod::query()->where('starts_on', $startsOn->toDateString())->sharedLock()->first();

        if ($existing !== null) {
            return $existing;
        }

        AccountingPeriod::query()->insert($this->row($startsOn, $cadence));

        return AccountingPeriod::query()->where('starts_on', $startsOn->toDateString())->lockForUpdate()->firstOrFail();
    }

    /**
     * The row that writers who open a period take turns on.
     *
     * @return Builder<AccountingPeriod>
     */
    private static function oldest(): Builder
    {
        return AccountingPeriod::query()->whereKey(AccountingPeriod::query()->orderBy('starts_on')->value('id'));
    }

    /**
     * The very first period has no period before it to lock, so a duplicate is the row another writer made.
     */
    private function first(CarbonImmutable $startsOn, Cadence $cadence): AccountingPeriod
    {
        AccountingPeriod::query()->upsert([$this->row($startsOn, $cadence)], ['starts_on'], ['starts_on']);

        return AccountingPeriod::query()->where('starts_on', $startsOn->toDateString())->lockForUpdate()->firstOrFail();
    }

    /**
     * @return array<string, string|null>
     */
    private function row(CarbonImmutable $startsOn, Cadence $cadence): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'starts_on' => $startsOn->toDateString(),
            'ends_on' => $cadence->endOf($startsOn)?->toDateString(),
            'cadence' => $cadence->value,
            'status' => PeriodStatus::Open->value,
            'created_at' => self::now(),
            'updated_at' => self::now(),
        ];
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
    }
}
