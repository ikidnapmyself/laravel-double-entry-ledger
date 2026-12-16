<?php

namespace Ikidnapmyself\DoubleEntryLedger\Postings;

use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Illuminate\Database\Eloquent\Model;

/**
 * One transaction type. New types extend this, and the writer never changes.
 */
abstract class Posting
{
    abstract public function ledger(): string;

    abstract public function type(): string;

    abstract public function idempotencyKey(): string;

    /**
     * Called while the ledger head is locked, so balances read here are current.
     *
     * @return list<Line>
     */
    abstract public function lines(Accounts $accounts): array;

    public function ref(): ?Model
    {
        return null;
    }

    public function reason(): ?string
    {
        return null;
    }

    public function actor(): ?Model
    {
        return null;
    }

    public function reverses(): ?LedgerTransaction
    {
        return null;
    }
}
