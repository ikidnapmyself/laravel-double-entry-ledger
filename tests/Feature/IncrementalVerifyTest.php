<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;

function closedSeptemberThenOctober(): array
{
    test()->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    $september = postGrant('ann', 500, 'sept');
    test()->travelTo(CarbonImmutable::parse('2026-10-07 12:00', 'UTC'));
    test()->artisan('ledger:close-period')->assertSuccessful();
    $october = postGrant('ann', 100, 'oct');
    postSpend('ann', 50);

    return [$september, $october];
}

it('verifies from the last close', function () {
    closedSeptemberThenOctober();

    expect(app(Verifier::class)->verifySinceLastClose())->toBe([]);
    $this->artisan('ledger:verify --since-last-close')->expectsOutput('Ledgers and audit log verified.')->assertSuccessful();
});

it('finds a change after the last close', function () {
    [, $october] = closedSeptemberThenOctober();

    DB::table('ledger_entries')->where('transaction_id', $october->id)->update(['amount' => DB::raw('amount * 2')]);

    expect(app(Verifier::class)->verifySinceLastClose())->toContain('credit seq 2: hash does not match its contents.');
});

it('finds a cached balance that disagrees with the checkpoint and later entries', function () {
    closedSeptemberThenOctober();

    DB::table('ledger_accounts')->where('owner_key', ownerKey('ann'))->update(['cached_balance' => 1]);

    expect(app(Verifier::class)->verifySinceLastClose())->toContain('Account wallet/'.ownerKey('ann').'/EUR: cached 1, entries 550.');
});

it('finds a head row rewritten under the last close', function () {
    [$september] = closedSeptemberThenOctober();

    DB::table('ledger_transactions')->where('id', $september->id)->update(['hash' => str_repeat('a', 64)]);

    expect(app(Verifier::class)->verifySinceLastClose())->toContain('credit seq 1: differs from the head of the last closed period.');
});

it('leaves history before the last close to the full verify', function () {
    [$september] = closedSeptemberThenOctober();

    DB::table('ledger_transactions')->where('id', $september->id)->update(['reason' => 'rewritten']);

    expect(app(Verifier::class)->verifySinceLastClose())->toBe([])
        ->and(app(Verifier::class)->verify())->toContain('credit seq 1: hash does not match its contents.');
});

it('runs the full verify without a closed period', function () {
    $grant = postGrant('ann', 500, 'a');

    DB::table('ledger_transactions')->where('id', $grant->id)->update(['reason' => 'rewritten']);

    expect(app(Verifier::class)->verifySinceLastClose())->toContain('credit seq 1: hash does not match its contents.')
        ->and(LedgerTransaction::query()->count())->toBe(1);
});
