<?php

namespace Ikidnapmyself\DoubleEntryLedger\Console;

use Ikidnapmyself\DoubleEntryLedger\Exceptions\LedgerException;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Postings\Reversals;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

class LedgerReverse extends Command
{
    protected $signature = 'ledger:reverse {transaction} {--reason=} {--actor= : Key of the ledger.actor_model who asked for it}';

    protected $description = 'Post a reversal that mirrors one ledger transaction';

    public function handle(Reversals $reversals): int
    {
        $id = $this->argument('transaction');
        $id = is_string($id) ? $id : '';
        $original = Str::isUuid($id) ? LedgerTransaction::query()->find($id) : null;

        if ($original === null) {
            $this->error("Transaction {$id} does not exist.");

            return self::FAILURE;
        }

        $by = $this->option('actor');
        $actor = null;

        if (is_string($by) && $by !== '') {
            $actor = $this->actor($by);

            if ($actor === null) {
                $this->error("Actor {$by} does not exist.");

                return self::FAILURE;
            }
        }

        try {
            $reason = $this->option('reason');
            $reversal = $reversals->reverse($original, is_string($reason) ? $reason : '', $actor);
        } catch (InvalidArgumentException|LedgerException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Reversed transaction {$original->id} with transaction {$reversal->id}.");

        return self::SUCCESS;
    }

    private function actor(string $key): ?Model
    {
        $class = config('ledger.actor_model');

        if (! is_string($class) || ! is_a($class, Model::class, true)) {
            $this->error('Set ledger.actor_model to an Eloquent model to name an actor.');

            return null;
        }

        return $class::query()->find($key);
    }
}
