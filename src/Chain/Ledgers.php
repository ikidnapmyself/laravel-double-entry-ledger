<?php

namespace Ikidnapmyself\DoubleEntryLedger\Chain;

use Ikidnapmyself\DoubleEntryLedger\Exceptions\UnknownLedger;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerHead;
use Illuminate\Contracts\Config\Repository;

/**
 * The ledgers the app names in config.
 */
final class Ledgers
{
    public function __construct(private Repository $config) {}

    /**
     * @return list<string>
     */
    public function names(): array
    {
        $ledgers = $this->config->get('ledger.ledgers', []);

        return array_map(strval(...), array_keys(is_array($ledgers) ? $ledgers : []));
    }

    public function assertKnown(string $ledger): void
    {
        if ($ledger === Chain::AUDIT || ! in_array($ledger, $this->names(), true)) {
            throw new UnknownLedger("Ledger {$ledger} isn't defined in config ledger.ledgers.");
        }
    }

    public function genesis(string $chain): string
    {
        if ($chain === Chain::AUDIT) {
            return Chain::GENESIS;
        }

        $genesis = $this->setting($chain, 'genesis');

        if ($genesis === null) {
            return Chain::GENESIS;
        }

        if (! is_string($genesis) || preg_match('/^[0-9a-f]{64}$/', $genesis) !== 1) {
            throw new UnknownLedger("The genesis of ledger {$chain} must be 64 lowercase hex characters.");
        }

        return $genesis;
    }

    /**
     * How many decimals the ledger's amounts have, in every currency. Null means each currency's own minor unit.
     */
    public function decimals(string $ledger): ?int
    {
        $decimals = $this->setting($ledger, 'decimals');

        if ($decimals !== null && (! is_int($decimals) || $decimals < 0)) {
            throw new UnknownLedger("The decimals of ledger {$ledger} must be null or an integer of 0 or more.");
        }

        return $decimals;
    }

    /**
     * Creates the chain's head at its genesis the first time it's written.
     */
    public function ensureHead(string $chain): void
    {
        if (LedgerHead::query()->whereKey($chain)->exists()) {
            return;
        }

        // An upsert, not an insert that ignores duplicates: MySQL answers a duplicate with a shared lock, and two
        // writers upgrading theirs to lock the head for update deadlock. The no-op update takes the exclusive lock.
        LedgerHead::query()->upsert([['chain' => $chain, 'seq' => 0, 'hash' => $this->genesis($chain)]], ['chain'], ['chain']);
    }

    private function setting(string $ledger, string $key): mixed
    {
        // Not a dotted config path, because a ledger's name may hold a dot.
        $ledgers = $this->config->get('ledger.ledgers', []);

        return is_array($ledgers) && is_array($ledgers[$ledger] ?? null) ? ($ledgers[$ledger][$key] ?? null) : null;
    }
}
