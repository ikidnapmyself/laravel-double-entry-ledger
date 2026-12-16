# Laravel double-entry ledger, tamper-evident and multi-currency

[![CI](https://github.com/ikidnapmyself/laravel-double-entry-ledger/actions/workflows/ci.yml/badge.svg)](https://github.com/ikidnapmyself/laravel-double-entry-ledger/actions/workflows/ci.yml)

A double-entry ledger for Laravel. Every posting balances to zero in each currency, every ledger is a hash chain, corrections are reversals, and a verifier recomputes everything from the first entry. Periods can close on a cadence you pick, and each close can sign its chain heads with Ed25519 and anchor them outside the database.

- **Double entry.** A posting has two or more lines that sum to zero per currency. Amounts are signed integers in the currency's minor unit.
- **Multi-currency, no default.** Every account names an ISO 4217 currency when it's created. Each currency balances on its own. Exchange rates come from a source you plug in.
- **Append-only.** Transactions, entries, checkpoints and the audit log throw on update and delete. Every posting takes an idempotency key. A repeated key returns the original transaction.
- **Hash chain.** Each transaction stores the hash of the one before it in its ledger. `ledger:verify` recomputes every chain, every balance and every closed period.
- **Optional periods.** `weekly` (ISO weeks), `monthly`, `quarterly`, `yearly` or `none`. Periods never overlap or leave gaps.
- **Signed, anchored heads.** At a close, the last hash of every chain becomes the period's head. With a key, the head is signed. With an anchor, it's written to a disk you can't overwrite.
- **Concurrency-safe.** Writers lock the ledger head, then accounts in id order. The concurrency tests run on MySQL and PostgreSQL.

The ledger is tamper-evident: the database alone shows any edit that wasn't rewritten consistently through a chain and its head. A head that is signed and anchored outside the database also catches a consistent rewrite, so history up to it is provable to anyone holding it. The package helps with record-keeping rules such as GoBD or NF525. It doesn't make an app compliant with them on its own.

## Requirements

- PHP 8.4 or later with `ext-sodium`
- Laravel 13
- SQLite, MySQL 8 or PostgreSQL. Concurrent writers need MySQL or PostgreSQL.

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
use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;

$transaction = app(LedgerWriter::class)->post(new Grant($user, 1000));

LedgerAccount::query()
    ->where('owner_key', Accounts::ownerKey($user))
    ->where('code', 'wallet')
    ->where('currency', 'EUR')
    ->value('cached_balance'); // 1000

app(Verifier::class)->verify(); // []
```

```bash
php artisan ledger:verify
```

## Postings

`LedgerWriter::post()` is the only way rows get written. In one database transaction it:

1. finds or opens the current period, with a shared lock;
2. locks the ledger's head, which serializes writers on one ledger;
3. returns the original transaction if the idempotency key exists. The same key on another type or ledger throws `IdempotencyConflict`;
4. asks the posting for its lines, then locks every account in id order;
5. checks the lines: at least two, none zero, one ledger, zero per currency, and no account below 0 unless it allows that or the line overdraws it;
6. writes the transaction, its entries, the cached balances and the new head.

A posting can override `ref()` to link a model, `actor()` to record who asked, and `reason()`. Each refusal is its own exception under `Ikidnapmyself\DoubleEntryLedger\Exceptions`, all extending `LedgerException`.

`Accounts::system($code, $currency)` resolves an account the app holds. `Accounts::of($model, $code, $currency)` resolves one a model owns, through a polymorphic owner. Each is created on first use. An owner can hold the same code in several currencies.

`Wallet` builds the debit side of a posting from one account: `spend()` refuses to take it below 0, and `charge()` takes the full amount and marks the line as an overdraw.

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

To keep a copy outside the database, point the anchor at a filesystem disk:

```dotenv
LEDGER_ANCHOR_DRIVER=disk
LEDGER_ANCHOR_DISK=ledger-heads
```

After each close, the period's heads, signature and public key go to one JSON file per period on that disk. The anchor never overwrites a file. Use a disk that can't be rewritten, such as an S3 bucket with object lock. If the write fails, the period stays closed and the next `ledger:close-period` retries it. To anchor somewhere else, set the driver to a class that implements `Ikidnapmyself\DoubleEntryLedger\Anchors\Anchor`.

Anyone holding an anchored file can check it with the public key alone:

```php
use Ikidnapmyself\DoubleEntryLedger\Signing\SignedHead;

$head = json_decode(file_get_contents($path), true);
$message = SignedHead::messageFor($head['period_id'], $head['starts_on'], $head['ends_on'], $head['heads']);

sodium_crypto_sign_verify_detached(base64_decode($head['signature']), $message, base64_decode($head['public_key']));
```

## Verification

`ledger:verify` and `Verifier::verify()` check, in one database snapshot:

- every ledger chain and the audit chain from genesis: gapless sequence numbers, each previous hash, each hash against its contents, and the stored head;
- each transaction: two or more entries, one ledger, one period, zero per currency;
- periods follow each other without gaps or overlap;
- cached balances against the entries, accounts below 0, and each ledger at zero per currency;
- closed periods: their close record, signature, balance checkpoints and published heads, and nothing written into them after the close.

Failures come back as a list of sentences, are logged as critical, and are written to the audit log when it still accepts writes.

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

## Reports

`LedgerOverview` returns plain arrays for an admin page: system accounts, the lowest accounts of a code, totals per currency, paginated transactions, activity per day and currency, periods and the audit log. `Comparison::previous($cadence, $from, $to)` gives the same span one cadence unit earlier.

## Testing

```bash
composer test
DB_CONNECTION=mysql DB_DATABASE=ledger_test DB_USERNAME=root composer test
```

The concurrency tests fork processes and are skipped on SQLite.

## License

MIT
