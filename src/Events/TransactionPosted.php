<?php

namespace Ikidnapmyself\DoubleEntryLedger\Events;

use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;

/**
 * Dispatched once the outermost database transaction around a new posting commits. Never for a repeated
 * idempotency key or a posting that rolled back.
 */
final readonly class TransactionPosted
{
    public function __construct(public LedgerTransaction $transaction) {}
}
