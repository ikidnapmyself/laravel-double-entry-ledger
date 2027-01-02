# Laravel double-entry ledger, tamper-evident and multi-currency

[![CI](https://github.com/ikidnapmyself/laravel-double-entry-ledger/actions/workflows/ci.yml/badge.svg)](https://github.com/ikidnapmyself/laravel-double-entry-ledger/actions/workflows/ci.yml)

**[See it work on the website →](https://ikidnapmyself.github.io/laravel-double-entry-ledger/)** Watch one month of postings, or edit an old entry in the browser and see the verifier catch it.

A double-entry ledger for Laravel. Every posting balances to zero in each currency, every ledger is a hash chain, corrections are reversals, and a verifier recomputes everything from the first entry. Periods can close on a cadence you pick, and each close can sign its chain heads with Ed25519 and anchor them outside the database.

- **Double entry.** A posting has two or more lines that sum to zero per currency. Amounts are signed integers in the currency's minor unit.
- **Multi-currency, no default.** Every account names an ISO 4217 currency when it's created. Each currency balances on its own. Exchange rates come from a source you plug in.
- **Append-only.** Transactions, entries, checkpoints, imported keys and the audit log throw on update and delete, one row at a time or in bulk. Every posting takes an idempotency key. A repeated key returns the original transaction.
- **Hash chain.** Each transaction stores the hash of the one before it in its ledger. `ledger:verify` recomputes every chain, every balance and every closed period, in full or from the last close.
- **Optional periods.** `weekly` (ISO weeks), `monthly`, `quarterly`, `yearly` or `none`. Periods never overlap or leave gaps.
- **Signed, anchored heads.** At a close, the last hash of every chain becomes the period's head. With a key, the head is signed. With an anchor, it's written to a disk you can't overwrite.
- **Concurrency-safe.** Writers lock the ledger head, then accounts in id order. The concurrency tests run on MySQL and PostgreSQL.

The ledger is tamper-evident: the database alone shows any edit that wasn't rewritten consistently through a chain and its head. A head that is signed and anchored outside the database also catches a consistent rewrite, so history up to it is provable to anyone holding it. The package helps with record-keeping rules such as GoBD or NF525. It doesn't make an app compliant with them on its own.

## Requirements

- PHP 8.4 or later with `ext-sodium`
- Laravel 13
- SQLite, MySQL 8.0.17 or later, or PostgreSQL. Concurrent writers need MySQL or PostgreSQL.

## Quick start

```bash
composer require ikidnapmyself/laravel-double-entry-ledger
php artisan vendor:publish --tag=ledger-config
php artisan migrate
```

The published `config/ledger.php` defines one ledger, `general`. Name your own there.

A posting is a class. This one grants credit to a user from an issuance account that may go negative:

```php
namespace App\Ledger;

use App\Models\User;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Postings\Posting;

final class Grant extends Posting
{
    public function __construct(private User $user, private int $cents) {}

    public function ledger(): string
    {
        return 'general';
    }

    public function type(): string
    {
        return 'grant';
    }

    public function idempotencyKey(): string
    {
        return "grant:{$this->user->id}";
    }

    public function lines(Accounts $accounts): array
    {
        return [
            new Line($accounts->system('issuance', 'EUR', allowsNegative: true), -$this->cents),
            new Line($accounts->of($this->user, 'wallet', 'EUR'), $this->cents),
        ];
    }
}
```

Post it, read the balance, and verify:

```php
use App\Ledger\Grant;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Balances;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;

$transaction = app(LedgerWriter::class)->post(new Grant($user, 1000));

app(Balances::class)->balance('general', 'wallet', 'EUR', $user); // 1000

app(Verifier::class)->verify(); // []
```

```bash
php artisan ledger:verify
```

## Postings

`LedgerWriter::post()` is the only way rows get written. In one database transaction it:

1. finds or opens the current period, with a shared lock;
2. locks the ledger's head, which serializes writers on one ledger;
3. moves the time and period up to the last transaction's if they're behind it;
4. returns the original transaction if the idempotency key exists, or was imported. The same key on another type or ledger, or with another fingerprint, throws `IdempotencyConflict`. A new key throws `ClosedPeriod` if the period is closed;
5. asks the posting for its lines, then locks every account in id order;
6. checks the lines: at least two, none zero, one ledger, zero per currency, and no account taken below 0, or further below, unless it allows that or the line overdraws it. Raising a negative balance is always allowed;
7. writes the transaction, its entries, the cached balances and the new head.

If a database transaction of your own writes more than once, lock its ledgers first:

```php
DB::transaction(function () use ($writer, $owners, $account, $user, $posting) {
    $writer->lock('general', 'cost'); // every ledger this transaction writes to

    $owners->replace($account, $user, 'merged accounts');
    $writer->post($posting);
});
```

Everything after `lock()` goes into one period. If that period ends meanwhile, a later posting takes the time of the lock, or of the ledger's last posting if that's newer. If the transaction closes the period itself, later postings go into the next one. Without `lock()`, each posting goes by the clock. Such a transaction can deadlock with another writer, at the end of a period or when it writes to several ledgers, and the database then rolls one of them back.

Close earlier periods before calling `lock()`. Closing a period earlier than the transaction's pinned period after `lock()` throws `LogicException`, rather than waiting for a writer in that period that may be waiting for a ledger head you hold. Closing the pinned period itself is still allowed.

A key belongs to one ledger. If two transactions claim the same key on different ledgers at once, one of them fails with `IdempotencyConflict`. If each already holds a key that the other claims next, the database ends one of them with a deadlock error instead. Either way the other one commits, and no key is used twice.

A posting can override `ref()` to link a model, `actor()` to record who asked, and `reason()`.

`metadata()` returns an array that is stored on the transaction and hashed with it, so the verifier catches an edit to it. Values are strings, integers, booleans, null or arrays of them. Floats are refused, because databases can write them back in another form. Maps with only integer keys are also refused: MySQL re-sorts object keys and can hand one back as a list. Use a string key in the map, or a list. Audit payloads follow the same rules.

`fingerprint()` says what the idempotency key was used for, such as a hash of the request. It's stored and hashed. A repeated key with another fingerprint throws `IdempotencyConflict`. Without one, a repeated key returns the original as before. Keep amounts out of the fingerprint when `lines()` computes them under the lock.

Once the outermost database transaction around a new posting commits, the writer dispatches `Ikidnapmyself\DoubleEntryLedger\Events\TransactionPosted`. A rollback or a repeated key dispatches nothing.

Each refusal is its own exception under `Ikidnapmyself\DoubleEntryLedger\Exceptions`, all extending `LedgerException`.

`Accounts::system($code, $currency)` resolves an account the app holds. `Accounts::of($model, $code, $currency)` resolves one a model owns, through a polymorphic owner. Each is created on first use. The owner must be saved first. An owner can hold the same code in several currencies.

`Wallet` builds the debit side of a posting from one account: `spend()` refuses to take it below 0, and `charge()` takes the full amount and marks the line as an overdraw.

### Replacing an owner

Every posting hashes its accounts' ledger, code, owner, currency and negative balance rule, so an edit to an account in the database fails verification. To give an account to another model, or to erase who owned it, use `AccountOwners`:

```php
use Ikidnapmyself\DoubleEntryLedger\Accounts\AccountOwners;

app(AccountOwners::class)->replace($account, $otherUser, 'merged accounts', $admin);
app(AccountOwners::class)->replace($account, 'erased:8f2c', 'erasure request', $admin); // a key of your own, no model
```

It records the reason, the actor and a digest of the account before and after in the audit log. The old owner's key isn't in that record, but someone who guesses the key can confirm it against the digest, and your postings may still name the owner in their reference, actor or idempotency key. Changing an owner's morph type in the database counts as a replacement too. An owner that already holds the same code and currency throws `OwnerConflict`.

## Reading balances

`Balances` reads an account by ledger, code, currency and owner, and never creates one. Leave the owner out for a system account.

```php
use Ikidnapmyself\DoubleEntryLedger\Accounts\Balances;

$balances = app(Balances::class);

$balances->balance('general', 'wallet', 'EUR', $user);        // 0 if the account doesn't exist yet
$balances->balance('general', 'revenue', 'EUR');               // a system account
$balances->account('general', 'wallet', 'EUR', $user);        // the LedgerAccount, or null
$balances->history('general', 'wallet', 'EUR', $user, perPage: 25, page: 1); // entries, newest first, each with its transaction
```

## Reversals

Corrections are reversals, never edits. List the types that carry no state outside the ledger in `ledger.reversible_types`, then:

```php
app(Reversals::class)->reverse($transaction, 'granted by mistake', $admin);
```

```bash
php artisan ledger:reverse {transaction-id} --reason="granted by mistake" --actor={admin-id}
```

The reversal mirrors every entry, links to the original, is posted once per original, and is written to the audit log. Reversing a reversal applies the original again.

## Periods

Set `ledger.periods.cadence` (or `LEDGER_PERIOD_CADENCE`). Periods are in UTC.

| Cadence | A period runs |
| --- | --- |
| `weekly` | Monday to Sunday, ISO weeks |
| `monthly` | a calendar month |
| `quarterly` | a calendar quarter |
| `yearly` | a calendar year |
| `none` | from the first posting with no end. Nothing closes, and the verifier checks from the first entry |

A cadence change takes effect at the next period boundary. The open period keeps its end. The next one starts the day after and ends where the new cadence ends the unit it starts in. Going from monthly to quarterly in February gives a period from 1 March to 31 March, then whole quarters. Switching from `none` to a cadence ends the open period with the unit of the new cadence that holds today.

Schedule the close:

```php
Schedule::command('ledger:verify')->dailyAt('01:00');
Schedule::command('ledger:close-period')->dailyAt('02:00')->withoutOverlapping();
```

`ledger:close-period` closes every period that ended more than `ledger.periods.close_grace_days` ago, oldest first. A close runs the verifier and stops on any failure. Then it writes a balance checkpoint per account, stores the head of every chain, signs them, and records the close in the audit log. Postings into a closed period throw `ClosedPeriod`.

## Signing and anchoring heads

```bash
php artisan ledger:keygen
```

Put the secret key in `LEDGER_SIGNING_SECRET_KEY`. Every close then signs the period's heads with Ed25519. Keep the secret key out of the database and its backups. A host that only verifies needs `LEDGER_SIGNING_PUBLIC_KEY`.

Each closed period stores the ID of the key that signed it, and the ID is part of the signed message. To rotate, put the new secret key in `LEDGER_SIGNING_SECRET_KEY`, and the old public key in `LEDGER_SIGNING_TRUSTED_PUBLIC_KEYS`, which takes a comma-separated list. Earlier periods then verify against the old key, and new closes sign with the new one. A period signed by a key that's no longer trusted fails verification.

Once a key is configured, every closed period must be signed, so a signature removed from the database fails verification. If periods closed before you had a key, name the first one that was signed by its start date. Every period that ends on or after that date must then be signed:

```dotenv
LEDGER_SIGNING_REQUIRED_FROM=2027-01-01
```

A host that has only the public key refuses to close a period that must be signed.

That date is compared with dates in the database. Until the next period exists, someone who can rewrite the database can move the only signed period to before the date, strip its signature and rebuild the audit log's hashes, and verification passes. Once the next period exists, the move leaves a gap and fails. A head anchored outside the database still shows it, so compare the period with its anchored file.

To keep a copy outside the database, point the anchor at a filesystem disk:

```dotenv
LEDGER_ANCHOR_DRIVER=disk
LEDGER_ANCHOR_DISK=ledger-heads
```

After each close, the period's heads, signature and public key go to one JSON file per period on that disk. The anchor never overwrites a file. Use a disk that can't be rewritten, such as an S3 bucket with object lock. If the write fails, the period stays closed and the next `ledger:close-period` retries it, even when that run can't close another period. To anchor somewhere else, set the driver to a class that implements `Ikidnapmyself\DoubleEntryLedger\Anchors\Anchor`.

Anyone holding an anchored file can check it with your public key. Publish the key somewhere else, such as your website, and check against that copy. The file holds a `public_key` too, but whoever replaces the file can replace that key with their own.

```php
use Ikidnapmyself\DoubleEntryLedger\Signing\SignedHead;

$publicKey = '…'; // the copy you published, never $head['public_key']
$head = json_decode(file_get_contents($path), true);
$message = SignedHead::messageFor($head['period_id'], $head['starts_on'], $head['ends_on'], $head['heads'], $head['key_id']);

sodium_crypto_sign_verify_detached(base64_decode($head['signature']), $message, base64_decode($publicKey));
```

## Verification

`ledger:verify` and `Verifier::verify()` check, in one repeatable-read snapshot (called inside your own transaction, they use its isolation level):

- every ledger chain and the audit chain from genesis: gapless sequence numbers, each previous hash, each hash against its contents, and the stored head;
- each transaction: two or more entries, one ledger, one period, zero per currency;
- periods follow each other without gaps or overlap;
- cached balances against the entries, and each ledger at zero per currency;
- each ledger replayed in order: no transaction takes an account below 0, or further below, unless the account allows it or its lines overdraw;
- closed periods: one close record each, signature and signing key, balance checkpoints and published heads, and nothing written into them after the close, whatever time it claims. A period with a close record must still be closed;
- accounts against the owner, code, currency and negative balance rule their postings were hashed with, following every recorded owner replacement;
- imported idempotency keys against the digest in their import's hashed metadata.

On a long history, `ledger:verify --since-last-close` and `Verifier::verifySinceLastClose()` start each chain at the head the last closed period stored, and each balance at that period's checkpoint. They check that the stored head still matches its row, and recompute everything after it. If an owner was replaced before the close, the audit chain is recomputed from the first replacement on. Other history before the close isn't, so keep running the full verify now and then. Without a closed period, both run the full verify.

Failures come back as a list of sentences, are logged as critical, and are written to the audit log when it still accepts writes.

Every run, from a command, a period close or your own code, also dispatches `Ikidnapmyself\DoubleEntryLedger\Events\LedgerVerified`, whether it passed or failed. Listen for it to send an alert, or to notice that no check ran:

```php
use Ikidnapmyself\DoubleEntryLedger\Events\LedgerVerified;

Event::listen(function (LedgerVerified $event): void {
    if (! $event->passed()) {
        // $event->failures lists them. $event->sinceLastClose tells a shorter check from a full one.
    }
});
```

A period close verifies before it closes, so a pass doesn't mean the period closed. An exception from a listener is reported, and the result is still returned.

### Hash versions

Rows are permanent, so each transaction stores the version of the layout it was hashed with in `hash_version`. If the layout changes in a later release, new transactions get the next version and the verifier still checks older ones with theirs. The version belongs to the package: every app on one release writes the same one.

This release writes version 2 for transactions and version 1 for the audit log. Version 2 adds each account's identity to its entry. Version 1 postings don't cover who owns their accounts, so an account is protected from its first version 2 posting on. Once a ledger has a posting made more than a day after its first version 2 one, every version 1 posting from there on fails verification, whatever time it claims. The day leaves room for servers and queue workers that are still on the earlier release during a deploy.

Entries are sorted by account, amount and `overdraws`, so two entries that differ only in that flag always hash in the same order.

To recompute a hash outside PHP, take the SHA-256 of `prev_hash` followed by this object as JSON, with keys sorted at every depth, no whitespace, and slashes and Unicode unescaped:

- `v`, `ledger`, `seq`, `type`, `idempotency_key`, `period_id`, `ref_type`, `ref_id`, `reverses_id`, `reason`, `actor_type`, `actor_id`, `metadata` and `fingerprint`, with `null` for an empty column. `v` is `hash_version`;
- `created_at` in UTC to the microsecond, such as `2026-12-28T17:45:13.000000`;
- `entries`, a list of `account` (the account's id), `amount` and `overdraws` (a boolean), in the order above. In version 2 each also has `identity`: the SHA-256 of an object with the account's `ledger`, `code`, `owner_key`, `owner_type`, `owner_id`, `currency` and `allows_negative` (a boolean), written as JSON the same way. If the account's owner was replaced later, use the `from` of the first `account.owner_replaced` audit record whose `seq` is at or above the posting's.

## Exchange rates

Each currency balances by itself, so the ledger never converts. Reports that need one figure can ask a source you plug in:

```php
// config/ledger.php
'exchange_rates' => App\Ledger\CentralBankRates::class, // implements Ikidnapmyself\DoubleEntryLedger\Fx\ExchangeRates
```

`app(ExchangeRates::class)->rate('EUR', 'USD', $date)` returns a numeric string or null. Without a source, only a currency against itself has a rate.

## Continuing an existing ledger

To move from another ledger without rewriting its history, set the new ledger's genesis to the last head of the old chain:

```php
'ledgers' => [
    'credit' => ['genesis' => '3f5a…'], // 64 hex characters
],
```

The first transaction then chains onto it, and anyone holding the old head can follow the history across both.

To move an app that kept balances some other way, import its opening balances along with the idempotency keys it already used. Posting one of those keys again returns the import and posts nothing, so an old grant can't be paid twice:

```php
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Postings\Importer;

app(Importer::class)->import('general', 'import:2026-12', fn (Accounts $accounts): array => [
    new Line($accounts->system('opening', 'EUR', allowsNegative: true), -1500),
    new Line($accounts->of($ann, 'wallet', 'EUR'), 1000),
    new Line($accounts->of($bob, 'wallet', 'EUR'), 500),
], usedKeys: [
    ['key' => "grant:{$ann->id}", 'type' => 'grant'],
    ['key' => "grant:{$bob->id}", 'type' => 'grant', 'fingerprint' => 'optional'],
], reason: 'moved from the old billing tables');
```

The import is one posting of type `opening_balance`, balanced like any other. Its hashed metadata holds the count and a SHA-256 digest of the used keys, so the verifier catches a key added, removed or changed later. Running the same import again returns it. A used key that's already posted or imported throws `IdempotencyConflict`, and nothing is written.

If your postings set a `fingerprint()`, import each used key with the fingerprint its posting would have. A key imported without one throws `IdempotencyConflict` when a posting with a fingerprint repeats it.

## Database

The ledger uses the default connection and tables named `ledger_*`. Before migrating, you can move it:

```dotenv
LEDGER_DB_CONNECTION=accounting   # every model, transaction and the migration use it
LEDGER_TABLE_PREFIX=acct_         # acct_ledger_transactions, acct_ledger_entries, …
```

On MySQL and MariaDB, owner keys and idempotency keys use a binary collation, so values that differ only in case, accents or trailing spaces stay apart. SQLite and PostgreSQL already compare them that way. Ledger names and account codes keep the connection's collation, so spell each one the same way everywhere.

The prefix keeps the package's tables apart from an app's own `ledger_*` tables. Foreign keys and joins follow it.

## Reports

`LedgerOverview` returns plain arrays for an admin page: system accounts, the lowest accounts of a code, totals per ledger and currency, paginated transactions, activity per day, ledger and currency, periods and the audit log. `Comparison::previous($cadence, $from, $to)` gives the same span one cadence unit earlier.

Amounts are in the currency's minor unit, unless you keep a ledger in a finer one, such as nanos. Say so in the config, so the page that shows its amounts can ask:

```php
'ledgers' => [
    'general' => ['genesis' => null],
    'costs' => ['genesis' => null, 'decimals' => 9],
],
```

`app(Ledgers::class)->decimals('costs')` returns 9, for every currency in that ledger. Without the setting it returns null, which means each currency's own minor unit: 2 decimals for EUR and none for JPY. It's for display only, so it changes nothing stored or hashed.

Reports never add up two ledgers. `lowest()` sorts accounts of all ledgers together, so pass it a `ledger` if they count in different units.

## Testing

```bash
composer test
DB_CONNECTION=mysql DB_DATABASE=ledger_test DB_USERNAME=root composer test
```

The concurrency tests fork processes and are skipped on SQLite.

## License

MIT
