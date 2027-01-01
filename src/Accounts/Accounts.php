<?php

namespace Ikidnapmyself\DoubleEntryLedger\Accounts;

use Ikidnapmyself\DoubleEntryLedger\Audit\Audit;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\InvalidCurrency;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

/**
 * Resolves the accounts of one ledger, creating each on first use. A posting gets one while the ledger head is
 * locked, so the balances it reads are current.
 */
final class Accounts
{
    public function __construct(public readonly string $ledger) {}

    /**
     * An account the app itself holds, such as revenue or issuance.
     */
    public function system(string $code, string $currency, bool $allowsNegative = false): LedgerAccount
    {
        return $this->resolve($code, LedgerAccount::SYSTEM, null, $currency, $allowsNegative);
    }

    /**
     * An account held by a model, such as a user's wallet.
     */
    public function of(Model $owner, string $code, string $currency, bool $allowsNegative = false): LedgerAccount
    {
        return $this->resolve($code, self::ownerKey($owner), $owner, $currency, $allowsNegative);
    }

    public function locked(string $id): LedgerAccount
    {
        return LedgerAccount::query()->lockForUpdate()->findOrFail($id);
    }

    public static function ownerKey(Model $owner): string
    {
        $key = Audit::key($owner);

        if ($key === null || $key === '') {
            throw new InvalidArgumentException('Save '.$owner::class.' before it owns an account.');
        }

        return $owner->getMorphClass().':'.$key;
    }

    public static function assertCurrency(string $currency): void
    {
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidCurrency("{$currency} isn't an ISO 4217 currency code.");
        }
    }

    private function resolve(string $code, string $ownerKey, ?Model $owner, string $currency, bool $allowsNegative): LedgerAccount
    {
        self::assertCurrency($currency);

        $account = LedgerAccount::query()
            ->where('ledger', $this->ledger)
            ->where('code', $code)
            ->where('owner_key', $ownerKey)
            ->where('currency', $currency)
            ->lockForUpdate()
            ->first();

        if ($account !== null && $account->allows_negative !== $allowsNegative) {
            throw new LogicException("Account {$code} of {$ownerKey} has a different negative balance rule.");
        }

        return $account ?? LedgerAccount::query()->create([
            'ledger' => $this->ledger,
            'code' => $code,
            'owner_key' => $ownerKey,
            'owner_type' => $owner?->getMorphClass(),
            'owner_id' => Audit::key($owner),
            'currency' => $currency,
            'allows_negative' => $allowsNegative,
            'cached_balance' => 0,
        ]);
    }
}
