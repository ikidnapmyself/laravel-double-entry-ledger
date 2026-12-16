# laravel-double-entry-ledger

Composer package `ikidnapmyself/laravel-double-entry-ledger`, MIT. A double-entry, multi-currency ledger for Laravel, with a hash chain, optional period close and a verifier.

## What this package is

- One of three sibling packages, each in its own repo under `ikidnapmyself`:
  - `laravel-double-entry-ledger`: this one. It has no AI dependency.
  - `laravel-ai-cost-tracker`: records, prices, caps and reconciles AI calls. It has no ledger dependency.
  - `laravel-ai-billing`: the bridge. It requires both and charges end users through ledger holds and postings.
- The siblings are cloned next to each other under `~/Projects/`. During development, require them with Composer `path` repositories (`../laravel-ai-cost-tracker`), never with copied code.
- This package must not reference AI or any app concept.

## Decisions already made

- **Currency agnostic.** Every account needs an ISO 4217 currency when it's created. There's no default currency and nothing hardcoded. Each currency balances to zero on its own. FX rates come from a source the adopter plugs in.
- **Periods are optional.** The cadence is a config value: `weekly` (ISO weeks), `monthly`, `quarterly`, `yearly` or `none`. A cadence change only takes effect at the next period boundary. Periods never overlap or leave gaps. With `none`, there's no period close, and the verifier checks from the first entry.
- **The hash chain:** every entry stores the hash of the entry before it in its ledger. At period close, the last hash becomes the period's head. The head is signed and can be anchored outside the system, with one anchor target to start.
- **Append-only:** corrections are reversals and never edits. Every posting takes an idempotency key.
- **Concurrency:** ledger rows are locked in a fixed order. The concurrency test must pass on MySQL and PostgreSQL.

## Wording

- Call it "tamper-evident". Only a signed, anchored head may be called "provable".
- Never claim compliance with GoBD, NF525 or any audit standard. At most it "helps with" them.
- Packagist keywords: `double-entry, ledger, accounting, multi-currency, hash-chain, tamper-evident, audit, laravel`.
- The README's first heading repeats the search phrase, for example: "Laravel double-entry ledger, tamper-evident and multi-currency".

## Stack and checks

- PHP ^8.4, Laravel 13 (`illuminate/*`). Tests use Pest and Orchestra Testbench.
- CI runs the tests on SQLite, MySQL and PostgreSQL.
- Follow semver strictly. `laravel-ai-billing` pins this package by version.

## Git

- Work on `feat/…` or `fix/…` branches and open PRs with `gh pr create`. Never push to `main`, and never merge without the owner's go-ahead.
