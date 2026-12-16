<?php

namespace Ikidnapmyself\DoubleEntryLedger\Fx;

use Carbon\CarbonInterface;

/**
 * Rates that don't change with the date. For tests, and for apps with a pegged or internal unit.
 */
final readonly class FixedExchangeRates implements ExchangeRates
{
    /**
     * @param  array<string, string>  $rates  keyed "FROM/TO"
     */
    public function __construct(private array $rates = []) {}

    public function rate(string $from, string $to, CarbonInterface $on): ?string
    {
        if ($from === $to) {
            return '1';
        }

        return $this->rates["{$from}/{$to}"] ?? null;
    }
}
