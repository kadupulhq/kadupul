<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Package;

/**
 * A package document whose signature verified under $publicKey. Only this
 * class parses it, and only after verification.
 */
final readonly class VerifiedPackage
{
    public function __construct(
        /** The signed XML, with the signature line blanked. */
        public string $document,
        /** The trusted PEM key that verified it. */
        public string $publicKey,
    ) {}

    /**
     * The document as nested arrays, the shape lib/import.php's xml_to_array()
     * gives, after checking the package declares the key that verified it.
     *
     * @return array<array-key, mixed>
     * @throws PackageRejected when the XML does not parse or declares another key
     */
    public function toArray(): array
    {
        // Signed packages never declare a document type; refuse one rather than expand it.
        if (stripos($this->document, '<!DOCTYPE') !== false) {
            throw new PackageRejected('The package declares a document type.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($this->document, null, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($xml === false) {
            throw new PackageRejected('Unable to parse the package XML.');
        }
        $data = self::convert($xml);
        if (!is_array($data)) {
            throw new PackageRejected('Unable to parse the package XML.');
        }
        $declared = is_string($data['publickey'] ?? null) ? base64_decode($data['publickey'], true) : false;
        if ($declared === false || trim($declared) !== trim($this->publicKey)) {
            throw new PackageRejected('The package does not declare the key that signed it.');
        }

        return $data;
    }

    /**
     * Name, author, homepage, email, version, copyright and class, with the
     * defaults import_package_get_details() gives.
     *
     * @return array{name: string, author: string, homepage: string, email: string, version: string, copyright: string, class: string}
     * @throws PackageRejected
     */
    public function details(): array
    {
        $data = $this->toArray();
        $info = is_array($data['info'] ?? null) ? $data['info'] : [];
        $text = static fn(string $key, string $default = ''): string => is_string($info[$key] ?? null) ? $info[$key] : $default;

        return [
            'name' => $text('name', 'Unknown'),
            'author' => $text('author'),
            'homepage' => $text('homepage'),
            'email' => $text('email'),
            'version' => $text('version', 'Prior to 1.2.23'),
            'copyright' => $text('copyright'),
            'class' => is_string($data['class'] ?? null) ? $data['class'] : '',
        ];
    }

    /**
     * The content of the named package file, after its own signature verified.
     *
     * @throws PackageRejected when the file is absent or its signature fails
     */
    public function file(string $name): string
    {
        $package = $this->toArray();
        $files = is_array($package['files'] ?? null) ? $package['files']['file'] ?? [] : [];
        if (is_array($files) && isset($files['data'])) {
            $files = [$files];
        }
        foreach (is_array($files) ? $files : [] as $file) {
            if (!is_array($file) || !is_string($file['name'] ?? null) || self::normalize($file['name']) !== self::normalize($name)) {
                continue;
            }
            $data = is_string($file['data'] ?? null) ? base64_decode($file['data'], true) : false;
            $signature = is_string($file['filesignature'] ?? null) ? base64_decode($file['filesignature'], true) : false;
            if ($data === false || $signature === false || openssl_verify($data, $signature, $this->publicKey, OPENSSL_ALGO_SHA256) !== 1) {
                throw new PackageRejected('The package file signature does not verify.');
            }

            return $data;
        }

        throw new PackageRejected('The package has no such file.');
    }

    /** Backslashes as slashes, without a leading slash, as package_import.php compared names. */
    public static function normalize(string $name): string
    {
        return ltrim(str_replace('\\', '/', $name), '/');
    }

    private static function convert(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = get_object_vars($value);
        }

        return is_array($value) ? array_map(self::convert(...), $value) : $value;
    }
}
