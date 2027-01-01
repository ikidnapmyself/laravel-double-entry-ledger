<?php

namespace Ikidnapmyself\DoubleEntryLedger\Signing;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/**
 * Ed25519 signatures over period heads, base64 encoded. Each signature names its key by ID, so a rotated key's
 * signatures still verify while its public key stays trusted.
 */
final class Signer
{
    public function __construct(private Repository $config) {}

    /**
     * @return array{secret_key: string, public_key: string}
     */
    public static function generate(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [
            'secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair)),
            'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
        ];
    }

    /**
     * The first 16 hex characters of the SHA-256 of the raw public key.
     */
    public static function keyId(string $publicKey): string
    {
        $raw = self::decode($publicKey, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)
            ?? throw new InvalidArgumentException('Not a base64 Ed25519 public key.');

        return substr(hash('sha256', $raw), 0, 16);
    }

    public function canSign(): bool
    {
        return $this->secretKey() !== null;
    }

    /**
     * The ID of the key that signs new periods.
     */
    public function signingKeyId(): ?string
    {
        $secret = $this->secretKey();

        return $secret === null ? null : self::keyId(base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret)));
    }

    public function sign(string $message): ?string
    {
        $secret = $this->secretKey();

        return $secret === null ? null : base64_encode(sodium_crypto_sign_detached($message, $secret));
    }

    /**
     * Checks the signature with the trusted public key of that ID.
     */
    public function verify(string $message, string $signature, string $keyId): bool
    {
        $public = $this->publicKeyFor($keyId);
        $publicRaw = $public === null ? null : self::decode($public, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $signatureRaw = self::decode($signature, SODIUM_CRYPTO_SIGN_BYTES);

        if ($publicRaw === null || $signatureRaw === null) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signatureRaw, $message, $publicRaw);
    }

    /**
     * The configured public key, or the one the secret key holds.
     */
    public function publicKey(): ?string
    {
        $public = $this->config->get('ledger.signing.public_key');

        if (is_string($public) && $public !== '') {
            self::assertPublicKey($public, 'ledger.signing.public_key');

            return $public;
        }

        $secret = $this->secretKey();

        return $secret === null ? null : base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
    }

    /**
     * Whether a period that ends on this day has to be signed: from the configured first one on, or always once there
     * is a key. It goes by the end, because the first period's start can be moved back without leaving a gap.
     */
    public function requiredFor(?CarbonImmutable $endsOn): bool
    {
        $from = $this->config->get('ledger.signing.required_from');

        if ($from === null || $from === '') {
            return $this->trustedKeys() !== [];
        }

        // The round trip refuses a day that isn't in the calendar, which would roll over into the next month.
        if (! is_string($from) || ! CarbonImmutable::hasFormat($from, 'Y-m-d') || CarbonImmutable::parse($from)->toDateString() !== $from) {
            throw new InvalidArgumentException('ledger.signing.required_from must be a date such as 2027-01-01.');
        }

        return $endsOn === null || $endsOn->toDateString() >= $from;
    }

    public function publicKeyFor(string $keyId): ?string
    {
        return $this->trustedKeys()[$keyId] ?? null;
    }

    /**
     * Every public key a signature may name: the current one, the secret key's, and the trusted earlier ones.
     *
     * @return array<string, string> key ID => base64 public key
     */
    public function trustedKeys(): array
    {
        $keys = [];
        $trusted = $this->config->get('ledger.signing.trusted_public_keys', []);

        foreach (is_array($trusted) ? $trusted : [] as $public) {
            if (! is_string($public) || trim($public) === '') {
                continue;
            }

            self::assertPublicKey(trim($public), 'ledger.signing.trusted_public_keys');
            $keys[self::keyId(trim($public))] = trim($public);
        }

        $current = $this->publicKey();

        if ($current !== null) {
            $keys[self::keyId($current)] = $current;
        }

        $secret = $this->secretKey();

        if ($secret !== null) {
            $derived = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
            $keys[self::keyId($derived)] = $derived;
        }

        return $keys;
    }

    /**
     * @return non-empty-string|null
     */
    private function secretKey(): ?string
    {
        $secret = $this->config->get('ledger.signing.secret_key');

        if (! is_string($secret) || $secret === '') {
            return null;
        }

        return self::decode($secret, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES)
            ?? throw new InvalidArgumentException('ledger.signing.secret_key is not a base64 Ed25519 secret key.');
    }

    private static function assertPublicKey(string $public, string $setting): void
    {
        if (self::decode($public, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) === null) {
            throw new InvalidArgumentException("{$setting} holds a value that is not a base64 Ed25519 public key.");
        }
    }

    /**
     * @param  positive-int  $length
     * @return non-empty-string|null the decoded bytes, when they're exactly that long
     */
    private static function decode(string $base64, int $length): ?string
    {
        $raw = base64_decode($base64, true);

        return $raw === false || $raw === '' || strlen($raw) !== $length ? null : $raw;
    }
}
