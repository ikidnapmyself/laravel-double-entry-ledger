# Changelog

All notable changes to this package are listed here. It follows [Semantic Versioning](https://semver.org).

## 0.5.0 - unreleased

### Upgrading

Composer's `^0.4` doesn't install this release, so require `^0.5`. Then run `php artisan migrate` before the new code posts anything, because it uses the new `ledger_idempotency_keys` and `ledger_locks` tables. If you published the migrations, publish them again first. The migration only creates those tables, so 0.4.0 keeps working after it. Existing rows and their hashes don't change.

Restart every server and queue worker before you run an import. A posting from 0.4.0 doesn't reserve its key.

If you ran an import on PostgreSQL while the app was posting, check that no key was used twice. This should return nothing:

```sql
SELECT t.idempotency_key, t.ledger, k.ledger AS imported_to
FROM ledger_transactions t
JOIN ledger_imported_keys k ON k.idempotency_key = t.idempotency_key;
```

### Fixed

- On PostgreSQL, an import and a posting on another ledger could both use one idempotency key when they ran at the same time. Both now reserve their keys in one table.
- Two postings that raced for one key on different ledgers ended in a database exception. The second now throws `IdempotencyConflict`.
- On MySQL, a posting that waited for an import with its key ended in a `TypeError`. It now returns the import.
- After `LedgerWriter::lock()`, a listener that ran after the commit could post into the period of the transaction before it.
- A posting from a server with a slow clock could deadlock with a writer that opened the next period.

## 0.4.0 - 2027-01-02

### Upgrading

Composer's `^0.3` doesn't install this release, so require `^0.4`. There's no migration, and existing rows and their hashes don't change.

Two reports return another shape, because they added up ledgers that count one currency in different units:

- `LedgerOverview::activity()` keys `volume` by ledger and then currency, and each `daily` row has a `ledger`. A day has one row per ledger and currency.
- `LedgerOverview::totals()` keys `totals` by ledger and then currency.

So `$activity['volume']['EUR']` is now `$activity['volume']['general']['EUR']`.

If you create the `Verifier` yourself, pass it the event dispatcher as its last argument.

### Added

- `LedgerVerified` is dispatched after every verification, passed or failed.
- A ledger's optional `decimals` setting says how many decimals its amounts have, and `Ledgers::decimals()` reads it.
- `LedgerOverview::lowest()` takes a ledger.

### Fixed

- `LedgerOverview::activity()` and `totals()` added up amounts of different ledgers, even when one was in cents and another in nanos.

## 0.3.0 - 2027-01-01

### Upgrading

Composer's `^0.2` doesn't install this release, so require `^0.3`. Coming from 0.1.0, follow the 0.2.0 notes below as well.

This release adds no migration, and existing rows and their hashes don't change. New postings use hash version 2, which 0.2.0 can't read, so **you can't go back to 0.2.0 after the first posting**.

- Restart every server and queue worker within a day. A posting from 0.2.0 more than a day after a ledger's first version 2 posting fails verification for good.
- If your app updates `ledger_accounts` itself, such as to erase or merge owners or to rename a morph type, use `AccountOwners::replace()` instead. A direct update now fails verification once the account has a version 2 posting.
- Accounts are protected from their first version 2 posting on. Changes made before it can't be detected.

Run `ledger:verify` right after the upgrade and before the next close, because it now reports things it used to miss. These setups need a change:

- If you have a signing key and some periods closed before you did, set `LEDGER_SIGNING_REQUIRED_FROM` to the start date of the first signed period. Without it, those periods fail verification and nothing closes. If you published the config, add `signing.required_from` to it.
- A host with only the public key now refuses to close periods. Close them where the secret key is.
- If a ledger's name holds a dot and you set its `genesis`, the setting was ignored and the chain started from zeros. Set it to null to keep that chain valid.
- Bulk updates and deletes through the append-only models throw `AppendOnlyViolation`.
- If you check anchored files as the README showed, use a copy of the public key from outside the file.

### Added

- `AccountOwners::replace()` gives an account another owner and records it in the audit log.
- `LedgerWriter::lock()` locks the ledgers that a transaction of your own writes to. Use it when a transaction writes more than once, because without it that can deadlock at the end of a period or across ledgers. Everything after it goes into one period.
- `signing.required_from` names the first period that must be signed.

### Fixed

- An account's owner, code, currency or negative balance rule could be changed in the database without the verifier noticing. Postings now hash them.
- A closed period set back to open in the database could be rewritten, closed and signed again. The verifier now compares every period with its close record, and a period closes only once.
- A transaction added to a closed period with a backdated time went unnoticed.
- A signature removed from a period and its close record went unnoticed, even with a key configured.
- A row with an unknown hash version, or heads of the wrong type, stopped the verifier with an exception. They're now reported like any other failure.
- A head could be removed from an unsigned period and its close record without the verifier noticing.
- The stored head of a ledger that was empty at a close could be changed without the verifier noticing. `--since-last-close` failed when its `genesis` was set after that close.
- The README checked an anchored file with the key inside that file, which proves nothing if the whole file was replaced.
- Updates and deletes through a query on an append-only model skipped the append-only check.
- The `genesis` of a ledger with a dot in its name was ignored.
- `LedgerOverview::activity()` missed postings in the last second of the span.

## 0.2.0 - 2027-01-01

### Upgrading

Composer's `^0.1` doesn't install this release, so require `^0.2`. Then run `php artisan migrate`. If you published the migrations, publish them again first. Existing rows and their hashes don't change. SQLite and PostgreSQL skip the new migration.

On MySQL and MariaDB, check these first:

- MySQL must be 8.0.17 or later.
- The migration rebuilds the accounts, transactions and imported keys tables, and writes wait while it does. Plan for it on a large ledger.
- A foreign key from your own tables onto `idempotency_key` stops the migration. Drop it first. To add it back, give your column the same collation.
- A join from a `utf8mb4_bin` column onto an owner key or idempotency key now needs an explicit `COLLATE`.
- A retry must send its idempotency key in the same case. `Order-1` and `order-1` are now two postings.

### Fixed

- MySQL and MariaDB treated owner keys and idempotency keys that differ only in case or accents as the same one.
- An import could accept a key that a concurrent posting had just used, which counted it twice on MySQL.
- Owners that weren't saved yet shared one account. They're now refused.
- Empty idempotency keys and types are refused. A second posting with an empty key used to be dropped.
- Postings that race at a period boundary, or come from a server with a slow clock, no longer land in a period behind the chain. They move to the last transaction's period and take its time. Other postings keep their own time.
- East of UTC, postings on a period's last day went into the next period. Rows already posted keep their period.
- The verifier no longer fails on a closed period with more than 65,535 accounts.
- Verifying, closing and reversing work when the app enforces a morph map.
- `ledger:close-period` anchors closed periods even when a later one fails verification.

## 0.1.0 - 2026-12-28

First release, extracted from the ledger of an existing Laravel app.

- Double-entry writer with idempotency keys, per-currency balancing and row locks in a fixed order.
- Ledgers named in config, each a hash chain with a configurable genesis.
- Accounts with a required ISO 4217 currency and polymorphic owners.
- Append-only transactions, entries, checkpoints and audit log.
- Reversals with a reason, posted once per original and written to the audit log.
- Periods on a weekly, monthly, quarterly, yearly or no cadence, without gaps or overlap.
- Period close with balance checkpoints, chain heads, Ed25519 signatures and a disk anchor.
- A verifier for chains, balances, periods, checkpoints, signatures and published heads, in full or from the last close.
- Metadata and an optional idempotency fingerprint on every posting, both hashed.
- A hash version on every transaction, so a later change of layout leaves older rows verifiable. This release writes version 1.
- A `TransactionPosted` event after the outermost commit.
- Key rotation: each closed period stores its signing key ID, and earlier public keys stay trusted.
- `Balances` for an account's balance and paginated history, without creating the account.
- Timestamps are stored and read as UTC whatever the app timezone is, so hashes verify on any worker.
- Imports of opening balances and the idempotency keys an earlier system used.
- A configurable connection and table prefix.
- A pluggable exchange-rate source.
- Commands: `ledger:verify`, `ledger:reverse`, `ledger:close-period`, `ledger:keygen`.
