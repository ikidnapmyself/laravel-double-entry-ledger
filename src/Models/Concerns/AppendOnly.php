<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models\Concerns;

use Ikidnapmyself\DoubleEntryLedger\Exceptions\AppendOnlyViolation;

trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(fn (): never => throw new AppendOnlyViolation(static::class.' rows are append-only.'));
        static::deleting(fn (): never => throw new AppendOnlyViolation(static::class.' rows are append-only.'));
    }
}
