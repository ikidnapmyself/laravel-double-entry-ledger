<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models\Concerns;

use Ikidnapmyself\DoubleEntryLedger\Database\UtcDateTime;
use Illuminate\Database\Eloquent\Model;

/**
 * @phpstan-require-extends Model
 */
trait NormalizesTimestamps
{
    public function setAttribute($key, $value)
    {
        if ($key === 'created_at' || $key === 'updated_at') {
            $value = (new UtcDateTime)->set($this, $key, $value, $this->attributes);
        }

        return parent::setAttribute($key, $value);
    }
}
