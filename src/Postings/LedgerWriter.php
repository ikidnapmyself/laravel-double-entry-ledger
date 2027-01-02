<?php

namespace Ikidnapmyself\DoubleEntryLedger\Postings;

use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Audit\Audit;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Chain\Ledgers;
use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Ikidnapmyself\DoubleEntryLedger\Events\TransactionPosted;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\IdempotencyConflict;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\InsufficientBalance;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\UnbalancedPosting;
use Ikidnapmyself\DoubleEntryLedger\Models\ImportedKey;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerHead;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Periods\Periods;
use Illuminate\Contracts\Events\Dispatcher;
use InvalidArgumentException;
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

    public function __construct(private Ledgers $ledgers, private Periods $periods, private Dispatcher $events) {}

    /**
     * Posts once per idempotency key. A repeated key returns the original transaction, whose
     * `wasRecentlyCreated` is false.
     */
    public function post(Posting $posting): LedgerTransaction
    {
        $ledger = $posting->ledger();
        $this->ledgers->assertKnown($ledger);
        $metadata = $posting->metadata();
        Metadata::assertValid($metadata);
        $fingerprint = $posting->fingerprint();

        if ($posting->idempotencyKey() === '' || mb_strlen($posting->idempotencyKey()) > 191 || $posting->type() === '' || mb_strlen($posting->type()) > 64) {
            throw new InvalidArgumentException('A posting needs an idempotency key of 1 to 191 characters and a type of 1 to 64.');
        }

        if ($fingerprint !== null && ($fingerprint === '' || strlen($fingerprint) > 191)) {
            throw new InvalidArgumentException('A fingerprint is 1 to 191 characters long.');
        }

        $connection = LedgerDatabase::connection();

        return $connection->transaction(function () use ($posting, $ledger, $metadata, $fingerprint, $connection): LedgerTransaction {
            // The period comes before the head, so a caller that posts to several ledgers can't deadlock with a
            // writer that opens the next period.
            [$period, $now] = $this->periods->forPosting();
            $this->periods->lockLast($period, $ledger);
            $this->ledgers->ensureHead($ledger);

            // Locking the head before the accounts serializes writers per ledger, so account locks can't deadlock.
            $head = LedgerHead::query()->lockForUpdate()->findOrFail($ledger);
            [$period, $now] = $this->periods->afterLast($head, $period, $now);

            IdempotencyKeys::reserve([$posting->idempotencyKey()]);
            $existing = LedgerTransaction::query()->where('idempotency_key', $posting->idempotencyKey())->sharedLock()->first();

            if ($existing !== null) {
                self::assertSameUse($posting, $existing->ledger, $existing->type, $existing->fingerprint);

                return $existing;
            }

            $imported = ImportedKey::query()->where('idempotency_key', $posting->idempotencyKey())->sharedLock()->first();

            if ($imported !== null) {
                self::assertSameUse($posting, $imported->ledger, $imported->type, $imported->fingerprint);

                // MySQL's plain reads miss an import that committed while this waited.
                return LedgerTransaction::query()->sharedLock()->findOrFail($imported->transaction_id);
            }

            Periods::assertOpen($period);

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
                'metadata' => $metadata === [] ? null : $metadata,
                'fingerprint' => $fingerprint,
                'prev_hash' => $head->hash,
                'created_at' => $now,
            ]);
            $transaction->hash = Chain::hash($head->hash, $transaction->canonical(array_map(
                fn (Line $line): array => ['account' => $line->account->id, 'amount' => $line->amount, 'overdraws' => $line->overdraws, 'identity' => $line->account->identity()],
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
            $connection->afterCommit(fn () => $this->events->dispatch(new TransactionPosted($transaction)));

            return $transaction;
        }, self::ATTEMPTS);
    }

    /**
     * Locks the ledgers a transaction of your own writes to, in name order, before its first write. Everything it
     * writes then goes into one period, even if that ends meanwhile. Without it, a transaction that writes more than
     * once can deadlock with another writer, at the end of a period or through the audit log, which owner
     * replacements, reversals and imports lock as well.
     */
    public function lock(string ...$ledgers): void
    {
        array_map($this->ledgers->assertKnown(...), $ledgers);

        if (LedgerDatabase::connection()->transactionLevel() === 0) {
            throw new LogicException('Lock ledgers inside a database transaction, or the locks end at once.');
        }

        $ledgers = array_unique($ledgers);
        sort($ledgers, SORT_STRING);
        [$period, $now] = $this->periods->forPosting();
        $this->periods->lockLast($period, ...$ledgers);

        foreach ($ledgers as $ledger) {
            $this->ledgers->ensureHead($ledger);
            [$period, $now] = $this->periods->afterLast(LedgerHead::query()->lockForUpdate()->findOrFail($ledger), $period, $now);
        }

        $this->periods->pin($period, $now);
    }

    /**
     * A repeated key must come from the same ledger and type. With a fingerprint, it must match the stored one.
     */
    private static function assertSameUse(Posting $posting, string $ledger, string $type, ?string $fingerprint): void
    {
        $key = $posting->idempotencyKey();

        if ($type !== $posting->type() || $ledger !== $posting->ledger()) {
            throw new IdempotencyConflict("Key {$key} already belongs to a {$ledger} {$type} posting.");
        }

        if ($posting->fingerprint() !== null && $posting->fingerprint() !== $fingerprint) {
            throw new IdempotencyConflict("Key {$key} was used for a posting with another fingerprint.");
        }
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

            if (! $account->allows_negative && ! $line->overdraws && $deltas[$account->id] < 0 && $account->cached_balance + $deltas[$account->id] < 0) {
                throw new InsufficientBalance("Account {$account->code} would go negative.");
            }
        }
    }
}
