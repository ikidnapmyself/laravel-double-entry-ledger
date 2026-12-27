<?php

use Ikidnapmyself\DoubleEntryLedger\Accounts\Accounts;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Line;
use Ikidnapmyself\DoubleEntryLedger\Accounts\Wallet;
use Ikidnapmyself\DoubleEntryLedger\Chain\Chain;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\AppendOnlyViolation;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\ClosedPeriod;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\IdempotencyConflict;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\InsufficientBalance;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\InvalidCurrency;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\UnbalancedPosting;
use Ikidnapmyself\DoubleEntryLedger\Exceptions\UnknownLedger;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerAccount;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerHead;
use Ikidnapmyself\DoubleEntryLedger\Models\LedgerTransaction;
use Ikidnapmyself\DoubleEntryLedger\Periods\Periods;
use Ikidnapmyself\DoubleEntryLedger\Periods\PeriodStatus;
use Ikidnapmyself\DoubleEntryLedger\Postings\LedgerWriter;
use Ikidnapmyself\DoubleEntryLedger\Postings\Posting;
use Ikidnapmyself\DoubleEntryLedger\Tests\Support\FakePosting;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

it('writes a balanced posting as the next link of the chain', function () {
    $first = postGrant('ann', 500, 'a');
    $second = postGrant('ann', 300, 'b');

    expect($first->seq)->toBe(1)
        ->and($first->prev_hash)->toBe(Chain::GENESIS)
        ->and($first->hash_version)->toBe(Chain::TRANSACTION_VERSION)
        ->and($second->seq)->toBe(2)
        ->and($second->prev_hash)->toBe($first->hash)
        ->and(LedgerHead::query()->findOrFail('credit')->hash)->toBe($second->hash)
        ->and(balanceOf('ann'))->toBe(800)
        ->and(balanceOf('system', 'system.issuance'))->toBe(-800);
});

it('returns the original transaction for a repeated key', function () {
    $first = postGrant('ann', 500, 'same');
    $again = postGrant('ann', 999, 'same');

    expect($again->id)->toBe($first->id)
        ->and($again->wasRecentlyCreated)->toBeFalse()
        ->and(LedgerTransaction::query()->count())->toBe(1)
        ->and(balanceOf('ann'))->toBe(500);
});

it('refuses a repeated key from a different posting type', function () {
    postGrant('ann', 500, 'same');

    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1],
    ], 'same', type: 'other'));
})->throws(IdempotencyConflict::class);

it('hashes the transaction as it reads back from the database', function () {
    $posted = postGrant('ann', 500, 'a');

    $transaction = LedgerTransaction::query()->with('entries')->findOrFail($posted->id);

    expect(Chain::hash($transaction->prev_hash, $transaction->canonical($transaction->canonicalEntries())))->toBe($transaction->hash);
});

it('stores the actor and the reference with string keys, so the hash survives the round trip', function () {
    $ann = actor('ann');
    $posting = new class($ann) extends Posting
    {
        public function __construct(private Model $who) {}

        public function ledger(): string
        {
            return 'credit';
        }

        public function type(): string
        {
            return 'grant';
        }

        public function idempotencyKey(): string
        {
            return 'with-actor';
        }

        public function actor(): Model
        {
            return $this->who;
        }

        public function ref(): Model
        {
            return $this->who;
        }

        public function lines(Accounts $accounts): array
        {
            return [new Line($accounts->system('system.issuance', 'EUR', true), -5), new Line($accounts->of($this->who, 'wallet', 'EUR'), 5)];
        }
    };

    $transaction = app(LedgerWriter::class)->post($posting)->fresh();

    expect($transaction->actor_type)->toBe('actor')
        ->and($transaction->actor_id)->toBe((string) $ann->id)
        ->and($transaction->ref->is($ann))->toBeTrue()
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('rejects a posting that breaks a rule and writes nothing', function (array $lines, string $exception, string $message) {
    expect(fn () => app(LedgerWriter::class)->post(new FakePosting($lines)))->toThrow($exception, $message)
        ->and(LedgerTransaction::query()->count())->toBe(0);
})->with([
    'unbalanced' => [[
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -100],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 90],
    ], UnbalancedPosting::class, 'Posting lines must sum to zero per currency.'],
    'balanced across currencies only' => [[
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -100, 'currency' => 'EUR'],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 100, 'currency' => 'USD'],
    ], UnbalancedPosting::class, 'Posting lines must sum to zero per currency.'],
    'one line' => [[
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 100],
    ], UnbalancedPosting::class, 'A posting needs at least two lines.'],
    'zero line' => [[
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -100],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 100],
        ['code' => 'wallet', 'owner' => 'bob', 'amount' => 0],
    ], UnbalancedPosting::class, 'Posting lines must not be zero.'],
    'two ledgers' => [[
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -100],
        ['code' => 'expense', 'owner' => 'system', 'amount' => 100, 'ledger' => 'cost'],
    ], UnbalancedPosting::class, 'A posting touches one ledger only.'],
    'overdraft' => [[
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => -100],
        ['code' => 'revenue', 'owner' => 'system', 'amount' => 100],
    ], InsufficientBalance::class, 'Account wallet would go negative.'],
]);

it('balances each currency on its own in one posting', function () {
    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -100, 'currency' => 'EUR'],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 100, 'currency' => 'EUR'],
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -2500, 'currency' => 'JPY'],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 2500, 'currency' => 'JPY'],
    ], 'two-currencies'));

    expect(balanceOf('ann'))->toBe(100)
        ->and(balanceOf('ann', currency: 'JPY'))->toBe(2500)
        ->and(LedgerAccount::query()->where('owner_key', ownerKey('ann'))->count())->toBe(2)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('requires a currency code on every account, with no default', function (string $currency) {
    (new Accounts('credit'))->system('revenue', $currency);
})->with(['', 'eur', 'EURO', '978'])->throws(InvalidCurrency::class);

it('refuses a ledger that config does not name', function (string $ledger) {
    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -1],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 1],
    ], ledger: $ledger));
})->with(['unknown', 'audit'])->throws(UnknownLedger::class);

it('checks balances against fresh rows, not the accounts a posting hands over', function () {
    postGrant('ann', 100, 'grant');
    $stale = LedgerAccount::query()->where('owner_key', ownerKey('ann'))->where('code', 'wallet')->firstOrFail();
    postSpend('ann', 80);

    $posting = new class($stale) extends Posting
    {
        public function __construct(private LedgerAccount $stale) {}

        public function ledger(): string
        {
            return 'credit';
        }

        public function type(): string
        {
            return 'fake';
        }

        public function idempotencyKey(): string
        {
            return 'stale';
        }

        public function lines(Accounts $accounts): array
        {
            return [new Line($this->stale, -50), new Line($accounts->system('revenue', 'EUR'), 50)];
        }
    };

    expect(fn () => app(LedgerWriter::class)->post($posting))->toThrow(InsufficientBalance::class, 'Account wallet would go negative.')
        ->and(LedgerTransaction::query()->count())->toBe(2)
        ->and(balanceOf('ann'))->toBe(20);
});

it('lets a charge overdraw a wallet and the verifier accept it', function () {
    postGrant('ann', 10, 'grant');

    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => -25, 'overdraws' => true],
        ['code' => 'revenue', 'owner' => 'system', 'amount' => 25],
    ], 'charge'));

    expect(balanceOf('ann'))->toBe(-15)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('tops up an overdrawn wallet part way', function () {
    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => -50, 'overdraws' => true],
        ['code' => 'revenue', 'owner' => 'system', 'amount' => 50],
    ], 'charge'));

    postGrant('ann', 20, 'top-up');

    expect(balanceOf('ann'))->toBe(-30)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses to take an overdrawn wallet further down without an overdraw', function () {
    app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => -50, 'overdraws' => true],
        ['code' => 'revenue', 'owner' => 'system', 'amount' => 50],
    ], 'charge'));

    postSpend('ann', 1);
})->throws(InsufficientBalance::class);

it('hashes lines that differ only in their overdraw flag the same in any order', function () {
    $transaction = new LedgerTransaction(['ledger' => 'credit', 'seq' => 1, 'hash_version' => Chain::TRANSACTION_VERSION, 'created_at' => now()]);
    $plain = ['account' => 'a', 'amount' => -5, 'overdraws' => false];
    $overdraw = ['account' => 'a', 'amount' => -5, 'overdraws' => true];

    expect($transaction->canonical([$plain, $overdraw]))->toBe($transaction->canonical([$overdraw, $plain]))
        ->and($transaction->canonical([$plain, $overdraw])['v'])->toBe(2);
});

it('preserves the version-1 hash of equal lines in their original order', function () {
    $transaction = new LedgerTransaction([
        'ledger' => 'credit',
        'seq' => 1,
        'hash_version' => 1,
        'type' => 'grant',
        'idempotency_key' => 'legacy',
        'period_id' => 'period',
        'created_at' => '2026-01-01 00:00:00.000000',
    ]);
    $overdraw = ['account' => 'a', 'amount' => 5, 'overdraws' => true];
    $plain = ['account' => 'a', 'amount' => 5, 'overdraws' => false];
    $other = ['account' => 'b', 'amount' => -10, 'overdraws' => false];
    $canonical = $transaction->canonical([$other, $overdraw, $plain]);

    expect($canonical['entries'])->toBe([$overdraw, $plain, $other])
        ->and($canonical['v'])->toBe(1)
        ->and(Chain::hash(Chain::GENESIS, $canonical))->toBe('c8cf08f886a7675c7ace2a18568dae572776466b5d9c51d4bc7e0edccfcb2739');
});

it('verifies a version-1 transaction followed by a version-2 transaction', function () {
    $posted = app(LedgerWriter::class)->post(new FakePosting([
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 5, 'overdraws' => true],
        ['code' => 'wallet', 'owner' => 'ann', 'amount' => 5],
        ['code' => 'system.issuance', 'owner' => 'system', 'amount' => -10],
    ], 'legacy'));
    $legacy = LedgerTransaction::query()->with('entries')->findOrFail($posted->id);
    $entries = $legacy->canonicalEntries();
    usort($entries, fn (array $a, array $b): int => [$a['account'], $a['amount']] <=> [$b['account'], $b['amount']]);
    $canonical = $legacy->canonical($entries);
    $canonical['v'] = 1;
    $canonical['entries'] = $entries;
    $hash = Chain::hash($legacy->prev_hash, $canonical);

    DB::table('ledger_transactions')->where('id', $legacy->id)->update(['hash_version' => 1, 'hash' => $hash]);
    DB::table('ledger_heads')->where('chain', 'credit')->update(['hash' => $hash]);

    $next = postGrant('ann', 5, 'new');

    expect($next->hash_version)->toBe(2)
        ->and($next->prev_hash)->toBe($hash)
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('refuses postings into a closed period', function () {
    app(Periods::class)->current()->update(['status' => PeriodStatus::Closed]);

    postGrant('ann', 100, 'late');
})->throws(ClosedPeriod::class);

it('reads the period before it locks the ledger head', function () {
    DB::enableQueryLog();
    postGrant('ann', 100, 'a');
    $queries = array_column(DB::getQueryLog(), 'query');
    $firstRead = fn (string $table): ?int => array_key_first(array_filter($queries, fn (string $query): bool => str_contains($query, "from \"{$table}\"") || str_contains($query, "from `{$table}`")));

    expect($firstRead('ledger_periods'))->toBeLessThan($firstRead('ledger_heads'));
});

it('blocks updates and deletes through the models', function () {
    $transaction = postGrant('ann', 100, 'a');

    expect(fn () => $transaction->update(['reason' => 'edited']))->toThrow(AppendOnlyViolation::class)
        ->and(fn () => $transaction->delete())->toThrow(AppendOnlyViolation::class)
        ->and(fn () => $transaction->entries->firstOrFail()->update(['amount' => 1]))->toThrow(AppendOnlyViolation::class);
});

it('refuses to spend a non-positive amount from a wallet', function (int $amount) {
    (new Wallet(new LedgerAccount(['cached_balance' => 10])))->spend($amount);
})->throws(InvalidArgumentException::class)->with([0, -5]);

it('refuses to spend more than a wallet holds, and charges past it', function () {
    $wallet = new Wallet(new LedgerAccount(['cached_balance' => 10]));

    expect(fn () => $wallet->spend(11))->toThrow(InsufficientBalance::class)
        ->and($wallet->charge(11)[0]->amount)->toBe(-11)
        ->and($wallet->charge(11)[0]->overdraws)->toBeTrue();
});

it('refuses an existing account with a different negative balance rule', function () {
    (new Accounts('credit'))->system('system.issuance', 'EUR', allowsNegative: true);

    (new Accounts('credit'))->system('system.issuance', 'EUR');
})->throws(LogicException::class);

it('starts a chain at the genesis config gives it', function () {
    $genesis = hash('sha256', 'the last head of the old ledger');
    config(['ledger.ledgers.credit.genesis' => $genesis]);

    $first = postGrant('ann', 100, 'a');

    expect($first->prev_hash)->toBe($genesis)
        ->and(app(Verifier::class)->verify())->toBe([]);

    config(['ledger.ledgers.credit.genesis' => null]);

    expect(app(Verifier::class)->verify())->toContain('credit seq 1: previous hash does not match.');
});
