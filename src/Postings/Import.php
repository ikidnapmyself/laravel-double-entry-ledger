<?php

namespace Ikidnapmyself\DoubleEntryLedger\Postings;

use Closure;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;

/**
 * Opening balances brought over from a previous ledger. The idempotency keys it already used are stored with the
 * import, and their digest is part of its hashed metadata.
 *
 * @phpstan-type UsedKey array{key: string, type: string, fingerprint: string|null}
 */
final class Import extends Posting
{
    public const TYPE = 'opening_balance';

    /**
     * @param  Closure(Accounts): list<Line>  $lines
     * @param  list<UsedKey>  $usedKeys
     */
    public function __construct(
        private string $ledger,
        private string $key,
        private Closure $lines,
        private array $usedKeys,
        private ?string $reason,
    ) {}

    /**
     * @param  list<UsedKey>  $keys
     */
    public static function digest(array $keys): string
    {
        usort($keys, fn (array $a, array $b): int => strcmp($a['key'], $b['key']));

        return hash('sha256', Chain::encode($keys));
    }

    /**
     * @return list<string>
     */
    public function usedKeyNames(): array
    {
        return array_column($this->usedKeys, 'key');
    }

    public function ledger(): string
    {
        return $this->ledger;
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function idempotencyKey(): string
    {
        return $this->key;
    }

    public function lines(Accounts $accounts): array
    {
        return ($this->lines)($accounts);
    }

    public function reason(): ?string
    {
        return $this->reason;
    }

    public function metadata(): array
    {
        return ['imported_keys' => ['count' => count($this->usedKeys), 'sha256' => self::digest($this->usedKeys)]];
    }

    /**
     * Running the same import again returns it. The same key with other used keys is a conflict.
     */
    public function fingerprint(): string
    {
        return self::digest($this->usedKeys);
    }
}
