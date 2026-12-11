<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Package;

/**
 * Verifies a template package's signature on its bytes before anything parses
 * them as XML.
 *
 * A package is a gzip file whose XML carries its own signature on one line,
 * so the bytes must be expanded before the signature can be read; the expanded
 * size is bounded while reading. The signature covers the document with that
 * line blanked, exactly as PackageSigner writes it and as lib/import.php has
 * always rebuilt it. Only built-in keys of 2048 bits or more verify, with
 * SHA-256; the package's own key declaration is compared after verification,
 * because it is inside the signed text.
 */
final readonly class PackageVerifier
{
    public const int DEFAULT_MAX_EXPANDED_BYTES = 33554432;
    public const int MINIMUM_KEY_BITS = 2048;
    private const string BLANK_SIGNATURE = "   <signature></signature>\n";

    /** @param list<string> $trustedKeys PEM public keys */
    public function __construct(
        private array $trustedKeys = [TrustedPackageKeys::CACTI_LEGACY, TrustedPackageKeys::CACTI, TrustedPackageKeys::KADUPUL],
        private int $maxExpandedBytes = self::DEFAULT_MAX_EXPANDED_BYTES,
    ) {}

    /**
     * The expanded bytes of a package, or of a plain file, up to the limit.
     *
     * @throws PackageRejected when the file cannot be opened or read, is empty, or expands beyond the limit
     */
    public static function read(string $path, int $limit): string
    {
        $handle = is_file($path) ? @fopen('compress.zlib://' . $path, 'rb') : false;
        if (!is_resource($handle)) {
            throw new PackageRejected('Unable to open Kadupul Package ' . $path);
        }
        $data = '';
        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 65536);
                if ($chunk === false) {
                    throw new PackageRejected('Unable to read Kadupul Package ' . $path);
                }
                $data .= $chunk;
                if (strlen($data) > $limit) {
                    throw new PackageRejected('Kadupul Package ' . $path . ' expands beyond ' . $limit . ' bytes and was not read.');
                }
            }
        } finally {
            fclose($handle);
        }
        if ($data === '') {
            throw new PackageRejected('Unable to read Kadupul Package ' . $path);
        }

        return $data;
    }

    /** @throws PackageRejected */
    public function verify(string $path): VerifiedPackage
    {
        return $this->verifyBytes(self::read($path, $this->maxExpandedBytes));
    }

    /** @throws PackageRejected */
    public function verifyBytes(string $expanded): VerifiedPackage
    {
        $document = '';
        $signature = null;
        $lines = preg_split('/(?<=\n)/', $expanded, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($lines === false ? [] : $lines as $line) {
            if (str_contains($line, '<signature>')) {
                if ($signature !== null || preg_match('#\A[ \t]*<signature>([A-Za-z0-9+/]+={0,2})</signature>[ \t]*\r?\n?\z#D', $line, $match) !== 1) {
                    throw new PackageRejected('The package signature line is missing, repeated or malformed.');
                }
                $signature = base64_decode($match[1], true);
                if ($signature === false) {
                    throw new PackageRejected('The package signature line is missing, repeated or malformed.');
                }
                $line = self::BLANK_SIGNATURE;
            }
            $document .= $line;
        }
        if ($signature === null) {
            throw new PackageRejected('The package signature line is missing, repeated or malformed.');
        }
        $weak = null;
        foreach ($this->trustedKeys as $pem) {
            $key = openssl_pkey_get_public($pem);
            $details = $key === false ? false : openssl_pkey_get_details($key);
            if ($key === false || $details === false || !is_int($details['bits'] ?? null)) {
                continue;
            }
            if ($details['bits'] < self::MINIMUM_KEY_BITS) {
                // Never accepted; checked only to tell the operator why the package failed.
                if (openssl_verify($document, $signature, $key, OPENSSL_ALGO_SHA256) === 1 || openssl_verify($document, $signature, $key, OPENSSL_ALGO_SHA1) === 1) {
                    $weak = $details['bits'];
                }
                continue;
            }
            if (openssl_verify($document, $signature, $key, OPENSSL_ALGO_SHA256) === 1) {
                self::drainErrors();

                return new VerifiedPackage($document, $pem);
            }
        }
        self::drainErrors();
        if ($weak !== null) {
            throw new PackageRejected(sprintf('The package signing key is %d bits (minimum %d required).', $weak, self::MINIMUM_KEY_BITS));
        }

        // The legacy wording, which operators search the log for.
        throw new PackageRejected('File has been Tampered with, or is not signed by a built-in trusted key.');
    }

    /** Empties OpenSSL's queue so a rejected package leaves no stale error behind. */
    private static function drainErrors(): void
    {
        while (openssl_error_string() !== false) {
            continue;
        }
    }
}
