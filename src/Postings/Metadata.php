<?php

namespace Ikidnapmyself\DoubleEntryLedger\Postings;

use InvalidArgumentException;

final class Metadata
{
    /**
     * Floats are refused: MySQL and PostgreSQL can write them back in another form, and the hash would no longer
     * match.
     *
     * @param  array<mixed>  $metadata
     */
    public static function assertValid(array $metadata, string $path = 'metadata'): void
    {
        foreach ($metadata as $key => $value) {
            if (is_array($value)) {
                self::assertValid($value, "{$path}.{$key}");
            } elseif ($value !== null && ! is_string($value) && ! is_int($value) && ! is_bool($value)) {
                throw new InvalidArgumentException("{$path}.{$key} must be a string, an integer, a boolean, null or an array of them.");
            }
        }
    }
}
