<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Infrastructure\Package\PackageRejected;
use Kadupul\Platform\Infrastructure\Package\PackageVerifier;
use Kadupul\Platform\Infrastructure\Package\TrustedPackageKeys;
use Kadupul\Platform\Infrastructure\Package\VerifiedPackage;
use PHPUnit\Framework\TestCase;

/**
 * A package is read within a size limit and its signature checked against
 * the built-in keys before any XML parser sees it (GHSA-8w9r-xmpr-5q3v keeps
 * keys below 2048 bits out).
 */
abstract class PackageVerifierFixture extends TestCase
{
    protected const string BUNDLED = __DIR__ . '/../../install/templates/';

    /** @var array<int, \OpenSSLAsymmetricKey> */
    protected static array $keys = [];

    protected string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/kadupul-package-verifier-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    /** @return iterable<string, array{string}> */
    public static function bundledPackages(): iterable
    {
        foreach (glob(self::BUNDLED . '*.xml.gz') ?: [] as $path) {
            yield basename($path) => [$path];
        }
    }

    /** @return iterable<string, array{\Closure(string, \OpenSSLAsymmetricKey): string, string}> */
    public static function damagedPackages(): iterable
    {
        $line = 'The package signature line is missing, repeated or malformed.';
        $failed = 'File has been Tampered with, or is not signed by a built-in trusted key.';
        yield 'tampered document' => [static fn(string $signed): string => str_replace('<name>Fixture</name>', '<name>Fixture 2</name>', $signed), $failed];
        yield 'no signature line' => [static fn(string $signed): string => (string) preg_replace('#\s*<signature>[^<]*</signature>\n#', "\n", $signed), $line];
        yield 'repeated signature line' => [static fn(string $signed): string => str_replace('</xml>', (string) preg_replace('#(?s).*(\s*<signature>[^<]*</signature>\n).*#', '$1', $signed) . '</xml>', $signed), $line];
        yield 'signature not alone on its line' => [static fn(string $signed): string => (string) preg_replace('#\n(\s*<signature>)#', '$1', $signed), $line];
        yield 'signature that is not base64' => [static fn(string $signed): string => (string) preg_replace('#<signature>[^<]*</signature>#', '<signature>*not base64*</signature>', $signed), $line];
        yield 'signature of a length base64 cannot decode' => [static fn(string $signed): string => (string) preg_replace('#<signature>[^<]*</signature>#', '<signature>A</signature>', $signed), $line];
        yield 'signature hidden in a comment' => [static fn(string $signed): string => str_replace('<xml>', "<xml>\n<!-- <signature> -->", $signed), $line];
        yield 'empty package' => [static fn(): string => '', $line];
    }

    protected function verifier(\OpenSSLAsymmetricKey $key): PackageVerifier
    {
        return new PackageVerifier([self::pem($key)]);
    }

    protected function write(string $name, string $bytes): string
    {
        file_put_contents($this->directory . '/' . $name, $bytes);

        return $this->directory . '/' . $name;
    }

    protected static function key(int $bits): \OpenSSLAsymmetricKey
    {
        if (!isset(self::$keys[$bits])) {
            $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            self::assertNotFalse($key);
            self::$keys[$bits] = $key;
        }

        return self::$keys[$bits];
    }

    protected static function pem(\OpenSSLAsymmetricKey $key): string
    {
        return trim(openssl_pkey_get_details($key)['key']);
    }

    /** @param array<string, string> $files */
    protected static function document(\OpenSSLAsymmetricKey $key, array $files = []): string
    {
        $entries = '';
        foreach ($files as $name => $data) {
            self::assertTrue(openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256));
            $entries .= '<file><name>' . $name . '</name><data>' . base64_encode($data) . '</data><filesignature>' . base64_encode($signature) . '</filesignature></file>';
        }

        return "<xml>\n   <info><name>Fixture</name></info>\n   <publickey>" . base64_encode(self::pem($key) . "\n") . "</publickey>\n"
            . '   <files>' . $entries . "</files>\n   <signature></signature>\n</xml>\n";
    }

    /** Signs the document with its signature line blanked, as kadupul:package:sign does. */
    protected static function sign(string $document, \OpenSSLAsymmetricKey $key): string
    {
        self::assertTrue(openssl_sign($document, $signature, $key, OPENSSL_ALGO_SHA256));

        return str_replace('<signature></signature>', '<signature>' . base64_encode($signature) . '</signature>', $document);
    }
}

pest()->extend(PackageVerifierFixture::class);

dataset('bundled packages', PackageVerifierFixture::bundledPackages(...));

dataset('damaged packages', PackageVerifierFixture::damagedPackages(...));

test('every bundled package verifies with the built in keys', function (string $path): void {
    $package = (new PackageVerifier())->verify($path);

    self::assertContains($package->publicKey, [TrustedPackageKeys::CACTI, TrustedPackageKeys::KADUPUL]);
    self::assertNotSame('', $package->details()['name']);
})->with('bundled packages');

test('a signed package parses and serves its verified files', function (): void {
    $key = self::key(2048);
    $package = $this->verifier($key)->verifyBytes(self::sign(self::document($key, [
        'scripts/ss_test.php' => '<?php echo 1;',
        'resource/snmp_queries/q.xml' => '<query/>',
    ]), $key));

    expect($package->details()['name'])->toBe('Fixture');
    expect($package->details()['version'])->toBe('Prior to 1.2.23');
    expect($package->file('scripts/ss_test.php'))->toBe('<?php echo 1;');
    expect($package->file('/scripts\\ss_test.php'))->toBe('<?php echo 1;');
    expect($package->file('resource/snmp_queries/q.xml'))->toBe('<query/>');
    $this->expectException(PackageRejected::class);
    $package->file('scripts/missing.php');
});

test('a file whose own signature fails is not served', function (): void {
    $key = self::key(2048);
    $document = self::document($key, ['scripts/ss_test.php' => '<?php echo 1;']);
    $document = str_replace(base64_encode('<?php echo 1;'), base64_encode('<?php echo 2;'), $document);
    $package = $this->verifier($key)->verifyBytes(self::sign($document, $key));

    $this->expectExceptionObject(new PackageRejected('The package file signature does not verify.'));
    $package->file('scripts/ss_test.php');
});

/** @param \Closure(string, \OpenSSLAsymmetricKey): string $damage */
test('a damaged package is refused before parsing', function (\Closure $damage, string $reason): void {
    $key = self::key(2048);
    $signed = self::sign(self::document($key), $key);

    $this->expectExceptionObject(new PackageRejected($reason));
    $this->verifier($key)->verifyBytes($damage($signed, $key));
})->with('damaged packages');

test('a package signed by an untrusted key is refused', function (): void {
    $other = self::key(3072);

    $this->expectExceptionObject(new PackageRejected('File has been Tampered with, or is not signed by a built-in trusted key.'));
    $this->verifier(self::key(2048))->verifyBytes(self::sign(self::document($other), $other));
});

test('a trusted entry that is not a key is passed over', function (): void {
    $key = self::key(2048);
    $signed = self::sign(self::document($key), $key);

    $package = (new PackageVerifier(['not a key', "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----", self::pem($key)]))->verifyBytes($signed);
    expect($package->publicKey)->toBe(self::pem($key));
    expect(openssl_error_string())->toBeFalse('The unreadable entries leave nothing in the OpenSSL error queue');

    $this->expectExceptionObject(new PackageRejected('File has been Tampered with, or is not signed by a built-in trusted key.'));
    (new PackageVerifier(['not a key']))->verifyBytes($signed);
});

test('a key below 2048 bits never verifies even when trusted', function (): void {
    $weak = self::key(1024);

    $this->expectExceptionObject(new PackageRejected('The package signing key is 1024 bits (minimum 2048 required).'));
    $this->verifier($weak)->verifyBytes(self::sign(self::document($weak), $weak));
});

test('the built in 512 bit cacti key is not accepted', function (): void {
    $details = openssl_pkey_get_details(openssl_pkey_get_public(TrustedPackageKeys::CACTI_LEGACY));
    expect($details)->toBeArray();
    self::assertLessThan(PackageVerifier::MINIMUM_KEY_BITS, $details['bits']);
    self::assertContains(TrustedPackageKeys::CACTI_LEGACY, TrustedPackageKeys::all());
});

test('the package must declare the key that signed it', function (): void {
    $key = self::key(2048);
    $other = self::key(3072);
    $package = (new PackageVerifier([self::pem($key), self::pem($other)]))->verifyBytes(self::sign(self::document($other), $key));

    $this->expectExceptionObject(new PackageRejected('The package does not declare the key that signed it.'));
    $package->toArray();
});

test('a signed document type is refused without fetching it', function (): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    self::assertNotFalse($listener, $error);
    $address = (string) stream_socket_get_name($listener, false);
    $key = self::key(2048);
    $document = '<!DOCTYPE xml SYSTEM "http://' . $address . "/external.dtd\">\n" . self::document($key);
    try {
        $package = $this->verifier($key)->verifyBytes(self::sign($document, $key));
        try {
            $package->toArray();
            self::fail('A document type was parsed.');
        } catch (PackageRejected $rejected) {
            expect($rejected->getMessage())->toBe('The package declares a document type.');
        }
        $read = [$listener];
        $write = $except = null;
        expect(stream_select($read, $write, $except, 0))->toBe(0);
    } finally {
        fclose($listener);
    }
});

test('malformed signed xml is refused', function (): void {
    $key = self::key(2048);
    $package = $this->verifier($key)->verifyBytes(self::sign("<xml>\n   <info>\n   <signature></signature>\n", $key));

    $this->expectExceptionObject(new PackageRejected('Unable to parse the package XML.'));
    $package->toArray();
});

test('reading stops at the expanded size limit', function (): void {
    $path = $this->directory . '/large.xml.gz';
    file_put_contents($path, gzencode(str_repeat('<!-- padding -->', 4096)));

    try {
        (new PackageVerifier([], 1024))->verify($path);
        self::fail('An oversized package was read.');
    } catch (PackageRejected $rejected) {
        expect($rejected->getMessage())->toBe('Kadupul Package ' . $path . ' expands beyond 1024 bytes and was not read.');
    }
    foreach ([$this->directory . '/missing.xml.gz' => 'Unable to open', $this->write('empty.xml.gz', '') => 'Unable to read'] as $file => $message) {
        try {
            PackageVerifier::read($file, 1024);
            self::fail('An unreadable package was read.');
        } catch (PackageRejected $rejected) {
            self::assertStringStartsWith($message . ' Kadupul Package', $rejected->getMessage());
        }
    }
    expect(PackageVerifier::read($this->write('small.xml.gz', (string) gzencode('<xml/>')), 1024))->toBe('<xml/>');
});

test('a compressed stream that stops decoding is refused', function (): void {
    $lines = implode("\n", array_map(static fn(int $line): string => hash('sha256', (string) $line), range(1, 4000)));
    $compressed = (string) gzencode($lines);
    expect(strlen($compressed))->toBeGreaterThan(8192);
    // The gzip header is intact, so the stream opens; the damage is met while reading.
    $damaged = $this->write('damaged.xml.gz', substr_replace($compressed, str_repeat("\xff", 512), 4096, 512));

    $this->expectExceptionObject(new PackageRejected('Unable to read Kadupul Package ' . $damaged));
    PackageVerifier::read($damaged, PackageVerifier::DEFAULT_MAX_EXPANDED_BYTES);
});

test('a verified package normalizes file names', function (): void {
    expect(VerifiedPackage::normalize('\\plugins\\thold\\scripts\\a.php'))->toBe('plugins/thold/scripts/a.php');
    expect(VerifiedPackage::normalize('//scripts/a.php'))->toBe('scripts/a.php');
});
