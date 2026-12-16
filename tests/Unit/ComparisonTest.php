<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Periods\Cadence;
use Ikidnapmyself\DoubleEntryLedger\Reports\Comparison;

it('shifts a span back one month', function () {
    $comparison = Comparison::previousMonth(CarbonImmutable::parse('2026-10-05'), CarbonImmutable::parse('2026-10-20'));

    expect($comparison->previousFrom->toDateString())->toBe('2026-09-05')
        ->and($comparison->previousTo->toDateString())->toBe('2026-09-20');
});

it('clamps to the end of a shorter month instead of overflowing', function () {
    $comparison = Comparison::previousMonth(CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31'));

    expect($comparison->previousFrom->toDateString())->toBe('2026-02-01')
        ->and($comparison->previousTo->toDateString())->toBe('2026-02-28');
});

it('keeps the current span as given', function () {
    $comparison = Comparison::previousMonth(CarbonImmutable::parse('2026-10-05'), CarbonImmutable::parse('2026-10-20'));

    expect($comparison->from->toDateString())->toBe('2026-10-05')
        ->and($comparison->to->toDateString())->toBe('2026-10-20');
});

it('shifts by each cadence', function (Cadence $cadence, string $from, string $to) {
    $comparison = Comparison::previous($cadence, CarbonImmutable::parse('2026-05-31'), CarbonImmutable::parse('2026-05-31'));

    expect($comparison->previousFrom->toDateString())->toBe($from)
        ->and($comparison->previousTo->toDateString())->toBe($to);
})->with([
    [Cadence::Weekly, '2026-05-24', '2026-05-24'],
    [Cadence::Quarterly, '2026-02-28', '2026-02-28'],
    [Cadence::Yearly, '2025-05-31', '2025-05-31'],
]);

it('has no previous span without a cadence', function () {
    Comparison::previous(Cadence::None, CarbonImmutable::parse('2026-05-31'), CarbonImmutable::parse('2026-05-31'));
})->throws(InvalidArgumentException::class);
