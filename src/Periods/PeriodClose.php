<?php

namespace Ikidnapmyself\DoubleEntryLedger\Periods;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Audit\Audit;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Chain\Ledgers;
use Ikidnapmyself\DoubleEntryLedger\Database\LedgerDatabase;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\SigningKeyMissing;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\VerificationFailed;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\BalanceCheckpoint;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerHead;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Signing\SignedHead;
use Ikidnapmyself\DoubleEntryLedger\Signing\Signer;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Verifies, writes balance checkpoints, stores and signs every chain's head, and records the close in the audit log.
 */
final class PeriodClose
{
    public const ACTION = 'period.closed';

    public function __construct(private Verifier $verifier, private Audit $audit, private Ledgers $ledgers, private Signer $signer) {}

    public function close(AccountingPeriod $period, ?Model $actor = null): AccountingPeriod
    {
        // The stored row, because the caller's may hold unsaved changes.
        $period = AccountingPeriod::query()->findOrFail($period->id);
        Periods::assertCloseOrder($period);
        $this->assertMayClose($period);

        $failures = $this->verifier->verify();

        if ($failures !== []) {
            throw new VerificationFailed($failures);
        }

        return LedgerDatabase::connection()->transaction(function () use ($period, $actor): AccountingPeriod {
            Periods::assertCloseOrder($period);

            // Writers read the period with a shared lock, so this waits for postings in flight and blocks new ones.
            $period = AccountingPeriod::query()->lockForUpdate()->findOrFail($period->id);

            if ($period->status !== PeriodStatus::Open) {
                throw new LogicException('Only an open period can close.');
            }

            if (AuditEntry::query()->where('action', self::ACTION)->where('subject_id', $period->id)->exists()) {
                throw new LogicException("{$period->label()} has closed before.");
            }

            $this->assertMayClose($period);

            $upToThisPeriod = AccountingPeriod::query()->where('starts_on', '<=', $period->starts_on->toDateString())->select('id');

            LedgerEntry::query()
                ->whereIn('period_id', $upToThisPeriod)
                ->toBase()
                ->selectRaw('account_id, sum(amount) as balance')
                ->groupBy('account_id')
                ->get()
                ->each(fn (object $row) => BalanceCheckpoint::query()->create([
                    'account_id' => $row->account_id,
                    'period_id' => $period->id,
                    'balance' => (int) $row->balance,
                ]));

            $heads = [];

            foreach ($this->chains() as $ledger) {
                $last = LedgerTransaction::query()
                    ->where('ledger', $ledger)
                    ->whereIn('period_id', $upToThisPeriod)
                    ->orderByDesc('seq')
                    ->first();

                $heads[$ledger] = ['seq' => $last->seq ?? 0, 'hash' => $last->hash ?? $this->ledgers->genesis($ledger)];
            }

            $this->ledgers->ensureHead(Chain::AUDIT);
            $auditHead = LedgerHead::query()->lockForUpdate()->findOrFail(Chain::AUDIT);
            $heads[Chain::AUDIT] = ['seq' => $auditHead->seq, 'hash' => $auditHead->hash];

            $keyId = $this->signer->signingKeyId();
            $signature = $this->signer->sign(SignedHead::messageFor(
                $period->id,
                $period->starts_on->toDateString(),
                $period->ends_on?->toDateString() ?? '',
                $heads,
                $keyId,
            ));

            $period->update([
                'status' => PeriodStatus::Closed,
                'heads' => $heads,
                'signature' => $signature,
                'signing_key_id' => $keyId,
                'closed_at' => CarbonImmutable::now('UTC'),
                'closed_by_type' => $actor?->getMorphClass(),
                'closed_by_id' => Audit::key($actor),
            ]);

            $this->audit->record(self::ACTION, $period, null, $actor, ['heads' => $heads, 'signature' => $signature, 'key_id' => $keyId]);

            return $period;
        });
    }

    private function assertMayClose(AccountingPeriod $period): void
    {
        if ($period->ends_on === null) {
            throw new LogicException('A period without an end never closes.');
        }

        if ($period->ends_on->toDateString() >= CarbonImmutable::now('UTC')->toDateString()) {
            throw new LogicException('A period can close only after it ends.');
        }

        if (AccountingPeriod::query()->where('status', PeriodStatus::Open)->where('starts_on', '<', $period->starts_on->toDateString())->exists()) {
            throw new LogicException('Close earlier periods first.');
        }

        if ($this->signer->requiredFor($period->ends_on) && ! $this->signer->canSign()) {
            throw new SigningKeyMissing("{$period->label()} must be signed. Set ledger.signing.secret_key on the host that closes periods.");
        }
    }

    /**
     * The configured ledgers and any that hold transactions, in name order.
     *
     * @return list<string>
     */
    private function chains(): array
    {
        $chains = array_unique([...$this->ledgers->names(), ...LedgerTransaction::query()->distinct()->pluck('ledger')->all()]);
        sort($chains, SORT_STRING);

        return $chains;
    }
}
