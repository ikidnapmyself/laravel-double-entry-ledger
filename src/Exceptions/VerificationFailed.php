<?php

namespace Ikidnapmyself\DoubleEntryLedger\Exceptions;

final class VerificationFailed extends LedgerException
{
    /**
     * @param  list<string>  $failures
     */
    public function __construct(public readonly array $failures)
    {
        parent::__construct('Ledger verification failed: '.implode(' ', array_slice($failures, 0, 5)));
    }
}
