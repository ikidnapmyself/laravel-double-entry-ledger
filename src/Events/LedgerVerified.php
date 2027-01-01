<?php

namespace Ikidnapmyself\DoubleEntryLedger\Events;

/**
 * Dispatched after every verification, passed or failed. A period close verifies first, so a pass doesn't mean that
 * the period closed.
 */
final readonly class LedgerVerified
{
    /**
     * @param  list<string>  $failures  empty when the ledger passed
     * @param  bool  $sinceLastClose  whether only the history since the last close was asked for
     */
    public function __construct(public array $failures, public bool $sinceLastClose) {}

    public function passed(): bool
    {
        return $this->failures === [];
    }
}
