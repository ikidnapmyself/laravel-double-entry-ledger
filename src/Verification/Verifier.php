<?php

namespace Ikidnapmyself\DoubleEntryLedger\Verification;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Audit\Audit;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Chain\Ledgers;
use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Ikidnapmyself\DoubleEntryLedger\Events\LedgerVerified;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\BalanceCheckpoint;
use Ikidnapmyself\DoubleEntryLedger\Models\ImportedKey;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerHead;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodClose;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodStatus;
use Ikidnapmyself\DoubleEntryLedger\Postings\Import;
use Ikidnapmyself\DoubleEntryLedger\Signing\SignedHead;
use Ikidnapmyself\DoubleEntryLedger\Signing\Signer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Recomputes every chain from its genesis and checks the ledger's rules.
 *
 * It works from the database alone, so a consistent rewrite of a chain and its head is only caught by someone
 * holding a published head: a signed period head, or one anchored outside the database.
 */
final class Verifier
{
    public function __construct(private Audit $audit, private Ledgers $ledgers, private Signer $signer, private Dispatcher $events) {}

    /**
     * Checks everything from the first entry.
     *
     * @return list<string>
     */
    public function verify(): array
    {
        return $this->run(false);
    }

    /**
     * Starts each chain at the heads of the last closed period, whose signature is checked, and each balance at
     * that period's checkpoints. History before it isn't recomputed, except the audit chain from the first owner
     * replacement on. Without a closed period it's the full verify.
     *
     * @return list<string>
     */
    public function verifySinceLastClose(): array
    {
        return $this->run(true);
    }

    /**
     * @return list<string>
     */
    private function run(bool $sinceLastClose): array
    {
        $connection = LedgerDatabase::connection();

        // One snapshot, so postings that land mid-run can't show up as failures. MySQL takes the level for the
        // next transaction, PostgreSQL only as the first statement of an outermost one. Inside a caller's
        // transaction, the caller's isolation level applies.
        $outermost = $connection->transactionLevel() === 0;
        $driver = $connection->getDriverName();

        if ($outermost && in_array($driver, ['mysql', 'mariadb'], true)) {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        $failures = $connection->transaction(function () use ($connection, $outermost, $driver, $sinceLastClose): array {
            if ($outermost && $driver === 'pgsql') {
                $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            $since = $sinceLastClose
                ? AccountingPeriod::query()->where('status', PeriodStatus::Closed)->orderByDesc('starts_on')->first()
                : null;

            $periods = AccountingPeriod::query()->orderBy('starts_on')->get();
            $closeRecords = $this->closeRecords();
            $closedHeads = $this->closedHeads($periods, $closeRecords);
            $replacements = OwnerReplacements::load();

            return [
                ...$this->periods($periods),
                ...$this->ledgerChains($since, $periods, $closedHeads, $replacements),
                ...$this->auditChain($since, $closedHeads, $replacements->firstSeq),
                ...$replacements->failures(),
                ...$this->balances($since),
                ...$this->overdrafts($since),
                ...$this->closedPeriods($periods, $closeRecords),
                ...$this->checkpoints($since),
                ...$this->importedKeys(),
            ];
        });

        if ($failures !== []) {
            $reported = array_slice($failures, 0, 100);
            Log::critical('Ledger verification failed.', ['failures' => $reported]);
            // A broken audit chain can refuse this record, and the failures still have to reach the caller.
            rescue(fn (): AuditEntry => $this->audit->record('ledger.verification_failed', payload: ['failures' => $reported]), report: false);
        }

        // The result has to reach the caller, such as a period close, even when a listener throws.
        rescue(fn () => $this->events->dispatch(new LedgerVerified($failures, $sinceLastClose)));

        return $failures;
    }

    /**
     * Periods follow one another without gaps or overlap, and only the last may be open-ended.
     *
     * @param  Collection<int, AccountingPeriod>  $periods
     * @return list<string>
     */
    private function periods(Collection $periods): array
    {
        $failures = [];
        $previous = null;

        foreach ($periods as $period) {
            if ($period->ends_on !== null && $period->ends_on->lt($period->starts_on)) {
                $failures[] = "{$period->label()}: ends before it starts.";
            }

            if ($previous !== null) {
                if ($previous->ends_on === null) {
                    $failures[] = "{$previous->label()}: has no end but isn't the last period.";
                } elseif (! $previous->ends_on->addDay()->equalTo($period->starts_on)) {
                    $failures[] = "{$period->label()}: doesn't start the day after the period before it ends.";
                }
            }

            $previous = $period;
        }

        return $failures;
    }

    /**
     * @param  Collection<int, AccountingPeriod>  $periods
     * @param  array<string, list<array<mixed>>>  $closedHeads
     * @return list<string>
     */
    private function ledgerChains(?AccountingPeriod $since, Collection $periods, array $closedHeads, OwnerReplacements $replacements): array
    {
        $failures = [];
        $periodStarts = $periods->mapWithKeys(fn (AccountingPeriod $period): array => [$period->id => $period->starts_on->toDateString()]);

        foreach ($this->chains() as $name) {
            $oldVersionsEnd = $this->oldVersionsEnd($name);
            $head = LedgerHead::query()->find($name);
            $publishedHeads = $this->publishedHeads($name, $closedHeads);
            $lastSeqs = $this->lastSeqs($name, $periods, $closedHeads);
            [$startSeq, $previous] = $this->start($name, $since);
            $expectedSeq = $startSeq + 1;
            $previousStartsOn = '';

            if ($startSeq > 0) {
                $trusted = LedgerTransaction::query()->where('ledger', $name)->where('seq', $startSeq)->first();

                if ($trusted === null || ! hash_equals($previous, $trusted->hash)) {
                    $failures[] = "{$name} seq {$startSeq}: differs from the head of the last closed period.";
                }

                $previousStartsOn = (string) ($periodStarts[$trusted->period_id ?? ''] ?? '');
            }

            $transactions = LedgerTransaction::query()
                ->where('ledger', $name)
                ->where('seq', '>', $startSeq)
                ->with('entries.account')
                ->lazyById(500, 'seq');

            foreach ($transactions as $transaction) {
                if ($transaction->seq !== $expectedSeq) {
                    $failures[] = "{$name}: expected seq {$expectedSeq}, found {$transaction->seq}.";
                    $expectedSeq = $transaction->seq;
                }

                if ($transaction->prev_hash !== $previous) {
                    $failures[] = "{$name} seq {$transaction->seq}: previous hash does not match.";
                }

                if (! $transaction->knowsHashVersion()) {
                    $failures[] = "{$name} seq {$transaction->seq}: unknown hash version {$transaction->hash_version}.";
                } elseif (! hash_equals($transaction->hash, Chain::hash($transaction->prev_hash, $transaction->canonical($transaction->canonicalEntries($this->identitiesAt($transaction, $replacements)))))) {
                    $failures[] = "{$name} seq {$transaction->seq}: hash does not match its contents.";
                }

                if ($transaction->hash_version === 1 && $oldVersionsEnd !== null && $transaction->seq >= $oldVersionsEnd) {
                    $failures[] = "{$name} seq {$transaction->seq}: hashed with version 1 after the ledger moved to version 2.";
                }

                array_push($failures, ...$this->transactionRules($transaction));

                $startsOn = (string) ($periodStarts[$transaction->period_id] ?? '');

                if ($startsOn < $previousStartsOn) {
                    $failures[] = "{$name} seq {$transaction->seq}: dated in an earlier period than the transaction before it.";
                }

                if ($transaction->seq > ($lastSeqs[$transaction->period_id] ?? PHP_INT_MAX)) {
                    $failures[] = "{$name} seq {$transaction->seq}: written into a closed period after its head.";
                }

                if (array_diff($publishedHeads[$transaction->seq] ?? [], [$transaction->hash]) !== []) {
                    $failures[] = "{$name} seq {$transaction->seq}: differs from a published period head.";
                }

                $previous = $transaction->hash;
                $previousStartsOn = $startsOn;
                $expectedSeq++;
            }

            $lastSeq = $expectedSeq - 1;
            array_push($failures, ...$this->publishedHeadFailures($name, $publishedHeads, $lastSeq));

            if ($head === null) {
                if ($lastSeq > 0) {
                    $failures[] = "{$name}: head missing.";
                }
            } elseif ($head->seq !== $lastSeq || $head->hash !== $previous) {
                $failures[] = "{$name}: head does not match the chain.";
            }
        }

        return $failures;
    }

    /**
     * The first seq that can't be a version 1 posting, which doesn't hash who owns the accounts: the first one made
     * more than a day after the ledger's first version 2 posting. Servers and queue workers of a deploy don't all
     * restart at once. It goes by seq, so a backdated posting can't get back into that day.
     */
    private function oldVersionsEnd(string $ledger): ?int
    {
        $first = LedgerTransaction::query()->where('ledger', $ledger)->where('hash_version', '>', 1)->orderBy('seq')->first();

        return $first === null ? null : LedgerTransaction::query()
            ->where('ledger', $ledger)
            ->where('seq', '>', $first->seq)
            ->where('created_at', '>', $first->created_at->addDay()->utc()->format('Y-m-d H:i:s.u'))
            ->orderBy('seq')
            ->first()
            ?->seq;
    }

    /**
     * The identities its accounts had when a transaction was posted, for the accounts whose owner was replaced later.
     *
     * @return array<string, string> account id => identity
     */
    private function identitiesAt(LedgerTransaction $transaction, OwnerReplacements $replacements): array
    {
        $identities = [];

        foreach ($transaction->entries as $entry) {
            $identity = $replacements->identityAt($entry->account_id, $transaction->seq);

            if ($identity !== null) {
                $identities[$entry->account_id] = $identity;
            }
        }

        return $identities;
    }

    /**
     * @return list<string>
     */
    private function transactionRules(LedgerTransaction $transaction): array
    {
        $failures = [];
        $label = "{$transaction->ledger} seq {$transaction->seq}";
        $sums = [];

        if ($transaction->entries->count() < 2) {
            $failures[] = "{$label}: fewer than two entries.";
        }

        foreach ($transaction->entries as $entry) {
            if ($entry->account->ledger !== $transaction->ledger) {
                $failures[] = "{$label}: entry on another ledger.";
            }

            if ($entry->period_id !== $transaction->period_id) {
                $failures[] = "{$label}: entry dated in another period.";
            }

            $sums[$entry->account->currency] = ($sums[$entry->account->currency] ?? 0) + $entry->amount;
        }

        foreach ($sums as $currency => $sum) {
            if ($sum !== 0) {
                $failures[] = "{$label}: {$currency} entries do not sum to zero.";
            }
        }

        return $failures;
    }

    /**
     * Postings after the last close rely on every owner replacement before it. So the check starts at the first
     * replacement if that came earlier, and the chain from there to the closed head vouches for them all.
     *
     * @param  array<string, list<array<mixed>>>  $closedHeads
     * @return list<string>
     */
    private function auditChain(?AccountingPeriod $since, array $closedHeads, ?int $firstReplacement): array
    {
        $failures = [];
        $head = LedgerHead::query()->find(Chain::AUDIT);
        $publishedHeads = $this->publishedHeads(Chain::AUDIT, $closedHeads);
        [$startSeq, $previous] = $this->start(Chain::AUDIT, $since);
        $expectedSeq = $startSeq + 1;

        if ($startSeq > 0) {
            $trusted = AuditEntry::query()->where('seq', $startSeq)->first();

            if ($trusted === null || ! hash_equals($previous, $trusted->hash)) {
                $failures[] = "audit seq {$startSeq}: differs from the head of the last closed period.";
            }

            if ($firstReplacement !== null && $firstReplacement <= $startSeq) {
                $expectedSeq = $firstReplacement;
                $startSeq = $firstReplacement - 1;
                $previous = (string) AuditEntry::query()->where('seq', $firstReplacement)->value('prev_hash');
            }
        }

        foreach (AuditEntry::query()->where('seq', '>', $startSeq)->lazyById(500, 'seq') as $entry) {
            if ($entry->seq !== $expectedSeq) {
                $failures[] = "audit: expected seq {$expectedSeq}, found {$entry->seq}.";
                $expectedSeq = $entry->seq;
            }

            if (! $entry->knowsHashVersion()) {
                $failures[] = "audit seq {$entry->seq}: unknown hash version {$entry->hash_version}.";
            } elseif ($entry->prev_hash !== $previous || ! hash_equals($entry->hash, Chain::hash($entry->prev_hash, $entry->canonical()))) {
                $failures[] = "audit seq {$entry->seq}: hash does not match its contents.";
            }

            if (array_diff($publishedHeads[$entry->seq] ?? [], [$entry->hash]) !== []) {
                $failures[] = "audit seq {$entry->seq}: differs from a published period head.";
            }

            $previous = $entry->hash;
            $expectedSeq++;
        }

        $lastSeq = $expectedSeq - 1;
        array_push($failures, ...$this->publishedHeadFailures(Chain::AUDIT, $publishedHeads, $lastSeq));

        if ($head === null) {
            if ($lastSeq > 0) {
                $failures[] = 'audit: head missing.';
            }
        } elseif ($head->seq !== $lastSeq || $head->hash !== $previous) {
            $failures[] = 'audit: head does not match the chain.';
        }

        return $failures;
    }

    /**
     * Where a chain's check starts: its genesis, or the head the last closed period stored for it.
     *
     * @return array{int, string}
     */
    private function start(string $chain, ?AccountingPeriod $since): array
    {
        /** @var array<mixed> $heads what the database holds, which an edit can change */
        $heads = (array) ($since->heads ?? []);
        $head = $heads[$chain] ?? null;

        // Without a usable seq, or with none yet, the chain is checked from its genesis.
        if (! is_array($head) || ! is_int($head['seq'] ?? null) || $head['seq'] === 0) {
            return [0, $this->ledgers->genesis($chain)];
        }

        return [$head['seq'], self::hashOf($head)];
    }

    /**
     * Cached balances match the entries, and each ledger sums to zero in every currency. Since a closed period,
     * an account's entries are its checkpoint plus the entries after it.
     *
     * @return list<string>
     */
    private function balances(?AccountingPeriod $since): array
    {
        $failures = [];
        $totals = $this->entryTotals($since === null ? null : $since->starts_on->toDateString());

        if ($since !== null) {
            foreach (BalanceCheckpoint::query()->where('period_id', $since->id)->pluck('balance', 'account_id') as $account => $balance) {
                $totals[$account] = ($totals[$account] ?? 0) + (int) $balance;
            }
        }

        $sums = [];

        foreach (LedgerAccount::query()->lazyById() as $account) {
            $name = "{$account->code}/{$account->owner_key}/{$account->currency}";
            $total = $totals[$account->id] ?? 0;

            if ($total !== $account->cached_balance) {
                $failures[] = "Account {$name}: cached {$account->cached_balance}, entries {$total}.";
            }

            $sums[$account->ledger][$account->currency] = ($sums[$account->ledger][$account->currency] ?? 0) + $total;
        }

        foreach ($sums as $ledger => $currencies) {
            foreach ($currencies as $currency => $sum) {
                if ($sum !== 0) {
                    $failures[] = "Ledger {$ledger} sums to {$sum} {$currency}, not zero.";
                }
            }
        }

        return $failures;
    }

    /**
     * Replays each ledger in seq order. A transaction may take an account below 0, or further below, only if the
     * account allows it or every line on it overdraws. Raising a negative balance is always allowed.
     * Since a closed period, an account starts at its checkpoint.
     *
     * @return list<string>
     */
    private function overdrafts(?AccountingPeriod $since): array
    {
        $entries = (new LedgerEntry)->getTable();
        $transactions = (new LedgerTransaction)->getTable();
        $after = $since?->starts_on->toDateString();
        $allowsNegative = LedgerAccount::query()->pluck('allows_negative', 'id')->map(fn (mixed $allows): bool => (bool) $allows);
        $balances = $since === null ? [] : BalanceCheckpoint::query()->where('period_id', $since->id)->pluck('balance', 'account_id')->map(fn (mixed $balance): int => (int) $balance)->all();
        $failures = [];

        $rows = LedgerEntry::query()
            ->toBase()
            ->join($transactions, "{$transactions}.id", '=', "{$entries}.transaction_id")
            ->when($after !== null, fn ($query) => $query->whereIn("{$entries}.period_id", AccountingPeriod::query()->where('starts_on', '>', $after)->select('id')))
            ->orderBy("{$transactions}.ledger")
            ->orderBy("{$transactions}.seq")
            ->select("{$entries}.account_id", "{$entries}.amount", "{$entries}.overdraws", "{$transactions}.ledger", "{$transactions}.seq")
            ->cursor();

        $current = null;
        $deltas = [];
        $plain = [];

        foreach ($rows as $row) {
            $key = "{$row->ledger} seq {$row->seq}";

            if ($current !== null && $key !== $current) {
                $this->settle($current, $deltas, $plain, $allowsNegative->all(), $balances, $failures);
                $deltas = [];
                $plain = [];
            }

            $current = $key;
            $deltas[$row->account_id] = ($deltas[$row->account_id] ?? 0) + (int) $row->amount;

            if (! (bool) $row->overdraws) {
                $plain[$row->account_id] = true;
            }
        }

        if ($current !== null) {
            $this->settle($current, $deltas, $plain, $allowsNegative->all(), $balances, $failures);
        }

        return $failures;
    }

    /**
     * @param  array<string, int>  $deltas
     * @param  array<string, true>  $plain
     * @param  array<string, bool>  $allowsNegative
     * @param  array<string, int>  $balances
     * @param  list<string>  $failures
     */
    private function settle(string $transaction, array $deltas, array $plain, array $allowsNegative, array &$balances, array &$failures): void
    {
        foreach ($deltas as $account => $delta) {
            $balance = $balances[$account] = ($balances[$account] ?? 0) + $delta;

            if ($delta < 0 && $balance < 0 && isset($plain[$account]) && ! ($allowsNegative[$account] ?? false)) {
                $failures[] = "{$transaction}: takes account {$this->accountName((string) $account)} to {$balance} without an overdraw.";
            }
        }
    }

    private function accountName(string $id): string
    {
        $account = LedgerAccount::query()->find($id);

        return $account === null ? $id : "{$account->code}/{$account->owner_key}/{$account->currency}";
    }

    /**
     * @return array<string, int> account id => sum of its entries in periods that start after the date, or in all
     */
    private function entryTotals(?string $after): array
    {
        return LedgerEntry::query()
            ->when($after !== null, fn ($query) => $query->whereIn('period_id', AccountingPeriod::query()->where('starts_on', '>', $after)->select('id')))
            ->toBase()
            ->selectRaw('account_id, sum(amount) as total')
            ->groupBy('account_id')
            ->pluck('total', 'account_id')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();
    }

    /**
     * Every closed period has a close time, a head of the audit log and of each ledger posted to by then, one close
     * record with the same heads, signature and key, and a signature that holds under a trusted key if it must be
     * signed. Nothing was written into it after it closed, and a period with a close record is still closed.
     *
     * @param  Collection<int, AccountingPeriod>  $periods
     * @param  Collection<string, Collection<int, AuditEntry>>  $closeRecords
     * @return list<string>
     */
    private function closedPeriods(Collection $periods, Collection $closeRecords): array
    {
        $failures = [];

        foreach ($closeRecords->keys()->diff($periods->pluck('id')) as $id) {
            $failures[] = "The close record of period {$id} has no period.";
        }

        $firstPosted = LedgerTransaction::query()->where('seq', 1)->with('period')->get()
            ->mapWithKeys(fn (LedgerTransaction $first): array => [$first->ledger => $first->period->starts_on]);

        foreach ($periods as $period) {
            $label = $period->label();
            $records = $closeRecords->get($period->id, collect());
            $record = $records->last();

            if ($records->count() > 1) {
                $failures[] = "{$label}: has {$records->count()} close records.";
            }

            if ($period->status !== PeriodStatus::Closed) {
                if ($record !== null) {
                    $failures[] = "{$label}: has a close record but is open.";
                }

                continue;
            }

            if ($period->closed_at === null) {
                $failures[] = "{$label}: closed without a close time.";
            }

            foreach ((array) ($period->heads ?? []) as $chain => $head) {
                if (! self::isHead($head)) {
                    $failures[] = "{$label}: its head of {$chain} isn't valid.";
                }
            }

            $expected = $firstPosted->filter(fn (CarbonImmutable $startsOn): bool => $startsOn->lte($period->starts_on))->keys()->push(Chain::AUDIT);

            foreach ($expected->diff(array_keys((array) ($period->heads ?? []))) as $chain) {
                $failures[] = "{$label}: has no head of {$chain}.";
            }

            if ($record === null) {
                $failures[] = "{$label}: no close record.";
            } else {
                if (Chain::sortKeys((array) ($period->heads ?? [])) !== Chain::sortKeys((array) ($record->payload['heads'] ?? []))) {
                    $failures[] = "{$label}: heads differ from its close record.";
                }

                if ($period->signature !== ($record->payload['signature'] ?? null)) {
                    $failures[] = "{$label}: signature differs from its close record.";
                }

                if ($period->signing_key_id !== ($record->payload['key_id'] ?? null)) {
                    $failures[] = "{$label}: signing key differs from its close record.";
                }
            }

            if ($period->signature !== null) {
                if ($period->signing_key_id === null) {
                    $failures[] = "{$label}: signed, but no key ID is stored.";
                } elseif ($this->signer->publicKeyFor($period->signing_key_id) === null) {
                    $failures[] = "{$label}: signed with key {$period->signing_key_id}, which isn't a trusted public key.";
                } elseif (! $this->signer->verify(SignedHead::of($period, null)->message(), $period->signature, $period->signing_key_id)) {
                    $failures[] = "{$label}: signature does not match its heads.";
                }
            } elseif ($this->signer->requiredFor($period->ends_on)) {
                $failures[] = "{$label}: not signed. If it closed before you had a key, set ledger.signing.required_from to the first period that was signed.";
            }
        }

        $transactions = (new LedgerTransaction)->getTable();
        $periods = (new AccountingPeriod)->getTable();
        $late = LedgerTransaction::query()
            ->join($periods, "{$periods}.id", '=', "{$transactions}.period_id")
            ->where("{$periods}.status", PeriodStatus::Closed)
            ->whereColumn("{$transactions}.created_at", '>', "{$periods}.closed_at")
            ->count();

        if ($late > 0) {
            $failures[] = "{$late} transactions were written into a period after it closed.";
        }

        return $failures;
    }

    /**
     * Each closed period's checkpoints equal the entries up to and including it. Since a closed period, only
     * the periods after it.
     *
     * @return list<string>
     */
    private function checkpoints(?AccountingPeriod $since): array
    {
        $failures = [];
        $periods = AccountingPeriod::query()
            ->where('status', PeriodStatus::Closed)
            ->when($since !== null, fn ($query) => $query->where('starts_on', '>', $since?->starts_on->toDateString()))
            ->orderBy('starts_on')
            ->get();

        foreach ($periods as $period) {
            $label = $period->label();
            $totals = LedgerEntry::query()
                ->whereIn('period_id', AccountingPeriod::query()->where('starts_on', '<=', $period->starts_on->toDateString())->select('id'))
                ->toBase()
                ->selectRaw('account_id, sum(amount) as total')
                ->groupBy('account_id')
                ->pluck('total', 'account_id');
            $checkpoints = BalanceCheckpoint::query()->where('period_id', $period->id)->pluck('balance', 'account_id');

            foreach ($totals->keys()->merge($checkpoints->keys())->unique()->chunk(1000) as $ids) {
                foreach (LedgerAccount::query()->whereIn('id', $ids->all())->get() as $account) {
                    $name = "{$account->code}/{$account->owner_key}/{$account->currency}";
                    $total = (int) ($totals[$account->id] ?? 0);

                    if (! $checkpoints->has($account->id)) {
                        $failures[] = "{$label}: missing checkpoint for account {$name}.";
                    } elseif ((int) $checkpoints[$account->id] !== $total) {
                        $failures[] = "{$label}: checkpoint for account {$name} is {$checkpoints[$account->id]}, entries {$total}.";
                    }
                }
            }
        }

        return $failures;
    }

    /**
     * Imported idempotency keys hang off an import, on its ledger, and match the digest its hashed metadata holds.
     *
     * @return list<string>
     */
    private function importedKeys(): array
    {
        $failures = [];
        $keys = ImportedKey::query()->orderBy('idempotency_key')->get()->groupBy('transaction_id');
        $imports = LedgerTransaction::query()->where('type', Import::TYPE)->get()->keyBy('id');

        foreach ($keys as $transactionId => $rows) {
            $import = $imports->get($transactionId);

            if ($import === null) {
                $failures[] = "Imported keys point at transaction {$transactionId}, which isn't an import.";

                continue;
            }

            if ($rows->contains(fn (ImportedKey $key): bool => $key->ledger !== $import->ledger)) {
                $failures[] = "{$import->ledger} seq {$import->seq}: imported keys on another ledger.";
            }
        }

        foreach ($imports as $import) {
            $rows = $keys->get($import->id, collect());
            $claimed = $import->metadata['imported_keys'] ?? ['count' => 0, 'sha256' => Import::digest([])];
            $actual = Import::digest(array_values($rows->map(fn (ImportedKey $key): array => [
                'key' => $key->idempotency_key,
                'type' => $key->type,
                'fingerprint' => $key->fingerprint,
            ])->all()));

            if (! is_array($claimed) || ($claimed['count'] ?? null) !== $rows->count() || ($claimed['sha256'] ?? null) !== $actual) {
                $failures[] = "{$import->ledger} seq {$import->seq}: imported keys differ from the import.";
            }
        }

        return $failures;
    }

    /**
     * @return list<string>
     */
    private function chains(): array
    {
        $chains = array_unique([...$this->ledgers->names(), ...LedgerTransaction::query()->distinct()->pluck('ledger')->all()]);
        sort($chains, SORT_STRING);

        return $chains;
    }

    /**
     * @return Collection<string, Collection<int, AuditEntry>> period id => its close records, oldest first
     */
    private function closeRecords(): Collection
    {
        return AuditEntry::query()->where('action', PeriodClose::ACTION)->orderBy('seq')->get()->toBase()
            ->groupBy(fn (AuditEntry $record): string => (string) $record->subject_id);
    }

    /**
     * The heads each closed period published, from its row and from its close records, so editing one of them
     * doesn't move a head.
     *
     * @param  Collection<int, AccountingPeriod>  $periods
     * @param  Collection<string, Collection<int, AuditEntry>>  $closeRecords
     * @return array<string, list<array<mixed>>> period id => heads by chain
     */
    private function closedHeads(Collection $periods, Collection $closeRecords): array
    {
        $heads = [];

        foreach ($periods->where('status', PeriodStatus::Closed) as $period) {
            $heads[$period->id][] = (array) ($period->heads ?? []);
        }

        foreach ($closeRecords as $id => $records) {
            foreach ($records as $record) {
                $heads[$id][] = (array) ($record->payload['heads'] ?? []);
            }
        }

        return $heads;
    }

    /**
     * The last seq a period's transactions may have: its own head once it closed, or the head of a later period
     * that closed.
     *
     * @param  Collection<int, AccountingPeriod>  $periods
     * @param  array<string, list<array<mixed>>>  $closedHeads
     * @return array<string, int> period id => seq
     */
    private function lastSeqs(string $chain, Collection $periods, array $closedHeads): array
    {
        $limit = null;
        $limits = [];

        foreach ($periods->reverse() as $period) {
            foreach ($closedHeads[$period->id] ?? [] as $heads) {
                $limit = min($limit ?? PHP_INT_MAX, (int) ($heads[$chain]['seq'] ?? 0));
            }

            if ($limit !== null) {
                $limits[$period->id] = $limit;
            }
        }

        return $limits;
    }

    /**
     * @param  array<string, list<array<mixed>>>  $closedHeads
     * @return array<int, list<string>> seq => every distinct hash published for it
     */
    private function publishedHeads(string $chain, array $closedHeads): array
    {
        $published = [];

        foreach ($closedHeads as $closes) {
            foreach ($closes as $heads) {
                if (array_key_exists($chain, $heads)) {
                    $published[(int) ($heads[$chain]['seq'] ?? 0)][] = self::hashOf((array) $heads[$chain]);
                }
            }
        }

        return array_map(fn (array $hashes): array => array_values(array_unique($hashes)), $published);
    }

    /**
     * @param  array<int, list<string>>  $publishedHeads
     * @return list<string>
     */
    private function publishedHeadFailures(string $chain, array $publishedHeads, int $lastSeq): array
    {
        $failures = [];

        foreach ($publishedHeads as $seq => $hashes) {
            if ($seq === 0) {
                // The default too, because a genesis can be set while the ledger is still empty.
                if (array_diff($hashes, [$this->ledgers->genesis($chain), Chain::GENESIS]) !== []) {
                    $failures[] = "{$chain}: a published head at seq 0 isn't the ledger's genesis.";
                }

                continue;
            }

            if (count($hashes) > 1) {
                $failures[] = "{$chain}: published heads disagree at seq {$seq}.";
            }

            if ($seq > $lastSeq) {
                $failures[] = "{$chain}: chain ends before published head seq {$seq}.";
            }
        }

        return $failures;
    }

    private static function isHead(mixed $head): bool
    {
        return is_array($head)
            && is_int($head['seq'] ?? null) && $head['seq'] >= 0
            && is_string($head['hash'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $head['hash']) === 1;
    }

    /**
     * A head edited in the database can hold anything. What isn't a hash matches none, and is reported as such.
     *
     * @param  array<mixed>  $head
     */
    private static function hashOf(array $head): string
    {
        $hash = $head['hash'] ?? null;

        return is_string($hash) ? $hash : '';
    }
}
