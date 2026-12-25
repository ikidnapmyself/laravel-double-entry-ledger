<?php

namespace Ikidnapmyself\DoubleEntryLedger\Postings;

use Ikidnapmyself\DoubleEntryLedger\Audit\Audit;
use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\AlreadyReversed;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\NotReversible;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Corrections are reversals: a mirror of the original, posted once, with a reason in the audit log.
 */
final class Reversals
{
    public function __construct(private LedgerWriter $writer, private Audit $audit, private Repository $config) {}

    public function reverse(LedgerTransaction $original, string $reason, ?Model $actor = null): LedgerTransaction
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reversal needs a reason.');
        }

        if (! $this->reversible($original->type)) {
            throw new NotReversible("Transactions of type {$original->type} change state outside the ledger and can't be reversed.");
        }

        return LedgerDatabase::connection()->transaction(function () use ($original, $reason, $actor): LedgerTransaction {
            $reversal = $this->writer->post(new Reversal($original, $reason, $actor));

            if (! $reversal->wasRecentlyCreated) {
                throw new AlreadyReversed("Transaction {$original->id} is already reversed.");
            }

            $this->audit->record('ledger.reversed', $reversal, $reason, $actor, ['original' => $original->id]);

            return $reversal;
        }, LedgerWriter::ATTEMPTS);
    }

    public function reversible(string $type): bool
    {
        $types = $this->config->get('ledger.reversible_types', []);

        return $type === Reversal::TYPE || in_array($type, is_array($types) ? $types : [], true);
    }
}
