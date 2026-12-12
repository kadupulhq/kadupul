<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Crypto;

use Kadupul\IdentityAccess\Application\Port\SecretCipher;
use Kadupul\IdentityAccess\Application\Port\TwoFactorUnavailable;

/**
 * XChaCha20-Poly1305 with a random nonce. A ciphertext is a version byte, the
 * key identifier, the nonce and the sealed secret; the account ID is the
 * associated data, so a secret copied to another account's row does not open.
 */
final readonly class SodiumSecretCipher implements SecretCipher
{
    private const string VERSION = "\x01";
    private const string CONTEXT = "kadupul-two-factor-secret\x00";
    private const int NONCE = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

    public function __construct(private TwoFactorKeyFile $keys) {}

    #[\Override]
    public function encrypt(#[\SensitiveParameter] string $plaintext, int $userId): string
    {
        // Read the files again so a secret written during or after a rotation
        // in another process is never encrypted under a key being retired.
        $this->keys->reload();
        [$key] = $this->keys->keys();
        $nonce = random_bytes(self::NONCE);

        return self::VERSION . TwoFactorKeyFile::identifier($key) . $nonce
            . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, self::CONTEXT . $userId, $nonce, $key);
    }

    #[\Override]
    public function decrypt(string $ciphertext, int $userId): string
    {
        if (strlen($ciphertext) <= 9 + self::NONCE || $ciphertext[0] !== self::VERSION) {
            throw new TwoFactorUnavailable('A stored second-factor secret is malformed.');
        }
        $identifier = substr($ciphertext, 1, 8);
        [, $keys] = $this->keys->keys();
        if (!isset($keys[$identifier])) {
            // A long-running process may hold the keys from before a rotation.
            $this->keys->reload();
            [, $keys] = $this->keys->keys();
        }
        $key = $keys[$identifier] ?? null;
        if ($key === null) {
            throw new TwoFactorUnavailable('A stored second-factor secret is under a key that is not in the key file.');
        }
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($ciphertext, 9 + self::NONCE), self::CONTEXT . $userId, substr($ciphertext, 9, self::NONCE), $key);
        if ($plaintext === false) {
            throw new TwoFactorUnavailable('A stored second-factor secret did not decrypt for its account.');
        }

        return $plaintext;
    }

    #[\Override]
    public function isCurrent(string $ciphertext): bool
    {
        [$key] = $this->keys->keys();

        return strlen($ciphertext) > 9 && $ciphertext[0] === self::VERSION && hash_equals(TwoFactorKeyFile::identifier($key), substr($ciphertext, 1, 8));
    }
}
