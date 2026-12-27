<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;

it('preserves offsets in explicitly assigned model timestamps', function () {
    postGrant('ann', 1, 'timestamps');

    foreach ([LedgerAccount::query()->firstOrFail(), AccountingPeriod::query()->firstOrFail()] as $model) {
        $model->created_at = CarbonImmutable::parse('2026-09-15 12:00:00.123456 +02:00');
        $model->updated_at = '2026-09-15 06:30:00.654321 -03:30';
        $model->save();
        $model->refresh();

        expect($model->getRawOriginal('created_at'))->toBe('2026-09-15 10:00:00.123456')
            ->and($model->getRawOriginal('updated_at'))->toBe('2026-09-15 10:00:00.654321')
            ->and($model->created_at->format('Y-m-d H:i:s.u P'))->toBe('2026-09-15 10:00:00.123456 +00:00')
            ->and($model->updated_at->format('Y-m-d H:i:s.u P'))->toBe('2026-09-15 10:00:00.654321 +00:00');
    }
});

it('stores timestamps as UTC under an app timezone with a daylight-saving gap', function () {
    postGrant('ann', 1, 'timestamps');

    date_default_timezone_set('Europe/Amsterdam');

    try {
        foreach ([LedgerAccount::query()->firstOrFail(), AccountingPeriod::query()->firstOrFail()] as $model) {
            $model->created_at;
            $model->created_at = CarbonImmutable::parse('2026-03-29 02:30:00.000001', 'UTC');
            $model->updated_at = '2026-03-29 02:45:00 +00:00';
            $model->save();
            $model->refresh();

            expect($model->getRawOriginal('created_at'))->toBe('2026-03-29 02:30:00.000001')
                ->and($model->updated_at->format('Y-m-d H:i:s.u'))->toBe('2026-03-29 02:45:00.000000');
        }
    } finally {
        date_default_timezone_set('UTC');
    }
});
