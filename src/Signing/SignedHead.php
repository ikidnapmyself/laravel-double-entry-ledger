<?php

namespace Ikidnapmyself\DoubleEntryLedger\Signing;

use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;

/**
 * A closed period's chain heads as they're signed and anchored. Anyone holding one can check that the history
 * up to it wasn't rewritten.
 */
final readonly class SignedHead
{
    /**
     * @param  array<string, array{seq: int, hash: string}>  $heads
     */
    public function __construct(
        public string $periodId,
        public string $startsOn,
        public string $endsOn,
        public array $heads,
        public ?string $keyId,
        public ?string $signature,
        public ?string $publicKey,
    ) {}

    public static function of(AccountingPeriod $period, ?string $publicKey): self
    {
        return new self(
            $period->id,
            $period->starts_on->toDateString(),
            $period->ends_on?->toDateString() ?? '',
            (array) ($period->heads ?? []),
            $period->signing_key_id,
            $period->signature,
            $publicKey,
        );
    }

    /**
     * The bytes the signature covers.
     */
    public function message(): string
    {
        return self::messageFor($this->periodId, $this->startsOn, $this->endsOn, $this->heads, $this->keyId);
    }

    /**
     * @param  array<string, array{seq: int, hash: string}>  $heads
     */
    public static function messageFor(string $periodId, string $startsOn, string $endsOn, array $heads, ?string $keyId): string
    {
        return Chain::encode([
            'v' => 1,
            'period_id' => $periodId,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'heads' => $heads,
            'key_id' => $keyId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'v' => 1,
            'period_id' => $this->periodId,
            'starts_on' => $this->startsOn,
            'ends_on' => $this->endsOn,
            'heads' => Chain::sortKeys($this->heads),
            'algorithm' => $this->signature === null ? null : 'ed25519',
            'key_id' => $this->keyId,
            'signature' => $this->signature,
            'public_key' => $this->publicKey,
        ];
    }
}
