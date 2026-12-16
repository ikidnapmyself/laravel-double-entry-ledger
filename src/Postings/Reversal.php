<?php

namespace Ikidnapmyself\DoubleEntryLedger\Postings;

use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Illuminate\Database\Eloquent\Model;

final class Reversal extends Posting
{
    public const TYPE = 'reversal';

    public function __construct(private LedgerTransaction $original, private string $reason, private ?Model $actor) {}

    public function ledger(): string
    {
        return $this->original->ledger;
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function idempotencyKey(): string
    {
        return "reversal:{$this->original->id}";
    }

    public function reverses(): LedgerTransaction
    {
        return $this->original;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function actor(): ?Model
    {
        return $this->actor;
    }

    public function lines(Accounts $accounts): array
    {
        return array_values($this->original->entries
            ->map(fn (LedgerEntry $entry): Line => new Line($accounts->locked($entry->account_id), -$entry->amount))
            ->all());
    }
}
