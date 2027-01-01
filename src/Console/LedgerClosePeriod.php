<?php

namespace Ikidnapmyself\DoubleEntryLedger\Console;

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Anchors\Anchoring;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\AnchorFailed;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\SigningKeyMissing;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\VerificationFailed;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodClose;
use Ikidnapmyself\DoubleEntryLedger\Periods\Periods;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodStatus;
use Illuminate\Console\Command;
use LogicException;

class LedgerClosePeriod extends Command
{
    protected $signature = 'ledger:close-period';

    protected $description = 'Close every finished period past its grace days, oldest first, then anchor the closed heads';

    public function handle(PeriodClose $close, Periods $periods, Anchoring $anchoring): int
    {
        $closed = $this->close($close, $periods);
        $anchored = $this->anchor($anchoring);

        return $closed && $anchored ? self::SUCCESS : self::FAILURE;
    }

    private function close(PeriodClose $close, Periods $periods): bool
    {
        $cutoff = CarbonImmutable::now('UTC')->subDays($periods->graceDays())->toDateString();

        $due = AccountingPeriod::query()
            ->where('status', PeriodStatus::Open)
            ->whereNotNull('ends_on')
            ->where('ends_on', '<', $cutoff)
            ->orderBy('starts_on')
            ->get();

        foreach ($due as $period) {
            try {
                $close->close($period);
            } catch (VerificationFailed|SigningKeyMissing $failure) {
                $this->error($failure->getMessage());

                return false;
            } catch (LogicException $exception) {
                if ($period->fresh()?->status === PeriodStatus::Open) {
                    throw $exception;
                }

                continue;
            }

            $this->info("Closed the period starting {$period->starts_on->toDateString()}.");
        }

        return true;
    }

    private function anchor(Anchoring $anchoring): bool
    {
        try {
            foreach ($anchoring->pending() as $anchored) {
                $this->info("Anchored the period starting {$anchored->starts_on->toDateString()} at {$anchored->anchor_ref}.");
            }
        } catch (AnchorFailed $failure) {
            $this->error($failure->getMessage());

            return false;
        }

        return true;
    }
}
