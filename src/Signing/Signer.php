<?php

namespace Ikidnapmyself\DoubleEntryLedger\Signing;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/**
 * Ed25519 signatures over period heads, base64 encoded.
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

    public function canSign(): bool
    {
        return $this->secretKey() !== null;
    }

    public function sign(string $message): ?string
    {
        $secret = $this->secretKey();

        return $secret === null ? null : base64_encode(sodium_crypto_sign_detached($message, $secret));
    }

    public function verify(string $message, string $signature): bool
    {
        $public = $this->publicKey();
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
            if (self::decode($public, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) === null) {
                throw new InvalidArgumentException('ledger.signing.public_key is not a base64 Ed25519 public key.');
            }

            return $public;
        }

        $secret = $this->secretKey();

        return $secret === null ? null : base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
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
