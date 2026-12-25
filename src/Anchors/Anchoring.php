<?php

namespace Ikidnapmyself\DoubleEntryLedger\Anchors;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodStatus;
use Ikidnapmyself\DoubleEntryLedger\Signing\SignedHead;
use Ikidnapmyself\DoubleEntryLedger\Signing\Signer;

/**
 * Sends closed periods to the anchor. Runs after the close commits, so a failed write leaves the period closed
 * and unanchored, and the next run tries it again.
 */
final class Anchoring
{
    public function __construct(private ?Anchor $anchor, private Signer $signer) {}

    public function enabled(): bool
    {
        return $this->anchor !== null;
    }

    /**
     * @return list<AccountingPeriod> the periods anchored by this call
     */
    public function pending(): array
    {
        if ($this->anchor === null) {
            return [];
        }

        $anchored = [];
        $periods = AccountingPeriod::query()
            ->where('status', PeriodStatus::Closed)
            ->whereNull('anchored_at')
            ->orderBy('starts_on')
            ->get();

        foreach ($periods as $period) {
            $ref = $this->anchor->anchor(SignedHead::of($period, $period->signing_key_id === null ? null : $this->signer->publicKeyFor($period->signing_key_id)));
            $period->update(['anchor_ref' => $ref, 'anchored_at' => CarbonImmutable::now('UTC')]);
            $anchored[] = $period;
        }

        return $anchored;
    }
}
