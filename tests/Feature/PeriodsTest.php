<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Periods\Cadence;
use Ikidnapmyself\DoubleEntryLedger\Periods\Periods;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodStatus;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;

/**
 * @return list<array{string, string|null, string}>
 */
function spans(): array
{
    return array_values(AccountingPeriod::query()->orderBy('starts_on')->get()
        ->map(fn (AccountingPeriod $period): array => [$period->starts_on->toDateString(), $period->ends_on?->toDateString(), $period->cadence->value])
        ->all());
}

function postOn(string $date, string $key): void
{
    test()->travelTo(CarbonImmutable::parse("{$date} 12:00", 'UTC'));
    postGrant('ann', 1, $key);
}

it('cuts periods by each cadence', function (string $cadence, string $date, string $startsOn, ?string $endsOn) {
    config(['ledger.periods.cadence' => $cadence]);

    $period = app(Periods::class)->current(CarbonImmutable::parse($date, 'UTC'));

    expect($period->starts_on->toDateString())->toBe($startsOn)
        ->and($period->ends_on?->toDateString())->toBe($endsOn)
        ->and($period->cadence)->toBe(Cadence::from($cadence))
        ->and($period->status)->toBe(PeriodStatus::Open);
})->with([
    'weekly, ISO Monday to Sunday' => ['weekly', '2026-10-01 09:00', '2026-09-28', '2026-10-04'],
    'weekly across the new year' => ['weekly', '2026-12-31 09:00', '2026-12-28', '2027-01-03'],
    'monthly' => ['monthly', '2026-02-14 09:00', '2026-02-01', '2026-02-28'],
    'quarterly' => ['quarterly', '2026-05-20 09:00', '2026-04-01', '2026-06-30'],
    'yearly' => ['yearly', '2026-05-20 09:00', '2026-01-01', '2026-12-31'],
    'none' => ['none', '2026-05-20 09:00', '2026-05-20', null],
]);

it('fills every period between two postings, so there are no gaps', function () {
    config(['ledger.periods.cadence' => 'weekly']);

    postOn('2026-09-30', 'a');
    postOn('2026-10-20', 'b');

    expect(spans())->toBe([
        ['2026-09-28', '2026-10-04', 'weekly'],
        ['2026-10-05', '2026-10-11', 'weekly'],
        ['2026-10-12', '2026-10-18', 'weekly'],
        ['2026-10-19', '2026-10-25', 'weekly'],
    ])->and(app(Verifier::class)->verify())->toBe([]);
});

it('keeps the open period when the cadence changes and applies the new one at the next boundary', function () {
    postOn('2026-02-10', 'monthly');

    config(['ledger.periods.cadence' => 'quarterly']);
    postOn('2026-02-25', 'still february');
    postOn('2026-03-05', 'first quarterly');
    postOn('2026-04-02', 'second quarterly');

    expect(spans())->toBe([
        ['2026-02-01', '2026-02-28', 'monthly'],
        ['2026-03-01', '2026-03-31', 'quarterly'],
        ['2026-04-01', '2026-06-30', 'quarterly'],
    ])->and(app(Verifier::class)->verify())->toBe([]);
});

it('starts a short weekly period after a month that ends mid-week', function () {
    postOn('2026-09-10', 'monthly');

    config(['ledger.periods.cadence' => 'weekly']);
    postOn('2026-10-01', 'weekly');

    expect(spans())->toBe([
        ['2026-09-01', '2026-09-30', 'monthly'],
        ['2026-10-01', '2026-10-04', 'weekly'],
    ]);
});

it('keeps one open-ended period with none and checks the chain from the first entry', function () {
    config(['ledger.periods.cadence' => 'none']);

    postOn('2026-01-10', 'a');
    postOn('2027-06-10', 'b');

    expect(spans())->toBe([['2026-01-10', null, 'none']])
        ->and(app(Verifier::class)->verify())->toBe([]);

    DB::table('ledger_entries')->where('amount', 1)->limit(1)->update(['amount' => 2]);

    expect(app(Verifier::class)->verify())->toContain('credit seq 1: hash does not match its contents.');
});

it('ends the open-ended period at the next boundary when a cadence is set', function () {
    config(['ledger.periods.cadence' => 'none']);
    postOn('2026-01-10', 'none');

    config(['ledger.periods.cadence' => 'monthly']);
    postOn('2026-03-15', 'monthly');
    postOn('2026-04-02', 'next month');

    expect(spans())->toBe([
        ['2026-01-10', '2026-03-31', 'none'],
        ['2026-04-01', '2026-04-30', 'monthly'],
    ])->and(app(Verifier::class)->verify())->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-04-07', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();

    expect(AccountingPeriod::query()->where('starts_on', '2026-01-10')->firstOrFail()->status)->toBe(PeriodStatus::Closed);
});

it('opens an open-ended period after the last one when the cadence turns to none', function () {
    postOn('2026-02-10', 'monthly');

    config(['ledger.periods.cadence' => 'none']);
    postOn('2026-02-20', 'same month');
    postOn('2026-05-01', 'none');

    expect(spans())->toBe([
        ['2026-02-01', '2026-02-28', 'monthly'],
        ['2026-03-01', null, 'none'],
    ]);
});

it('closes a weekly period after its grace days', function () {
    config(['ledger.periods.cadence' => 'weekly', 'ledger.periods.close_grace_days' => 1]);
    postOn('2026-09-30', 'a');

    $this->travelTo(CarbonImmutable::parse('2026-10-06', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();

    expect(AccountingPeriod::query()->where('starts_on', '2026-09-28')->firstOrFail()->status)->toBe(PeriodStatus::Closed)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('finds periods that leave a gap or overlap', function () {
    config(['ledger.periods.cadence' => 'monthly']);
    postOn('2026-02-10', 'a');
    postOn('2026-03-10', 'b');
    postOn('2026-04-10', 'c');

    DB::table('ledger_periods')->where('starts_on', '2026-03-01')->update(['ends_on' => '2026-03-30']);

    expect(app(Verifier::class)->verify())->toContain("Period 2026-04-01: doesn't start the day after the period before it ends.");
});

it('refuses an unknown cadence', function () {
    config(['ledger.periods.cadence' => 'fortnightly']);

    app(Periods::class)->current();
})->throws(InvalidArgumentException::class, 'Unknown period cadence fortnightly.');
