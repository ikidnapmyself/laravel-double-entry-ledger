<?php

namespace Ikidnapmyself\DoubleEntryLedger\Chain;

final class Chain
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public const AUDIT = 'audit';

    /**
     * The canonical form new transactions are hashed with.
     */
    public const VERSION = 2;

    /**
     * The canonical form new audit rows are hashed with.
     */
    public const AUDIT_VERSION = 1;

    /**
     * @param  array<string, mixed>  $canonical
     */
    public static function hash(string $previous, array $canonical): string
    {
        return hash('sha256', $previous.self::encode($canonical));
    }

    /**
     * JSON with keys sorted at every depth and no whitespace.
     *
     * @param  array<mixed>  $value
     */
    public static function encode(array $value): string
    {
        return json_encode(self::sortKeys($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Lists keep their order. MySQL reorders the keys of stored JSON objects, so they're compared sorted.
     *
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    public static function sortKeys(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn (mixed $item): mixed => is_array($item) ? self::sortKeys($item) : $item, $value);
    }
}
