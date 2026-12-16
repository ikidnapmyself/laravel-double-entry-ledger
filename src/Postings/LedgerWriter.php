<?php

namespace Ikidnapmyself\DoubleEntryLedger\Postings;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Audit\Audit;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Chain\Ledgers;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\IdempotencyConflict;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\InsufficientBalance;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\UnbalancedPosting;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerHead;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Periods\Periods;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only writer of ledger rows.
 */
final class LedgerWriter
{
    /**
     * Writers on different ledgers don't share a head lock. In MySQL, their idempotency lookups take gap locks
     * on the same unique index, and their inserts into that gap can deadlock. MySQL rolls one back, and an
     * outermost transaction runs again. Inside a caller's transaction the deadlock reaches the caller.
     */
    public const ATTEMPTS = 3;

    public function __construct(private Ledgers $ledgers, private Periods $periods) {}

    /**
     * Posts once per idempotency key. A repeated key returns the original transaction, whose
     * `wasRecentlyCreated` is false.
     */
    public function post(Posting $posting): LedgerTransaction
    {
        $ledger = $posting->ledger();
        $this->ledgers->assertKnown($ledger);

        return DB::transaction(function () use ($posting, $ledger): LedgerTransaction {
            $now = CarbonImmutable::now('UTC');
            $period = $this->periods->current($now);
            $this->ledgers->ensureHead($ledger);

            // Locking the head before the accounts serializes writers per ledger, so account locks can't deadlock.
            $head = LedgerHead::query()->lockForUpdate()->findOrFail($ledger);

            $existing = LedgerTransaction::query()->where('idempotency_key', $posting->idempotencyKey())->sharedLock()->first();

            if ($existing !== null) {
                if ($existing->type !== $posting->type() || $existing->ledger !== $ledger) {
                    throw new IdempotencyConflict("Key {$posting->idempotencyKey()} already belongs to a {$existing->ledger} {$existing->type} posting.");
                }

                return $existing;
            }

            $lines = $this->lockAccounts($posting->lines(new Accounts($ledger)));

            $this->check($ledger, $lines);

            $ref = $posting->ref();
            $actor = $posting->actor();
            $transaction = new LedgerTransaction([
                'ledger' => $ledger,
                'seq' => $head->seq + 1,
                'hash_version' => Chain::VERSION,
                'type' => $posting->type(),
                'idempotency_key' => $posting->idempotencyKey(),
                'period_id' => $period->id,
                'ref_type' => $ref?->getMorphClass(),
                'ref_id' => Audit::key($ref),
                'reverses_id' => $posting->reverses()?->id,
                'reason' => $posting->reason(),
                'actor_type' => $actor?->getMorphClass(),
                'actor_id' => Audit::key($actor),
                'prev_hash' => $head->hash,
                'created_at' => $now,
            ]);
            $transaction->hash = Chain::hash($head->hash, $transaction->canonical(array_map(
                fn (Line $line): array => ['account' => $line->account->id, 'amount' => $line->amount, 'overdraws' => $line->overdraws],
                $lines,
            )));
            $transaction->save();

            foreach ($lines as $line) {
                $transaction->entries()->create([
                    'account_id' => $line->account->id,
                    'amount' => $line->amount,
                    'overdraws' => $line->overdraws,
                    'period_id' => $period->id,
                ]);
                $line->account->increment('cached_balance', $line->amount);
            }

            $head->update(['seq' => $transaction->seq, 'hash' => $transaction->hash]);

            return $transaction;
        }, self::ATTEMPTS);
    }

    /**
     * Swaps the posting's account instances for freshly locked rows, so a posting can't pass stale balances.
     *
     * @param  list<Line>  $lines
     * @return list<Line>
     */
    private function lockAccounts(array $lines): array
    {
        $accounts = LedgerAccount::query()
            ->whereIn('id', array_map(fn (Line $line): string => $line->account->id, $lines))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        return array_map(fn (Line $line): Line => new Line(
            $accounts->get($line->account->id) ?? throw new LogicException("Account {$line->account->code} isn't saved."),
            $line->amount,
            $line->overdraws,
        ), $lines);
    }

    /**
     * @param  list<Line>  $lines
     */
    private function check(string $ledger, array $lines): void
    {
        if (count($lines) < 2) {
            throw new UnbalancedPosting('A posting needs at least two lines.');
        }

        $sums = [];
        $deltas = [];

        foreach ($lines as $line) {
            if ($line->amount === 0) {
                throw new UnbalancedPosting('Posting lines must not be zero.');
            }

            if ($line->account->ledger !== $ledger) {
                throw new UnbalancedPosting('A posting touches one ledger only.');
            }

            $sums[$line->account->currency] = ($sums[$line->account->currency] ?? 0) + $line->amount;
            $deltas[$line->account->id] = ($deltas[$line->account->id] ?? 0) + $line->amount;
        }

        foreach ($sums as $sum) {
            if ($sum !== 0) {
                throw new UnbalancedPosting('Posting lines must sum to zero per currency.');
            }
        }

        foreach ($lines as $line) {
            $account = $line->account;

            if (! $account->allows_negative && ! $line->overdraws && $account->cached_balance + $deltas[$account->id] < 0) {
                throw new InsufficientBalance("Account {$account->code} would go negative.");
            }
        }
    }
}
