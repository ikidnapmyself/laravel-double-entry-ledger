<?php

namespace Ikidnapmyself\DoubleEntryLedger\Reports;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Periods\Cadence;

/**
 * A span and the same span one cadence unit earlier.
 */
final readonly class Comparison
{
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public CarbonImmutable $previousFrom,
        public CarbonImmutable $previousTo,
    ) {}

    public static function previous(Cadence $cadence, CarbonImmutable $from, CarbonImmutable $to): self
    {
        return new self($from, $to, $cadence->shiftBack($from), $cadence->shiftBack($to));
    }

    public static function previousMonth(CarbonImmutable $from, CarbonImmutable $to): self
    {
        return self::previous(Cadence::Monthly, $from, $to);
    }
}
