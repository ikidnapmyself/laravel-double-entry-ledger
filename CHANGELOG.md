# Changelog

All notable changes to this package are listed here. It follows [Semantic Versioning](https://semver.org).

## 0.1.0 - unreleased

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
- A hash version on every transaction, so a later change of layout leaves older rows verifiable. This release writes version 2. Version 1 was used before the first release.
- A `TransactionPosted` event after the outermost commit.
- Key rotation: each closed period stores its signing key ID, and earlier public keys stay trusted.
- `Balances` for an account's balance and paginated history, without creating the account.
- Timestamps are stored and read as UTC whatever the app timezone is, so hashes verify on any worker.
- Imports of opening balances and the idempotency keys an earlier system used.
- A configurable connection and table prefix.
- A pluggable exchange-rate source.
- Commands: `ledger:verify`, `ledger:reverse`, `ledger:close-period`, `ledger:keygen`.
