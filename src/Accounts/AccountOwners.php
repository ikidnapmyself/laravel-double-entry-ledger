<?php

namespace Ikidnapmyself\DoubleEntryLedger\Accounts;

use Ikidnapmyself\DoubleEntryLedger\Audit\Audit;
use Ikidnapmyself\DoubleEntryLedger\Chain\Ledgers;
use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\OwnerConflict;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerHead;
use Ikidnapmyself\DoubleEntryLedger\Periods\Periods;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Replaces the owner of an account, such as when a user is merged into another or erased. Postings hash the owner
 * they were made for, so the change is recorded in the audit log and the verifier follows it from there.
 */
final class AccountOwners
{
    public const ACTION = 'account.owner_replaced';

    public function __construct(private Ledgers $ledgers, private Periods $periods, private Audit $audit) {}

    /**
     * @param  Model|string  $owner  the new owner, or a key of your own that points at no model
     */
    public function replace(LedgerAccount $account, Model|string $owner, string $reason, ?Model $actor = null): LedgerAccount
    {
        $ownerKey = $owner instanceof Model ? Accounts::ownerKey($owner) : $owner;

        if (trim($reason) === '') {
            throw new InvalidArgumentException('Replacing an owner needs a reason.');
        }

        if ($ownerKey === '' || mb_strlen($ownerKey) > 191 || $ownerKey === LedgerAccount::SYSTEM) {
            throw new InvalidArgumentException('An owner key is 1 to 191 characters long and not "'.LedgerAccount::SYSTEM.'".');
        }

        return LedgerDatabase::connection()->transaction(function () use ($account, $owner, $ownerKey, $reason, $actor): LedgerAccount {
            // Period, head, account: the order of a posting, so a caller can do both in one transaction. No posting
            // lands while the owner changes.
            [$period, $now] = $this->periods->forPosting();
            $this->ledgers->ensureHead($account->ledger);
            $head = LedgerHead::query()->lockForUpdate()->findOrFail($account->ledger);
            $this->periods->afterLast($head, $period, $now);
            $account = LedgerAccount::query()->lockForUpdate()->findOrFail($account->id);

            if ($account->owner_key === LedgerAccount::SYSTEM) {
                throw new InvalidArgumentException("System account {$account->code} has no owner to replace.");
            }

            $from = $account->identity();
            $account->fill([
                'owner_key' => $ownerKey,
                'owner_type' => $owner instanceof Model ? $owner->getMorphClass() : null,
                'owner_id' => $owner instanceof Model ? Audit::key($owner) : null,
            ]);

            if ($account->identity() === $from) {
                return $account;
            }

            // A locking read sees an owner assigned while this waited for the head. MySQL's plain reads don't.
            $taken = LedgerAccount::query()
                ->whereKeyNot($account->id)
                ->where('ledger', $account->ledger)
                ->where('code', $account->code)
                ->where('owner_key', $ownerKey)
                ->where('currency', $account->currency)
                ->lockForUpdate()
                ->first();

            if ($taken !== null) {
                throw new OwnerConflict("{$ownerKey} already has a {$account->code} account in {$account->currency}. Post a transfer instead.");
            }

            $account->save();

            // The digests, not the keys, so an erased owner's key doesn't stay behind in the audit log.
            $this->audit->record(self::ACTION, $account, $reason, $actor, ['seq' => $head->seq, 'from' => $from, 'to' => $account->identity()]);

            return $account;
        }, LedgerWriter::ATTEMPTS);
    }
}
