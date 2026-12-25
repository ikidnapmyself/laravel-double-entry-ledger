<?php

use Ikidnapmyself\DoubleEntryLedger\Events\TransactionPosted;
use Ikidnapmyself\DoubleEntryLedger\Postings\Reversals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('dispatches once a new posting commits', function () {
    Event::fake([TransactionPosted::class]);

    $posted = postGrant('ann', 100, 'a');

    Event::assertDispatchedTimes(TransactionPosted::class, 1);
    Event::assertDispatched(TransactionPosted::class, fn (TransactionPosted $event): bool => $event->transaction->id === $posted->id);
});

it('waits for the outermost commit', function () {
    Event::fake([TransactionPosted::class]);

    DB::transaction(function () {
        postGrant('ann', 100, 'a');

        Event::assertNotDispatched(TransactionPosted::class);
    });

    Event::assertDispatchedTimes(TransactionPosted::class, 1);
});

it('never dispatches for a posting that rolled back', function () {
    Event::fake([TransactionPosted::class]);

    try {
        DB::transaction(function () {
            postGrant('ann', 100, 'a');

            throw new RuntimeException('caller fails');
        });
    } catch (RuntimeException) {
    }

    Event::assertNotDispatched(TransactionPosted::class);
});

it('never dispatches for a repeated key', function () {
    postGrant('ann', 100, 'a');
    Event::fake([TransactionPosted::class]);

    postGrant('ann', 100, 'a');

    Event::assertNotDispatched(TransactionPosted::class);
});

it('dispatches for a reversal', function () {
    $grant = postGrant('ann', 100, 'a');
    Event::fake([TransactionPosted::class]);

    $reversal = app(Reversals::class)->reverse($grant, 'mistake');

    Event::assertDispatched(TransactionPosted::class, fn (TransactionPosted $event): bool => $event->transaction->id === $reversal->id);
});
