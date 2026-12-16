<?php

use Ikidnapmyself\DoubleEntryLedger\Exceptions\AlreadyReversed;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\InsufficientBalance;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\NotReversible;
use Ikidnapmyself\DoubleEntryLedger\Models\AuditEntry;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Postings\Reversals;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;

it('mirrors a transaction once, with its reason in the audit log', function () {
    $original = postGrant('ann', 500, 'a');

    $reversal = app(Reversals::class)->reverse($original, 'granted by mistake');

    $audit = AuditEntry::query()->where('action', 'ledger.reversed')->sole();

    expect($reversal->reverses_id)->toBe($original->id)
        ->and($reversal->ledger)->toBe($original->ledger)
        ->and($reversal->reason)->toBe('granted by mistake')
        ->and(balanceOf('ann'))->toBe(0)
        ->and($audit->subject_id)->toBe($reversal->id)
        ->and($audit->reason)->toBe('granted by mistake')
        ->and(app(Verifier::class)->verify())->toBe([]);

    expect(fn () => app(Reversals::class)->reverse($original, 'again'))->toThrow(AlreadyReversed::class);
    expect(LedgerTransaction::query()->where('reverses_id', $original->id)->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'ledger.reversed')->count())->toBe(1);
});

it('reverses a reversal, which applies the original again', function () {
    $grant = postGrant('ann', 500, 'a');

    $reversal = app(Reversals::class)->reverse($grant, 'granted by mistake');
    app(Reversals::class)->reverse($reversal, 'reversed by mistake');

    expect(balanceOf('ann'))->toBe(500)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses to reverse a posting that changes state outside the ledger', function () {
    postGrant('ann', 500, 'a');
    $spend = postSpend('ann', 100);
    $transactions = LedgerTransaction::query()->count();

    expect(fn () => app(Reversals::class)->reverse($spend, 'outside state'))
        ->toThrow(NotReversible::class, "Transactions of type fake change state outside the ledger and can't be reversed.")
        ->and(LedgerTransaction::query()->count())->toBe($transactions)
        ->and(AuditEntry::query()->where('action', 'ledger.reversed')->exists())->toBeFalse();
});

it('refuses a reversal that would overdraw a wallet', function () {
    $original = postGrant('ann', 500, 'a');
    postSpend('ann', 100);

    app(Reversals::class)->reverse($original, 'too late');
})->throws(InsufficientBalance::class);

it('requires a reason', function () {
    app(Reversals::class)->reverse(postGrant('ann', 500, 'a'), ' ');
})->throws(InvalidArgumentException::class);

it('rolls the reversal back when the audit entry fails', function () {
    $original = postGrant('ann', 500, 'a');
    AuditEntry::creating(fn () => throw new RuntimeException('audit log is down'));

    expect(fn () => app(Reversals::class)->reverse($original, 'no audit'))->toThrow(RuntimeException::class, 'audit log is down')
        ->and(LedgerTransaction::query()->where('reverses_id', $original->id)->exists())->toBeFalse()
        ->and(balanceOf('ann'))->toBe(500);
});

it('reverses from the console', function () {
    $original = postGrant('ann', 500, 'a');

    $this->artisan('ledger:reverse', ['transaction' => $original->id, '--reason' => 'console'])->assertSuccessful();

    expect(balanceOf('ann'))->toBe(0);
});

it('records the console actor', function () {
    $admin = actor('admin');
    $original = postGrant('ann', 500, 'a');

    $this->artisan('ledger:reverse', ['transaction' => $original->id, '--reason' => 'console', '--actor' => (string) $admin->id])
        ->assertSuccessful();

    expect(LedgerTransaction::query()->where('reverses_id', $original->id)->sole()->actor_id)->toBe((string) $admin->id)
        ->and(AuditEntry::query()->where('action', 'ledger.reversed')->sole()->actor_id)->toBe((string) $admin->id);
});

it('fails the console command for an unknown actor', function () {
    $original = postGrant('ann', 500, 'a');

    $this->artisan('ledger:reverse', ['transaction' => $original->id, '--reason' => 'console', '--actor' => '999'])
        ->expectsOutputToContain('Actor 999 does not exist.')
        ->assertFailed();

    expect(balanceOf('ann'))->toBe(500);
});

it('fails the console command for an unknown transaction', function (string $id) {
    $this->artisan('ledger:reverse', ['transaction' => $id, '--reason' => 'console'])
        ->expectsOutputToContain("Transaction {$id} does not exist.")
        ->assertFailed();
})->with(['999', '0193a6f2-7c1e-7d4b-9b9e-3f1a2c4d5e6f']);

it('fails the console command for a type that changes state outside the ledger', function () {
    postGrant('ann', 500, 'a');
    $spend = postSpend('ann', 100);

    $this->artisan('ledger:reverse', ['transaction' => $spend->id, '--reason' => 'console'])
        ->expectsOutputToContain("Transactions of type fake change state outside the ledger and can't be reversed.")
        ->assertFailed();
});

it('fails the console command without a reason', function (?string $reason) {
    $original = postGrant('ann', 500, 'a');

    $this->artisan('ledger:reverse', array_filter(['transaction' => $original->id, '--reason' => $reason]))
        ->expectsOutputToContain('A reversal needs a reason.')
        ->assertFailed();

    expect(balanceOf('ann'))->toBe(500);
})->with([null, ' ']);
