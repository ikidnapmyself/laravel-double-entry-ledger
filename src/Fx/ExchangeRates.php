<?php

namespace Ikidnapmyself\DoubleEntryLedger\Fx;

use Carbon\CarbonInterface;

/**
 * A source of exchange rates the app plugs in, such as a central bank's reference rates.
 */
interface ExchangeRates
{
    /**
     * Units of `$to` for one unit of `$from` on the date, or null when the source has none. A numeric string,
     * so no precision is lost before the caller rounds.
     */
    public function rate(string $from, string $to, CarbonInterface $on): ?string;
}
