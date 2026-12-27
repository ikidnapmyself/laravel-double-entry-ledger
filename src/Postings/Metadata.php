<?php

namespace Ikidnapmyself\DoubleEntryLedger\Postings;

use InvalidArgumentException;

final class Metadata
{
    /**
     * Floats are refused: MySQL and PostgreSQL can write them back in another form, and the hash would no longer
     * match. Integer-only maps are also refused: MySQL re-sorts object keys, and a map like [1 => 'b', 0 => 'a']
     * can come back as a list, which hashes as an array instead of an object. A string key keeps a map an object.
     *
     * @param  array<mixed>  $metadata
     */
    public static function assertValid(array $metadata, string $path = 'metadata'): void
    {
        $ambiguousMap = ! array_is_list($metadata) && count(array_filter(array_keys($metadata), is_string(...))) === 0;

        foreach ($metadata as $key => $value) {
            if ($ambiguousMap && is_int($key)) {
                throw new InvalidArgumentException("{$path}.{$key}: a map with integer keys must also have a string key. Use a list for numbered items.");
            }

            if (is_array($value)) {
                self::assertValid($value, "{$path}.{$key}");
            } elseif ($value !== null && ! is_string($value) && ! is_int($value) && ! is_bool($value)) {
                throw new InvalidArgumentException("{$path}.{$key} must be a string, an integer, a boolean, null or an array of them.");
            }
        }
    }
}
