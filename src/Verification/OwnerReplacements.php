<?php

namespace Ikidnapmyself\DoubleEntryLedger\Verification;

use Ikidnapmyself\DoubleEntryLedger\Accounts\AccountOwners;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Illuminate\Support\Str;

/**
 * The recorded owner replacements of one verification run. The audit log has no index on its subject, so they're
 * read in one pass and packed into 40 bytes each rather than looked up per account.
 */
final class OwnerReplacements
{
    private const RECORD = 40;

    /** The audit seq of the first replacement. */
    public ?int $firstSeq = null;

    /** @var array<string, string> account id => per replacement, the ledger's seq and the identity before it */
    private array $records = [];

    /** @var array<string, string> account id => the identity its last replacement left */
    private array $last = [];

    /** @var array<string, true> */
    private array $broken = [];

    public static function load(): self
    {
        $replacements = new self;

        foreach (AuditEntry::query()->where('action', AccountOwners::ACTION)->select('id', 'seq', 'subject_id', 'payload')->lazyById(1000, 'seq') as $record) {
            $replacements->add($record);
        }

        return $replacements;
    }

    /**
     * The identity the account had when a transaction was posted, or null if its owner wasn't replaced since.
     */
    public function identityAt(string $account, int $seq): ?string
    {
        $records = $this->records[$account] ?? '';
        $low = 0;
        $high = $count = intdiv(strlen($records), self::RECORD);

        // The first record at or after the seq. Their seqs never fall, and the audit chain reports an edit to one.
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if (self::seqAt($records, $middle * self::RECORD) < $seq) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low === $count ? null : bin2hex(substr($records, $low * self::RECORD + 8, 32));
    }

    /**
     * Each replacement starts at the identity the one before it left, and the last one left the account as it is now.
     *
     * @return list<string>
     */
    public function failures(): array
    {
        $failures = [];

        foreach (array_chunk(array_keys($this->last), 1000) as $ids) {
            // PostgreSQL stops at an ID that isn't a UUID.
            $accounts = LedgerAccount::query()->whereIn('id', array_filter($ids, Str::isUuid(...)))->get()->keyBy('id');

            foreach ($ids as $id) {
                $account = $accounts->get($id);
                $name = $account === null ? $id : "{$account->code}/{$account->owner_key}/{$account->currency}";

                if (isset($this->broken[$id])) {
                    $failures[] = "Account {$name}: its recorded owner replacements don't follow one another.";
                }

                if ($account === null || $account->identity() !== bin2hex($this->last[$id])) {
                    $failures[] = "Account {$name}: differs from its last recorded owner replacement.";
                }
            }
        }

        return $failures;
    }

    private function add(AuditEntry $record): void
    {
        $account = (string) $record->subject_id;
        $seq = $record->payload['seq'] ?? null;
        $from = self::digest($record->payload['from'] ?? null);

        if (isset($this->last[$account]) && $this->last[$account] !== $from) {
            $this->broken[$account] = true;
        }

        $this->firstSeq ??= $record->seq;
        $this->records[$account] = ($this->records[$account] ?? '').pack('J', is_int($seq) ? $seq : 0).$from;
        $this->last[$account] = self::digest($record->payload['to'] ?? null);
    }

    private static function seqAt(string $records, int $offset): int
    {
        $seq = unpack('J', $records, $offset);

        return $seq === false ? 0 : (int) $seq[1];
    }

    /**
     * An edited record can hold anything. Zeros match no account, so the hash checks report it.
     */
    private static function digest(mixed $identity): string
    {
        return is_string($identity) && preg_match('/^[0-9a-f]{64}$/D', $identity) === 1 ? (string) hex2bin($identity) : str_repeat("\0", 32);
    }
}
