<?php

namespace Ikidnapmyself\DoubleEntryLedger\Accounts;

use Ikidnapmyself\DoubleEntryLedger\Exceptions\InsufficientBalance;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use InvalidArgumentException;

/**
 * The debit side of a posting that takes value out of one account.
 */
final readonly class Wallet
{
    public function __construct(public LedgerAccount $account) {}

    public function balance(): int
    {
        return $this->account->cached_balance;
    }

    /**
     * @return list<Line>
     */
    public function spend(int $amount): array
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException("A wallet can't spend {$amount}.");
        }

        if ($amount > $this->balance()) {
            throw new InsufficientBalance("Wallet holds {$this->balance()}, {$amount} needed.");
        }

        return [new Line($this->account, -$amount)];
    }

    /**
     * Takes the whole amount, and whatever the balance can't cover takes the account below 0.
     *
     * @return list<Line>
     */
    public function charge(int $amount): array
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException("A wallet can't be charged {$amount}.");
        }

        return [new Line($this->account, -$amount, overdraws: true)];
    }
}
