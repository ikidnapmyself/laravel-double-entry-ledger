<?php

namespace Ikidnapmyself\DoubleEntryLedger\Reports;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Plain arrays for an admin view of the ledger. Labels and owner names are the app's to add.
 *
 * @phpstan-type AccountRow array{id: string, ledger: string, code: string, owner_key: string, currency: string, balance: int}
 * @phpstan-type EntryRow array{account_id: string, code: string, owner_key: string, currency: string, amount: int}
 * @phpstan-type TransactionRow array{id: string, ledger: string, seq: int, type: string, ref_type: string|null, ref_id: string|null, reason: string|null, reverses: string|null, metadata: array<string, mixed>|null, at: string, entries: list<EntryRow>}
 * @phpstan-type PeriodRow array{id: string, starts_on: string, ends_on: string|null, cadence: string, status: string, closed_at: string|null, anchored_at: string|null}
 * @phpstan-type ActivityDay array{date: string, ledger: string, currency: string, volume: int}
 * @phpstan-type AuditRow array{seq: int, action: string, actor_type: string|null, actor_id: string|null, subject_type: string|null, subject_id: string|null, reason: string|null, at: string}
 */
final class LedgerOverview
{
    public const PER_PAGE = 25;

    /**
     * @return list<AccountRow>
     */
    public function systemAccounts(?string $ledger = null): array
    {
        return array_values(LedgerAccount::query()
            ->where('owner_key', LedgerAccount::SYSTEM)
            ->when($ledger !== null, fn ($query) => $query->where('ledger', $ledger))
            ->orderBy('ledger')
            ->orderBy('code')
            ->orderBy('currency')
            ->get()
            ->map(fn (LedgerAccount $account): array => $this->accountRow($account))
            ->all());
    }

    /**
     * Accounts with one code, lowest balance first, such as every customer wallet. Name the ledger if ledgers that
     * share the code count in different units.
     *
     * @return list<AccountRow>
     */
    public function lowest(string $code, int $limit = 25, ?string $ledger = null): array
    {
        return array_values(LedgerAccount::query()
            ->where('code', $code)
            ->when($ledger !== null, fn ($query) => $query->where('ledger', $ledger))
            ->orderBy('cached_balance')
            ->orderBy('owner_key')
            ->limit($limit)
            ->get()
            ->map(fn (LedgerAccount $account): array => $this->accountRow($account))
            ->all());
    }

    /**
     * Totals are per ledger and then currency, because ledgers can count one currency in different units.
     *
     * @return array{count: int, totals: array<string, array<string, int>>, negative: int}
     */
    public function totals(string $code): array
    {
        $accounts = LedgerAccount::query()->where('code', $code)->toBase();
        $sums = (clone $accounts)
            ->groupBy('ledger', 'currency')
            ->orderBy('ledger')
            ->orderBy('currency')
            ->selectRaw('ledger, currency, sum(cached_balance) as total')
            ->get();
        $totals = [];

        foreach ($sums as $sum) {
            $totals[(string) $sum->ledger][(string) $sum->currency] = (int) $sum->total;
        }

        return [
            'count' => (clone $accounts)->count(),
            'totals' => $totals,
            'negative' => (clone $accounts)->where('cached_balance', '<', 0)->count(),
        ];
    }

    /**
     * @return LengthAwarePaginator<int, TransactionRow>
     */
    public function transactions(?int $page = null, ?string $type = null, ?string $ledger = null): LengthAwarePaginator
    {
        $found = LedgerTransaction::query()
            ->when($type !== null, fn ($query) => $query->where('type', $type))
            ->when($ledger !== null, fn ($query) => $query->where('ledger', $ledger))
            ->with('entries.account')
            ->orderByDesc('created_at')
            ->orderByDesc('seq')
            ->paginate(self::PER_PAGE, page: $page);

        $rows = $found->getCollection()->map(fn (LedgerTransaction $transaction): array => [
            'id' => $transaction->id,
            'ledger' => $transaction->ledger,
            'seq' => $transaction->seq,
            'type' => $transaction->type,
            'ref_type' => $transaction->ref_type,
            'ref_id' => $transaction->ref_id,
            'reason' => $transaction->reason,
            'reverses' => $transaction->reverses_id,
            'metadata' => $transaction->metadata,
            'at' => $transaction->created_at->toIso8601String(),
            'entries' => array_values($transaction->entries
                ->sortBy(fn (LedgerEntry $entry): int => $entry->amount)
                ->map(fn (LedgerEntry $entry): array => [
                    'account_id' => $entry->account_id,
                    'code' => $entry->account->code,
                    'owner_key' => $entry->account->owner_key,
                    'currency' => $entry->account->currency,
                    'amount' => $entry->amount,
                ])
                ->all()),
        ])->all();

        return new LengthAwarePaginator(array_values($rows), $found->total(), self::PER_PAGE, $found->currentPage());
    }

    /**
     * Postings in a span and the value they moved per ledger and currency, which is the sum of their credits.
     *
     * @return array{postings: int, volume: array<string, array<string, int>>, daily: list<ActivityDay>}
     */
    public function activity(CarbonImmutable $from, CarbonImmutable $to): array
    {
        // Query bindings drop microseconds, so an inclusive end would miss the last second.
        $start = $from->startOfDay();
        $end = $to->addDay()->startOfDay();
        // Some SQLite versions round the last half millisecond of a day up to the next one in DATE().
        $day = LedgerDatabase::connection()->getDriverName() === 'sqlite' ? 'SUBSTR(t.created_at, 1, 10)' : 'DATE(t.created_at)';
        $daily = array_values(LedgerEntry::query()
            ->from((new LedgerEntry)->getTable().' as e')
            ->join((new LedgerTransaction)->getTable().' as t', 't.id', '=', 'e.transaction_id')
            ->join((new LedgerAccount)->getTable().' as a', 'a.id', '=', 'e.account_id')
            ->where('t.created_at', '>=', $start)
            ->where('t.created_at', '<', $end)
            ->where('e.amount', '>', 0)
            ->toBase()
            ->selectRaw("{$day} as day, t.ledger as ledger, a.currency as currency, SUM(e.amount) as volume")
            ->groupBy('day', 't.ledger', 'a.currency')
            ->orderBy('day')
            ->orderBy('t.ledger')
            ->orderBy('a.currency')
            ->get()
            ->map(fn (object $row): array => ['date' => substr((string) $row->day, 0, 10), 'ledger' => (string) $row->ledger, 'currency' => (string) $row->currency, 'volume' => (int) $row->volume])
            ->all());

        $volume = [];

        foreach ($daily as $day) {
            $volume[$day['ledger']][$day['currency']] = ($volume[$day['ledger']][$day['currency']] ?? 0) + $day['volume'];
        }

        return [
            'postings' => LedgerTransaction::query()->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(),
            'volume' => $volume,
            'daily' => $daily,
        ];
    }

    /**
     * @return list<PeriodRow>
     */
    public function periods(int $limit = 12): array
    {
        return array_values(AccountingPeriod::query()->orderByDesc('starts_on')->limit($limit)->get()
            ->map(fn (AccountingPeriod $period): array => [
                'id' => $period->id,
                'starts_on' => $period->starts_on->toDateString(),
                'ends_on' => $period->ends_on?->toDateString(),
                'cadence' => $period->cadence->value,
                'status' => $period->status->value,
                'closed_at' => $period->closed_at?->toIso8601String(),
                'anchored_at' => $period->anchored_at?->toIso8601String(),
            ])
            ->all());
    }

    /**
     * @return list<AuditRow>
     */
    public function audit(int $limit = 25): array
    {
        return array_values(AuditEntry::query()->orderByDesc('seq')->limit($limit)->get()
            ->map(fn (AuditEntry $entry): array => [
                'seq' => $entry->seq,
                'action' => $entry->action,
                'actor_type' => $entry->actor_type,
                'actor_id' => $entry->actor_id,
                'subject_type' => $entry->subject_type,
                'subject_id' => $entry->subject_id,
                'reason' => $entry->reason,
                'at' => $entry->created_at->toIso8601String(),
            ])
            ->all());
    }

    /**
     * @return list<string>
     */
    public function transactionTypes(): array
    {
        return array_values(LedgerTransaction::query()->distinct()->orderBy('type')->pluck('type')->all());
    }

    /**
     * @return AccountRow
     */
    private function accountRow(LedgerAccount $account): array
    {
        return [
            'id' => $account->id,
            'ledger' => $account->ledger,
            'code' => $account->code,
            'owner_key' => $account->owner_key,
            'currency' => $account->currency,
            'balance' => $account->cached_balance,
        ];
    }
}
