<?php

namespace Ikidnapmyself\DoubleEntryLedger\Periods;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

enum Cadence: string
{
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';
    case None = 'none';

    public static function fromConfig(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? throw new InvalidArgumentException("Unknown period cadence {$value}."))
            : throw new InvalidArgumentException('The period cadence must be a string.');
    }

    public function startOf(CarbonImmutable $day): CarbonImmutable
    {
        return match ($this) {
            self::Weekly => $day->startOfWeek(CarbonImmutable::MONDAY),
            self::Monthly => $day->startOfMonth(),
            self::Quarterly => $day->startOfQuarter(),
            self::Yearly => $day->startOfYear(),
            self::None => $day->startOfDay(),
        };
    }

    /**
     * The last day of the cadence unit that holds the day, or null for no end.
     */
    public function endOf(CarbonImmutable $day): ?CarbonImmutable
    {
        return match ($this) {
            self::Weekly => $day->endOfWeek(CarbonImmutable::SUNDAY)->startOfDay(),
            self::Monthly => $day->endOfMonth()->startOfDay(),
            self::Quarterly => $day->endOfQuarter()->startOfDay(),
            self::Yearly => $day->endOfYear()->startOfDay(),
            self::None => null,
        };
    }

    /**
     * The same span one unit earlier, clamped to the end of a shorter month.
     */
    public function shiftBack(CarbonImmutable $day): CarbonImmutable
    {
        return match ($this) {
            self::Weekly => $day->subWeek(),
            self::Monthly => $day->subMonthNoOverflow(),
            self::Quarterly => $day->subQuarterNoOverflow(),
            self::Yearly => $day->subYearNoOverflow(),
            self::None => throw new InvalidArgumentException('Without a cadence there is no previous period.'),
        };
    }
}
