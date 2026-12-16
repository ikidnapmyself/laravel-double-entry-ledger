<?php

namespace Ikidnapmyself\DoubleEntryLedger\Console;

use Ikidnapmyself\DoubleEntryLedger\Signing\Signer;
use Illuminate\Console\Command;

class LedgerKeygen extends Command
{
    protected $signature = 'ledger:keygen';

    protected $description = 'Print a new Ed25519 key pair for signing period heads';

    public function handle(): int
    {
        $pair = Signer::generate();

        $this->line("LEDGER_SIGNING_SECRET_KEY={$pair['secret_key']}");
        $this->line("LEDGER_SIGNING_PUBLIC_KEY={$pair['public_key']}");
        $this->newLine();
        $this->comment('Keep the secret key out of the database and its backups. Publish the public key.');

        return self::SUCCESS;
    }
}
