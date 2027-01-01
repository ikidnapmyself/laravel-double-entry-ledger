<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models\Concerns;

use Ikidnapmyself\DoubleEntryLedger\Database\AppendOnlyBuilder;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\AppendOnlyViolation;
use Illuminate\Database\Eloquent\Model;

/**
 * @phpstan-require-extends Model
 */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(fn (): never => throw new AppendOnlyViolation(static::class.' rows are append-only.'));
        static::deleting(fn (): never => throw new AppendOnlyViolation(static::class.' rows are append-only.'));
    }

    /**
     * @return AppendOnlyBuilder<static>
     */
    public function newEloquentBuilder($query): AppendOnlyBuilder
    {
        /** @var AppendOnlyBuilder<static> */
        return new AppendOnlyBuilder($query);
    }
}
