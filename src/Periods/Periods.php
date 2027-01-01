<?php

namespace Ikidnapmyself\DoubleEntryLedger\Periods;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\ClosedPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerHead;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;
use WeakMap;

/**
 * Periods follow one another without gaps or overlap. Each new period ends where the cadence in config ends
 * the unit it starts in, so a cadence change shapes the period after the open one.
 */
final class Periods
{
    /** @var WeakMap<Connection, array{period: AccountingPeriod, at: CarbonImmutable}>|null the period each open transaction posts in */
    private static ?WeakMap $posting = null;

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
     * The period a posting goes into and its time, which may be closed. A transaction that runs past the end of its
     * period stays in it, at the last time it posted there. It holds a ledger's head by then, so asking for the next
     * period would deadlock with a writer that holds this one and waits for that head.
     *
     * @return array{AccountingPeriod, CarbonImmutable}
     */
    public function forPosting(): array
    {
        $now = CarbonImmutable::now('UTC');
        $held = self::$posting[LedgerDatabase::connection()] ?? null;

        if ($held !== null && $held['period']->ends_on !== null && $held['period']->ends_on->toDateString() < $now->toDateString()) {
            $period = AccountingPeriod::query()->whereKey($held['period']->id)->sharedLock()->firstOrFail();

            if ($period->status === PeriodStatus::Open) {
                return [$period, $held['at']];
            }
        }

        $period = $this->holding($now);

        // A slow clock doesn't take the transaction back to a period before the one it reached.
        if ($held === null || $period->starts_on->gte($held['period']->starts_on)) {
            $this->hold($period, $now);
        }

        return [$period, $now];
    }

    /**
     * Moves a posting up to the period of the ledger's last transaction if that is later, so seq order is period
     * order. That period exists, so this creates none: that would lock the period before it, which writers waiting
     * for the ledger's head hold.
     *
     * @return array{AccountingPeriod, CarbonImmutable}
     */
    public function afterLast(LedgerHead $head, AccountingPeriod $period, CarbonImmutable $now): array
    {
        $last = LedgerTransaction::query()->where('ledger', $head->chain)->where('seq', $head->seq)->sharedLock()->first();

        if ($last === null || $last->period_id === $period->id) {
            return [$period, $now];
        }

        $later = AccountingPeriod::query()->sharedLock()->findOrFail($last->period_id);

        if (! $later->starts_on->gt($period->starts_on)) {
            return [$period, $now];
        }

        $now = $now->max($last->created_at->utc());
        $this->hold($later, $now);

        return [$later, $now];
    }

    private function hold(AccountingPeriod $period, CarbonImmutable $at): void
    {
        $connection = LedgerDatabase::connection();
        $open = self::$posting ??= new WeakMap;

        if (! isset($open[$connection])) {
            $forget = function () use ($open, $connection): void {
                unset($open[$connection]);
            };
            $connection->afterCommit($forget);
            $connection->afterRollBack($forget);
        }

        $open[$connection] = ['period' => $period, 'at' => $at];
    }

    /**
     * Creators of the next period first lock the one before it, so they take turns. Otherwise their inserts
     * into the same index gap deadlock in MySQL.
     */
    private function next(AccountingPeriod $previous, Cadence $cadence): AccountingPeriod
    {
        AccountingPeriod::query()->whereKey($previous->id)->lockForUpdate()->firstOrFail();
        $startsOn = $previous->ends_on?->addDay() ?? throw new LogicException('An open-ended period has no next one.');

        $existing = AccountingPeriod::query()->where('starts_on', $startsOn->toDateString())->lockForUpdate()->first();

        if ($existing !== null) {
            return $existing;
        }

        AccountingPeriod::query()->insert($this->row($startsOn, $cadence));

        return AccountingPeriod::query()->where('starts_on', $startsOn->toDateString())->lockForUpdate()->firstOrFail();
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
