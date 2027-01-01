<?php

return [

    /*
    | The connection every ledger model, transaction and the migration use, null for the default one. The prefix
    | goes in front of every table name, so `acct_` gives `acct_ledger_transactions`. Set both before migrating.
    */
    'database' => [
        'connection' => env('LEDGER_DB_CONNECTION'),
        'table_prefix' => env('LEDGER_TABLE_PREFIX', ''),
    ],

    /*
    | Every ledger is its own hash chain. Name the ones your app posts to. A ledger's `genesis` is the
    | previous hash of its first transaction: leave it null for 64 zeros, or set the last head of a ledger
    | you're migrating from, so the new chain continues the old one.
    |
    | `decimals` says how many decimals a ledger's amounts have, in every currency: 9 for a ledger in nanos. Leave it
    | null for each currency's own minor unit. It's for displaying amounts and changes nothing stored.
    */
    'ledgers' => [
        'general' => [
            'genesis' => null,
            'decimals' => null,
        ],
    ],

    /*
    | weekly (ISO weeks, Monday to Sunday), monthly, quarterly, yearly or none. Periods are in UTC. A change
    | takes effect at the next period boundary. With `none` nothing closes, and the verifier checks from
    | the first entry.
    */
    'periods' => [
        'cadence' => env('LEDGER_PERIOD_CADENCE', 'monthly'),
        'close_grace_days' => (int) env('LEDGER_CLOSE_GRACE_DAYS', 5),
    ],

    /*
    | Transaction types that carry no state outside the ledger, so a plain mirror undoes them.
    | Reversals are always reversible.
    */
    'reversible_types' => [],

    /*
    | The model `ledger:reverse --actor=` looks up by key.
    */
    'actor_model' => env('LEDGER_ACTOR_MODEL', 'App\\Models\\User'),

    /*
    | An Ed25519 key, base64 encoded, from `php artisan ledger:keygen`. With a secret key, every period
    | close signs its heads. A host that only verifies needs the public key.
    */
    'signing' => [
        'secret_key' => env('LEDGER_SIGNING_SECRET_KEY'),
        'public_key' => env('LEDGER_SIGNING_PUBLIC_KEY'),

        // Keys that signed earlier periods, kept after a rotation so those signatures still verify. Each closed
        // period stores the ID of the key that signed it.
        'trusted_public_keys' => array_values(array_filter(explode(',', (string) env('LEDGER_SIGNING_TRUSTED_PUBLIC_KEYS', '')))),

        // The start date of the first period that must be signed, such as 2027-01-01. Null means every period once
        // there's a key. Set it if periods closed before you had one. A period that ends on or after this date must be signed.
        'required_from' => env('LEDGER_SIGNING_REQUIRED_FROM'),
    ],

    /*
    | Where signed period heads are written after a close. `disk` writes one JSON file per period to a
    | filesystem disk, ideally one you can't overwrite, such as an S3 bucket with object lock. Set the
    | driver to null to keep heads in the database only, or to a class that implements
    | Ikidnapmyself\DoubleEntryLedger\Anchors\Anchor.
    */
    'anchor' => [
        'driver' => env('LEDGER_ANCHOR_DRIVER'),
        'disk' => env('LEDGER_ANCHOR_DISK'),
        'path' => env('LEDGER_ANCHOR_PATH', 'ledger-heads'),
    ],

    /*
    | A class that implements Ikidnapmyself\DoubleEntryLedger\Fx\ExchangeRates. The ledger never converts
    | on its own, since each currency balances by itself. Reports that need one figure ask this source.
    */
    'exchange_rates' => null,

];
