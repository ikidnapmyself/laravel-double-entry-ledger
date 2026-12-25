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

    /**
     * Stored on the transaction and hashed with it. Values are strings, integers, booleans, null or arrays of them.
     *
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        return [];
    }

    /**
     * What the idempotency key was used for, such as a hash of the request. A repeated key with another
     * fingerprint throws IdempotencyConflict. Leave amounts out when lines() computes them under the lock.
     */
    public function fingerprint(): ?string
    {
        return null;
    }
}
