<?php

namespace Ikidnapmyself\DoubleEntryLedger\Tests\Support;

use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Postings\Posting;

final class FakePosting extends Posting
{
    /**
     * @param  list<array{code: string, owner: string, amount: int, currency?: string, ledger?: string, overdraws?: bool}>  $lines
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        private array $lines,
        private string $key = 'fake:1',
        private string $type = 'fake',
        private string $ledger = 'credit',
        private array $metadata = [],
        private ?string $fingerprint = null,
    ) {}

    public function ledger(): string
    {
        return $this->ledger;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function idempotencyKey(): string
    {
        return $this->key;
    }

    public function metadata(): array
    {
        return $this->metadata;
    }

    public function fingerprint(): ?string
    {
        return $this->fingerprint;
    }

    public function lines(Accounts $accounts): array
    {
        return array_map(function (array $line) use ($accounts): Line {
            $resolver = isset($line['ledger']) ? new Accounts($line['ledger']) : $accounts;
            $currency = $line['currency'] ?? 'EUR';
            $account = $line['owner'] === 'system'
                ? $resolver->system($line['code'], $currency, allowsNegative: str_starts_with($line['code'], 'system.'))
                : $resolver->of(actor($line['owner']), $line['code'], $currency);

            return new Line($account, $line['amount'], $line['overdraws'] ?? false);
        }, $this->lines);
    }
}
