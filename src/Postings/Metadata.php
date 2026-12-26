<?php

namespace Ikidnapmyself\DoubleEntryLedger\Postings;

use InvalidArgumentException;

final class Metadata
{
    /**
     * Floats are refused: MySQL and PostgreSQL can write them back in another form, and the hash would no longer
     * match. So are integer keys outside a list: MySQL re-sorts object keys, and a map like [1 => 'b', 0 => 'a']
     * can come back as a list, which hashes as an array instead of an object.
     *
     * @param  array<mixed>  $metadata
     */
    public static function assertValid(array $metadata, string $path = 'metadata'): void
    {
        $list = array_is_list($metadata);

        foreach ($metadata as $key => $value) {
            if (! $list && is_int($key)) {
                throw new InvalidArgumentException("{$path}.{$key}: a map's keys must be strings. Use a list for numbered items.");
            }

            if (is_array($value)) {
                self::assertValid($value, "{$path}.{$key}");
            } elseif ($value !== null && ! is_string($value) && ! is_int($value) && ! is_bool($value)) {
                throw new InvalidArgumentException("{$path}.{$key} must be a string, an integer, a boolean, null or an array of them.");
            }
        }
    }
}
