<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Reports\LedgerOverview;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\FakePosting;

it('reads accounts, totals, postings, activity and periods', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-03 12:00', 'UTC'));
    postGrant('ann', 500, 'a');
    postGrant('bob', 300, 'b');
    postGrant('bob', 7000, 'c', 'JPY');
    postSpend('ann', 200);

    $overview = new LedgerOverview;
    $activity = $overview->activity(CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-31'));

    expect(array_column($overview->systemAccounts(), 'code'))->toBe(['revenue', 'system.issuance', 'system.issuance'])
        ->and(array_column($overview->lowest('wallet'), 'balance'))->toBe([300, 300, 7000])
        ->and($overview->totals('wallet'))->toBe(['count' => 3, 'totals' => ['credit' => ['EUR' => 600, 'JPY' => 7000]], 'negative' => 0])
        ->and($overview->transactions()->total())->toBe(4)
        ->and($overview->transactions(type: 'grant')->total())->toBe(3)
        ->and($activity['postings'])->toBe(4)
        ->and($activity['volume'])->toBe(['credit' => ['EUR' => 1000, 'JPY' => 7000]])
        ->and($activity['daily'][0]['date'])->toBe('2026-10-03')
        ->and($overview->periods()[0]['starts_on'])->toBe('2026-10-01')
        ->and($overview->transactionTypes())->toBe(['fake', 'grant']);
});

it('counts postings in the last second of the span and none after it', function () {
    foreach (['2026-09-30 23:59:59.999999', '2026-10-01 00:00:00.000000', '2026-10-31 23:59:59.999999', '2026-11-01 00:00:00.000000'] as $i => $at) {
        $this->travelTo(CarbonImmutable::parse($at, 'UTC'));
        postGrant('ann', 10 ** $i, "at:{$i}");
    }

    $activity = (new LedgerOverview)->activity(CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-31'));

    expect($activity['postings'])->toBe(2)
        ->and($activity['volume'])->toBe(['credit' => ['EUR' => 110]])
        ->and(array_column($activity['daily'], 'date'))->toBe(['2026-10-01', '2026-10-31']);
});

it('never adds up ledgers that count one currency in different units', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-03 12:00', 'UTC'));
    postGrant('ann', 500, 'cents', 'USD');
    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -390_000_000, 'currency' => 'USD'],
        ['code' => 'wallet', 'owner' => 'bob', 'amount' => 390_000_000, 'currency' => 'USD'],
    ], 'nanos', ledger: 'cost'));

    $overview = new LedgerOverview;
    $activity = $overview->activity(CarbonImmutable::now(), CarbonImmutable::now());

    expect($activity['volume'])->toBe(['cost' => ['USD' => 390_000_000], 'credit' => ['USD' => 500]])
        ->and($activity['daily'])->toBe([
            ['date' => '2026-10-03', 'ledger' => 'cost', 'currency' => 'USD', 'volume' => 390_000_000],
            ['date' => '2026-10-03', 'ledger' => 'credit', 'currency' => 'USD', 'volume' => 500],
        ])
        ->and($overview->totals('wallet')['totals'])->toBe(['cost' => ['USD' => 390_000_000], 'credit' => ['USD' => 500]])
        ->and(array_column($overview->lowest('wallet', ledger: 'cost'), 'balance'))->toBe([390_000_000]);
});
