<?php

namespace Ikidnapmyself\DoubleEntryLedger\Console;

use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Console\Command;

class LedgerVerify extends Command
{
    protected $signature = 'ledger:verify';

    protected $description = 'Recompute every ledger chain and the audit chain, and check the ledger rules';

    public function handle(Verifier $verifier): int
    {
        $failures = $verifier->verify();

        foreach ($failures as $failure) {
            $this->error($failure);
        }

        if ($failures !== []) {
            return self::FAILURE;
        }

        $this->info('Ledgers and audit log verified.');

        return self::SUCCESS;
    }
}
