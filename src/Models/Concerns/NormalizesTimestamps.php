<?php

namespace Ikidnapmyself\DoubleEntryLedger\Models\Concerns;

use Ikidnapmyself\DoubleEntryLedger\Database\UtcDateTime;
use Illuminate\Database\Eloquent\Model;

/**
 * @phpstan-require-extends Model
 */
trait NormalizesTimestamps
{
    /**
     * Eloquent formats created_at and updated_at in the app timezone before a cast sees them, which drops the
     * offset and shifts wall times that fall in a daylight-saving gap. These are written as UTC directly instead.
     */
    public function setAttribute($key, $value)
    {
        if ($key !== 'created_at' && $key !== 'updated_at') {
            return parent::setAttribute($key, $value);
        }

        $this->attributes[$key] = (new UtcDateTime)->set($this, $key, $value, $this->attributes);

        unset($this->classCastCache[$key]);

        return $this;
    }
}
