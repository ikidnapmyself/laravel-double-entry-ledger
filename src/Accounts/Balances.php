<?php

namespace Ikidnapmyself\DoubleEntryLedger\Accounts;

use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;

/**
 * Reads an account by ledger, code, currency and owner, without creating it. A null owner is a system account.
 */
final class Balances
{
    public function account(string $ledger, string $code, string $currency, ?Model $owner = null): ?LedgerAccount
    {
        Accounts::assertCurrency($currency);

        return LedgerAccount::query()
            ->where('ledger', $ledger)
            ->where('code', $code)
            ->where('owner_key', $owner === null ? LedgerAccount::SYSTEM : Accounts::ownerKey($owner))
            ->where('currency', $currency)
            ->first();
    }

    /**
     * In the currency's minor unit. An account that doesn't exist yet holds 0.
     */
    public function balance(string $ledger, string $code, string $currency, ?Model $owner = null): int
    {
        return $this->account($ledger, $code, $currency, $owner)->cached_balance ?? 0;
    }

    /**
     * The account's entries, newest first, each with its transaction.
     *
     * @return LengthAwarePaginator<int, LedgerEntry>
     */
    public function history(string $ledger, string $code, string $currency, ?Model $owner = null, int $perPage = 25, ?int $page = null): LengthAwarePaginator
    {
        $account = $this->account($ledger, $code, $currency, $owner);

        if ($account === null) {
            return new Paginator([], 0, $perPage, $page ?? 1);
        }

        $entries = (new LedgerEntry)->getTable();
        $transactions = (new LedgerTransaction)->getTable();

        return LedgerEntry::query()
            ->select("{$entries}.*")
            ->join($transactions, "{$transactions}.id", '=', "{$entries}.transaction_id")
            ->where("{$entries}.account_id", $account->id)
            ->orderByDesc("{$transactions}.seq")
            ->orderBy("{$entries}.id")
            ->with('transaction')
            ->paginate($perPage, page: $page);
    }
}
