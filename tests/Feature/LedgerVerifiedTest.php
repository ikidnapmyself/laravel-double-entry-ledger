<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Events\LedgerVerified;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

it('dispatches when the ledger passes', function () {
    Event::fake([LedgerVerified::class]);
    postGrant('ann', 500, 'a');

    app(Verifier::class)->verify();

    Event::assertDispatchedTimes(LedgerVerified::class, 1);
    Event::assertDispatched(LedgerVerified::class, fn (LedgerVerified $event): bool => $event->passed() && ! $event->sinceLastClose);
});

it('dispatches the failures when the ledger fails', function () {
    Event::fake([LedgerVerified::class]);
    postGrant('ann', 500, 'a');
    DB::table('ledger_entries')->update(['amount' => DB::raw('amount * 2')]);

    $failures = app(Verifier::class)->verifySinceLastClose();

    expect($failures)->not->toBe([]);
    Event::assertDispatchedTimes(LedgerVerified::class, 1);
    Event::assertDispatched(LedgerVerified::class, fn (LedgerVerified $event): bool => ! $event->passed() && $event->failures === $failures && $event->sinceLastClose);
});

it('closes the period and reports the exception when a listener throws', function () {
    Exceptions::fake();
    Event::listen(LedgerVerified::class, fn () => throw new RuntimeException('listener fails'));
    $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    postGrant('ann', 500, 'a');
    $this->travelTo(CarbonImmutable::parse('2026-10-07 12:00', 'UTC'));

    $this->artisan('ledger:close-period')->expectsOutputToContain('Closed the period starting 2026-09-01.')->assertSuccessful();

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'listener fails');
});
