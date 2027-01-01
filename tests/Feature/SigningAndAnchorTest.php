<?php

use Carbon\CarbonImmutable;
use Ikidnapmyself\DoubleEntryLedger\Anchors\Anchoring;
use Ikidnapmyself\DoubleEntryLedger\Models\AccountingPeriod;
use Ikidnapmyself\DoubleEntryLedger\Signing\SignedHead;
use Ikidnapmyself\DoubleEntryLedger\Signing\Signer;
use Ikidnapmyself\DoubleEntryLedger\Verification\Verifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->keys = Signer::generate();
    config([
        'ledger.signing.secret_key' => $this->keys['secret_key'],
        'ledger.anchor.driver' => 'disk',
        'ledger.anchor.disk' => 'anchor',
        'filesystems.disks.anchor' => ['driver' => 'local', 'root' => storage_path('framework/testing/anchor')],
    ]);
    Storage::fake('anchor');
    app()->forgetInstance(Anchoring::class);
});

function closeSeptemberSigned(): AccountingPeriod
{
    test()->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'UTC'));
    postGrant('ann', 500, 'sept');
    test()->travelTo(CarbonImmutable::parse('2026-10-07 12:00', 'UTC'));
    test()->artisan('ledger:close-period')->assertSuccessful();

    return AccountingPeriod::query()->where('starts_on', '2026-09-01')->firstOrFail();
}

it('signs the heads of a closed period with Ed25519', function () {
    $period = closeSeptemberSigned();
    $message = SignedHead::of($period, null)->message();

    expect($period->signature)->not->toBeNull()
        ->and(sodium_crypto_sign_verify_detached(base64_decode($period->signature), $message, base64_decode($this->keys['public_key'])))->toBeTrue()
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('anchors the signed head on the disk once', function () {
    $period = closeSeptemberSigned();
    $file = "ledger-heads/2026-09-01_{$period->id}.json";
    $anchored = json_decode(Storage::disk('anchor')->get($file), true);

    expect($period->anchor_ref)->toBe($file)
        ->and($period->anchored_at)->not->toBeNull()
        ->and($anchored['heads']['credit']['seq'])->toBe(1)
        ->and($anchored['algorithm'])->toBe('ed25519')
        ->and($anchored['signature'])->toBe($period->signature)
        ->and($anchored['public_key'])->toBe($this->keys['public_key'])
        ->and(app(Anchoring::class)->pending())->toBe([]);
});

it('lets an outsider check an anchored head with the published public key', function () {
    $period = closeSeptemberSigned();
    $anchored = json_decode(Storage::disk('anchor')->get($period->anchor_ref), true);

    $message = SignedHead::messageFor($anchored['period_id'], $anchored['starts_on'], $anchored['ends_on'], $anchored['heads'], $anchored['key_id']);

    expect(sodium_crypto_sign_verify_detached(base64_decode($anchored['signature']), $message, base64_decode($this->keys['public_key'])))->toBeTrue();
});

it('finds heads rewritten to match a forged close record', function () {
    $period = closeSeptemberSigned();
    $forged = [...$period->heads, 'credit' => ['seq' => 1, 'hash' => str_repeat('f', 64)]];

    DB::table('ledger_periods')->where('id', $period->id)->update(['heads' => json_encode($forged)]);
    DB::table('ledger_audit_log')->where('action', 'period.closed')->update(['payload' => json_encode(['heads' => $forged, 'signature' => $period->signature])]);

    expect(app(Verifier::class)->verify())->toContain('Period 2026-09-01: signature does not match its heads.');
});

it('finds a signature changed behind the model', function () {
    $period = closeSeptemberSigned();

    DB::table('ledger_periods')->where('id', $period->id)->update(['signature' => base64_encode(str_repeat("\0", SODIUM_CRYPTO_SIGN_BYTES))]);

    expect(app(Verifier::class)->verify())->toContain('Period 2026-09-01: signature differs from its close record.')
        ->toContain('Period 2026-09-01: signature does not match its heads.');
});

it('verifies with the public key alone', function () {
    closeSeptemberSigned();
    config(['ledger.signing.secret_key' => null, 'ledger.signing.public_key' => $this->keys['public_key']]);

    expect(app(Verifier::class)->verify())->toBe([]);
});

it('reports a signed period it has no key to check', function () {
    closeSeptemberSigned();
    config(['ledger.signing.secret_key' => null]);

    $keyId = Signer::keyId($this->keys['public_key']);

    expect(app(Verifier::class)->verify())->toContain("Period 2026-09-01: signed with key {$keyId}, which isn't a trusted public key.");
});

it('refuses to overwrite a different head on the disk', function () {
    $period = closeSeptemberSigned();
    Storage::disk('anchor')->put($period->anchor_ref, '{"forged": true}');
    DB::table('ledger_periods')->where('id', $period->id)->update(['anchored_at' => null]);

    $this->artisan('ledger:close-period')->expectsOutputToContain('already holds a different head')->assertFailed();
});

it('closes unsigned and unanchored without keys or a driver', function () {
    config(['ledger.signing.secret_key' => null, 'ledger.anchor.driver' => null]);
    app()->forgetInstance(Anchoring::class);

    $period = closeSeptemberSigned();

    expect($period->signature)->toBeNull()
        ->and($period->anchored_at)->toBeNull()
        ->and(Storage::disk('anchor')->allFiles())->toBe([])
        ->and(app(Verifier::class)->verify())->toBe([]);
});

it('prints a usable key pair', function () {
    $this->artisan('ledger:keygen')->expectsOutputToContain('LEDGER_SIGNING_SECRET_KEY=')->assertSuccessful();
});

it('refuses a malformed secret key', function () {
    config(['ledger.signing.secret_key' => 'not-a-key']);

    app(Signer::class)->sign('message');
})->throws(InvalidArgumentException::class);

it('stores the signing key on the period and in the anchored head', function () {
    $period = closeSeptemberSigned();
    $anchored = json_decode(Storage::disk('anchor')->get($period->anchor_ref), true);

    expect($period->signing_key_id)->toBe(Signer::keyId($this->keys['public_key']))
        ->and($anchored['key_id'])->toBe($period->signing_key_id);
});

it('verifies periods signed before and after a key rotation', function () {
    $september = closeSeptemberSigned();
    $rotated = Signer::generate();
    config([
        'ledger.signing.secret_key' => $rotated['secret_key'],
        'ledger.signing.trusted_public_keys' => [$this->keys['public_key']],
    ]);

    expect(app(Verifier::class)->verify())->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-10-15 12:00', 'UTC'));
    postGrant('ann', 100, 'oct');
    $this->travelTo(CarbonImmutable::parse('2026-11-07 12:00', 'UTC'));
    $this->artisan('ledger:close-period')->assertSuccessful();
    $october = AccountingPeriod::query()->where('starts_on', '2026-10-01')->firstOrFail();
    $anchored = json_decode(Storage::disk('anchor')->get($october->anchor_ref), true);

    expect($october->signing_key_id)->toBe(Signer::keyId($rotated['public_key']))
        ->and($september->signing_key_id)->toBe(Signer::keyId($this->keys['public_key']))
        ->and($anchored['public_key'])->toBe($rotated['public_key'])
        ->and(app(Verifier::class)->verify())->toBe([]);

    config(['ledger.signing.trusted_public_keys' => []]);

    expect(app(Verifier::class)->verify())->toBe(["Period 2026-09-01: signed with key {$september->signing_key_id}, which isn't a trusted public key."]);
});

it('finds a key ID swapped behind the model', function () {
    $period = closeSeptemberSigned();
    $other = Signer::generate();
    config(['ledger.signing.trusted_public_keys' => [$other['public_key']]]);

    DB::table('ledger_periods')->where('id', $period->id)->update(['signing_key_id' => Signer::keyId($other['public_key'])]);

    expect(app(Verifier::class)->verify())->toContain('Period 2026-09-01: signing key differs from its close record.')
        ->toContain('Period 2026-09-01: signature does not match its heads.');
});

it('refuses a malformed trusted public key', function () {
    config(['ledger.signing.trusted_public_keys' => ['not-a-key']]);

    app(Signer::class)->trustedKeys();
})->throws(InvalidArgumentException::class);
