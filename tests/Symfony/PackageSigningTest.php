<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Kernel;
use Kadupul\Platform\Infrastructure\Package\PackageRejected;
use Kadupul\Platform\Infrastructure\Package\VerifiedPackage;
use Kadupul\Platform\Infrastructure\Symfony\Console\SignPackageCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

require_once __DIR__ . '/package_signing_functions.php';

/**
 * Packages signed by kadupul:package:sign must pass the same trust and
 * signature checks the web importer, preview diff and installer run, and
 * anything those checks rejected before must still be rejected.
 */
abstract class PackageSigningFixture extends TestCase
{
    protected const string KEY_VARIABLE = 'KADUPUL_PACKAGE_SIGNING_KEY';

    protected const string BUNDLED = __DIR__ . '/../../install/templates/';

    /** @var array<int, \OpenSSLAsymmetricKey> */
    protected static array $keys = [];

    protected string $directory;

    public static function setUpBeforeClass(): void
    {
        PackageSigning\load();
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/kadupul-package-signing-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $GLOBALS['package_signing'] = ['logs' => [], 'templates' => []];
        $GLOBALS['config']['base_path'] = $this->directory;
        $this->anchor(self::key(4096));
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['package_signing']);
        putenv(self::KEY_VARIABLE);
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    /** @return iterable<string, array{int, int}> */
    public static function replacedModes(): iterable
    {
        yield 'owner only' => [0600, 0600];
        yield 'group read' => [0640, 0640];
        yield 'world writable' => [0666, 0644];
        yield 'executable by all' => [0777, 0644];
        yield 'setuid' => [04755, 0644];
    }

    /** @return iterable<string, array{int, int}> */
    public static function umaskModes(): iterable
    {
        yield 'umask 027' => [0027, 0640];
        yield 'umask 022' => [0022, 0644];
        yield 'umask 002' => [0002, 0644];
        yield 'umask 0' => [0, 0644];
    }

    /** @return iterable<string, array{string}> */
    public static function refusedPackages(): iterable
    {
        yield 'two signature lines' => ["<xml>\n<info><name>x</name></info>\n<files><file><name>t.xml</name><data>PHQvPg==</data></file></files>\n<signature></signature>\n<![CDATA[<signature>]]>\n</xml>"];
        yield 'document type' => ["<!DOCTYPE xml [<!ENTITY e SYSTEM \"file:///etc/passwd\">]>\n<xml><info><name>&e;</name></info><files><file><name>t.xml</name><data>PHQvPg==</data></file></files></xml>"];
        yield 'no files' => ["<xml><info><name>x</name></info><files></files></xml>"];
        yield 'not xml' => ['not xml'];
    }

    /** @return iterable<string, array{string}> */
    public static function bundledPackages(): iterable
    {
        foreach (glob(self::BUNDLED . '*.xml.gz') as $path) {
            yield basename($path) => [$path];
        }
    }

    /** @return array{int, string} */
    protected function sign(string $input, ?string $output, ?string $key): array
    {
        putenv($key === null ? self::KEY_VARIABLE : self::KEY_VARIABLE . '=' . $key);
        $kernel = new Kernel('test', true);
        try {
            $kernel->boot();
            $application = new Application($kernel);
            $application->setAutoExit(false);
            $tester = new ApplicationTester($application);
            $arguments = ['command' => 'kadupul:package:sign', 'package' => $input];
            if ($output !== null) {
                $arguments['output'] = $output;
            }
            $status = $tester->run($arguments);

            return [$status, $tester->getDisplay()];
        } finally {
            putenv(self::KEY_VARIABLE);
            $kernel->shutdown();
        }
    }

    protected function anchor(\OpenSSLAsymmetricKey $key): void
    {
        $GLOBALS['package_signing']['anchor'] = trim(self::publicKey($key));
    }

    protected function unsigned(): string
    {
        return '<xml><info><name>Unsigned</name></info><files>'
            . '<file><name>scripts/ss_test.php</name><data>' . base64_encode('<?php echo 1;') . '</data></file>'
            . '<file><name>Test.xml</name><type>template</type><data>' . base64_encode('<template/>') . '</data></file>'
            . '</files></xml>';
    }

    protected function write(string $name, string $xml): string
    {
        $path = $this->directory . '/' . $name;
        file_put_contents($path, gzencode($xml));

        return $path;
    }

    protected function template(string $package): string
    {
        $xml = new \SimpleXMLElement(gzdecode(file_get_contents($package)), LIBXML_NONET);
        foreach ($xml->files->file as $file) {
            if ((string) $file->type === 'template') {
                return base64_decode((string) $file->data);
            }
        }
        self::fail('No template in ' . $package);
    }

    protected function logs(): string
    {
        return implode(PHP_EOL, $GLOBALS['package_signing']['logs']);
    }

    /** Signs the package XML the way import_read_package_data() rebuilds it, leaving file signatures alone. */
    protected static function signPackageOnly(string $xml, \OpenSSLAsymmetricKey $key): string
    {
        $lines = explode("\n", $xml);
        $signed = array_map(static fn(string $line): string => str_contains($line, '<signature>') ? '   <signature></signature>' : $line, $lines);
        openssl_sign(implode("\n", $signed), $signature, $key, OPENSSL_ALGO_SHA256);

        return str_replace('   <signature></signature>', '   <signature>' . base64_encode($signature) . '</signature>', implode("\n", $signed));
    }

    protected static function key(int $bits): \OpenSSLAsymmetricKey
    {
        return self::$keys[$bits] ??= openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }

    protected static function pem(\OpenSSLAsymmetricKey $key): string
    {
        openssl_pkey_export($key, $pem);

        return $pem;
    }

    protected static function publicKey(\OpenSSLAsymmetricKey $key): string
    {
        return openssl_pkey_get_details($key)['key'];
    }

    protected static function fingerprint(\OpenSSLAsymmetricKey $key): string
    {
        return hash('sha256', base64_decode(preg_replace('/-----[^-]+-----|\s/', '', self::publicKey($key))));
    }
}

pest()->extend(PackageSigningFixture::class);

dataset('replaced modes', PackageSigningFixture::replacedModes(...));

dataset('umask modes', PackageSigningFixture::umaskModes(...));

dataset('refused packages', PackageSigningFixture::refusedPackages(...));

dataset('bundled packages', PackageSigningFixture::bundledPackages(...));

test('resigned cacti package imports under the kadupul anchor', function (): void {
    $output = $this->directory . '/Apache_Webserver.xml.gz';
    [$status, $display] = $this->sign(self::BUNDLED . 'Apache_Webserver.xml.gz', $output, self::pem(self::key(4096)));

    expect($status)->toBe(0, $display);
    expect($display)->toContain('Signing key SHA-256: ' . self::fingerprint(self::key(4096)));
    expect(PackageSigning\import_package_get_public_key($output))->toBe(self::publicKey(self::key(4096)));
    expect(PackageSigning\import_package($output, 1, false, false, true, false, false))->toBeArray($this->logs());
    self::assertContains('NOTE: File is Signed Correctly', $GLOBALS['package_signing']['logs']);
    expect($GLOBALS['package_signing']['templates'])->toBe([$this->template(self::BUNDLED . 'Apache_Webserver.xml.gz')]);
});

test('unsigned package is signed from a base 64 der key', function (): void {
    $input = $this->write('unsigned.xml.gz', $this->unsigned());
    $output = $this->directory . '/signed.xml.gz';
    openssl_pkey_export(self::key(4096), $pem);
    $der = base64_encode(base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem)));

    [$status, $display] = $this->sign($input, $output, $der);

    expect($status)->toBe(0, $display);
    expect(PackageSigning\import_package($output, 1, false, false, true, false, false))->toBeArray($this->logs());
    expect(count(preg_grep('/^NOTE: File OK: /', $GLOBALS['package_signing']['logs'])))->toBe(2);
    expect($GLOBALS['package_signing']['templates'])->toBe(['<template/>']);
});

test('signing in place replaces the package', function (): void {
    $package = $this->write('in-place.xml.gz', $this->unsigned());

    [$status, $display] = $this->sign($package, null, self::pem(self::key(4096)));

    expect($status)->toBe(0, $display);
    expect(PackageSigning\import_read_package_data($package, $key))->toBeArray($this->logs());
    expect(glob($this->directory . '/.*.tmp*') ?: [])->toBe([]);
});

test('signing in place keeps the package mode without write or execute for others', function (int $before, int $after): void {
    $package = $this->write('in-place.xml.gz', $this->unsigned());
    chmod($package, $before);

    [$status, $display] = $this->sign($package, null, self::pem(self::key(4096)));

    expect($status)->toBe(0, $display);
    clearstatcache();
    expect(fileperms($package) & 07777)->toBe($after);
})->with('replaced modes');

test('a new signed package gets the umask mode without write for others', function (int $umask, int $mode): void {
    $output = $this->directory . '/signed.xml.gz';
    $previous = umask($umask);
    try {
        [$status, $display] = $this->sign($this->write('unsigned.xml.gz', $this->unsigned()), $output, self::pem(self::key(4096)));
    } finally {
        umask($previous);
    }

    expect($status)->toBe(0, $display);
    expect(fileperms($output) & 07777)->toBe($mode);
})->with('umask modes');

test('a failed replace leaves no temporary file', function (): void {
    // A directory cannot be replaced by a file, so the rename fails after the temporary file exists.
    $output = $this->directory . '/signed.xml.gz';
    mkdir($output);
    $renameWarnings = 0;
    set_error_handler(static function (int $level, string $message) use (&$renameWarnings): bool {
        if ($level === E_WARNING && str_starts_with($message, 'rename(')) {
            ++$renameWarnings;

            return true;
        }

        return false;
    });
    try {
        [$status, $display] = $this->sign($this->write('unsigned.xml.gz', $this->unsigned()), $output, self::pem(self::key(4096)));
    } finally {
        restore_error_handler();
        rmdir($output);
    }

    expect($status)->toBe(1, $display);
    expect($renameWarnings)->toBe(1);
    expect($display)->toContain('Cannot write');
    expect(glob($this->directory . '/.*.tmp*') ?: [])->toBe([]);
});

test('a tampered file is rejected even with a valid package signature', function (): void {
    $output = $this->directory . '/signed.xml.gz';
    $this->sign($this->write('unsigned.xml.gz', $this->unsigned()), $output, self::pem(self::key(4096)));
    $xml = str_replace(base64_encode('<?php echo 1;'), base64_encode('<?php echo 2;'), gzdecode(file_get_contents($output)));
    file_put_contents($output, gzencode(self::signPackageOnly($xml, self::key(4096))));

    expect(PackageSigning\import_read_package_data($output, $key))->toBeArray($this->logs());
    expect(PackageSigning\import_package($output, 1, false, false, true, false, false))->toBeFalse();
    self::assertContains('FATAL: Could not Verify Signature for file: scripts/ss_test.php', $GLOBALS['package_signing']['logs']);
    expect($GLOBALS['package_signing']['templates'])->toBe([]);
});

test('tampered package xml is rejected', function (): void {
    $output = $this->directory . '/signed.xml.gz';
    $this->sign(self::BUNDLED . 'Apache_Webserver.xml.gz', $output, self::pem(self::key(4096)));
    file_put_contents($output, gzencode(str_replace('<name>Apache Webserver</name>', '<name>Apache Webserver 2</name>', gzdecode(file_get_contents($output)))));

    expect(PackageSigning\import_package($output, 1, false, false, true, false, false))->toBeFalse();
    expect($this->logs())->toContain('FATAL: File has been Tampered with');
});

test('a package signed by an untrusted key is rejected', function (): void {
    $output = $this->directory . '/signed.xml.gz';
    $this->sign($this->write('unsigned.xml.gz', $this->unsigned()), $output, self::pem(self::key(2048)));

    expect(PackageSigning\import_package($output, 1, false, false, true, false, false))->toBeFalse();
    expect($this->logs())->toContain('not signed by a built-in trusted key');
});

test('claiming the trusted key without its private key is rejected', function (): void {
    $output = $this->directory . '/signed.xml.gz';
    $this->sign($this->write('unsigned.xml.gz', $this->unsigned()), $output, self::pem(self::key(2048)));
    $xml = gzdecode(file_get_contents($output));
    $xml = preg_replace('#<publickey>[^<]*</publickey>#', '<publickey>' . base64_encode(self::publicKey(self::key(4096))) . '</publickey>', $xml);
    file_put_contents($output, gzencode($xml));

    expect(PackageSigning\import_package($output, 1, false, false, true, false, false))->toBeFalse();
    expect($this->logs())->toContain('FATAL: File has been Tampered with');
});

test('a key below 2048 bits is rejected even as the anchor', function (): void {
    $weak = self::key(1024);
    $this->anchor($weak);
    $xml = str_replace('</xml>', '<publickey>' . base64_encode(self::publicKey($weak)) . "</publickey>\n   <signature></signature>\n</xml>", $this->unsigned());
    foreach (['<?php echo 1;', '<template/>'] as $file) {
        openssl_sign($file, $signature, $weak, OPENSSL_ALGO_SHA256);
        $xml = str_replace('<data>' . base64_encode($file) . '</data>', '<data>' . base64_encode($file) . '</data><filesignature>' . base64_encode($signature) . '</filesignature>', $xml);
    }
    $package = $this->write('weak.xml.gz', self::signPackageOnly($xml, $weak));

    expect(PackageSigning\import_package($package, 1, false, false, true, false, false))->toBeFalse();
    expect($this->logs())->toContain('signing key is 1024 bits (minimum 2048 required)');
});

test('the command refuses a key below 2048 bits', function (): void {
    $output = $this->directory . '/signed.xml.gz';

    [$status, $display] = $this->sign($this->write('unsigned.xml.gz', $this->unsigned()), $output, self::pem(self::key(1024)));

    expect($status)->toBe(1);
    expect($display)->toContain('at least 2048 bits');
    self::assertFileDoesNotExist($output);
});

test('the command never prints the key', function (): void {
    $output = $this->directory . '/signed.xml.gz';
    $input = $this->write('unsigned.xml.gz', $this->unsigned());

    [$missing, $missingDisplay] = $this->sign($input, $output, null);
    $secret = 'MIIEvQIBADANBgkqhkiG9w0BAQEFAASC' . str_repeat('A', 40); // gitleaks:allow deliberately invalid signing input
    [$invalid, $invalidDisplay] = $this->sign($input, $output, $secret);
    $pem = self::pem(self::key(4096));
    [$signed, $signedDisplay] = $this->sign($input, $output, $pem);

    expect([$missing, $invalid, $signed])->toBe([1, 1, 0]);
    expect($missingDisplay)->toContain(self::KEY_VARIABLE . ' is not set');
    expect($invalidDisplay)->toContain(self::KEY_VARIABLE . ' is not a PEM or base64 DER RSA private key');
    self::assertStringNotContainsString('MIIEvQIBADANBgkqhkiG9w0BAQEFAASC', $invalidDisplay);
    self::assertStringNotContainsString(substr(explode("\n", $pem)[3], 0, 32), $signedDisplay);
    expect($signedDisplay)->toContain('is not the built-in Kadupul package key');
});

test('the command refuses packages the importer cannot read', function (string $xml): void {
    $output = $this->directory . '/signed.xml.gz';

    [$status, $display] = $this->sign($this->write('bad.xml.gz', $xml), $output, self::pem(self::key(4096)));

    expect($status)->toBe(1, $display);
    self::assertFileDoesNotExist($output);
})->with('refused packages');

test('the command refuses an uncompressed package', function (): void {
    $input = $this->directory . '/plain.xml.gz';
    file_put_contents($input, $this->unsigned());
    $output = $this->directory . '/signed.xml.gz';

    [$status, $display] = $this->sign($input, $output, self::pem(self::key(4096)));

    expect($status)->toBe(1, $display);
    expect($display)->toContain('as a gzip package');
    self::assertFileDoesNotExist($output);
});

test('the preview diff reads only verified files', function (): void {
    $output = $this->directory . '/signed.xml.gz';
    $this->sign($this->write('unsigned.xml.gz', $this->unsigned()), $output, self::pem(self::key(4096)));
    $package = PackageSigning\import_package_verified($output);

    expect($package)->toBeInstanceOf(VerifiedPackage::class, $this->logs());
    expect($package->file('scripts/ss_test.php'))->toBe('<?php echo 1;');

    $xml = gzdecode((string) file_get_contents($output));
    $xml = preg_replace('#(<filesignature>)[^<]{8}#', '$1AAAAAAAA', (string) $xml, 1);
    file_put_contents($output, gzencode(self::signPackageOnly((string) $xml, self::key(4096))));
    $package = PackageSigning\import_package_verified($output);

    expect($package)->toBeInstanceOf(VerifiedPackage::class, $this->logs());
    $this->expectException(PackageRejected::class);
    $package->file('scripts/ss_test.php');
});

test('the upload trust gate accepts only built in keys', function (): void {
    $trusted = $this->directory . '/trusted.xml.gz';
    $untrusted = $this->directory . '/untrusted.xml.gz';
    $input = $this->write('unsigned.xml.gz', $this->unsigned());
    $this->sign($input, $trusted, self::pem(self::key(4096)));
    $this->sign($input, $untrusted, self::pem(self::key(2048)));

    expect(PackageSigning\import_package_verified($trusted))->toBeInstanceOf(VerifiedPackage::class, $this->logs());
    expect(PackageSigning\import_package_verified($untrusted))->toBeFalse();
    expect($this->logs())->toContain('not signed by a built-in trusted key');
});

test('the upload trust gate never consults the operator trust table', function (): void {
    // The import itself always refused keys that were not built in, so an
    // operator-listed key could pass the old upload check and still fail.
    $untrusted = $this->directory . '/untrusted.xml.gz';
    $this->sign($this->write('unsigned.xml.gz', $this->unsigned()), $untrusted, self::pem(self::key(2048)));
    $GLOBALS['package_signing']['trusted_keys'] = [self::publicKey(self::key(2048))];

    expect(PackageSigning\import_package_verified($untrusted))->toBeFalse();
    expect(PackageSigning\import_package($untrusted, 1, false, false, true, false, false))->toBeFalse();
    expect($GLOBALS['package_signing']['queries'] ?? [])->toBe([]);
});

test('the preview diff refuses a package signed by an untrusted key without warnings', function (): void {
    $output = $this->directory . '/signed.xml.gz';
    $this->sign($this->write('unsigned.xml.gz', $this->unsigned()), $output, self::pem(self::key(2048)));
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });
    try {
        $package = PackageSigning\import_package_verified($output);
    } finally {
        restore_error_handler();
    }

    expect($package)->toBeFalse();
    expect($warnings)->toBe([]);
    expect($this->logs())->toContain('not signed by a built-in trusted key');
});

test('the preview diff reads a single file package', function (): void {
    $output = $this->directory . '/signed.xml.gz';
    $xml = '<xml><info><name>Single</name></info><files>'
        . '<file><name>scripts/ss_test.php</name><data>' . base64_encode('<?php echo 1;') . '</data></file>'
        . '</files></xml>';
    $this->sign($this->write('single.xml.gz', $xml), $output, self::pem(self::key(4096)));
    $package = PackageSigning\import_package_verified($output);

    expect($package)->toBeInstanceOf(VerifiedPackage::class, $this->logs());
    expect($package->file('scripts/ss_test.php'))->toBe('<?php echo 1;');
    expect($package->file('scripts\\ss_test.php'))->toBe('<?php echo 1;');
});

test('bundled cacti packages still verify', function (string $path): void {
    unset($GLOBALS['package_signing']['anchor']);

    expect(PackageSigning\import_package($path, 1, false, false, true, false, false))->toBeArray($this->logs());
    self::assertStringNotContainsString('File has been Tampered with', $this->logs());
})->with('bundled packages');

test('the production kadupul key is trusted and verified with sha 256', function (): void {
    unset($GLOBALS['package_signing']['anchor']);
    $pem = PackageSigning\production_public_key_kadupul();
    $details = openssl_pkey_get_details(openssl_pkey_get_public($pem));
    $fingerprint = hash('sha256', base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem)));

    expect($fingerprint)->toBe('7a9479b973d128752276d80b903ac2715a96fcab8b2ef2c58ac43bb09f59fc60');
    expect($fingerprint)->toBe((new \ReflectionClassConstant(SignPackageCommand::class, 'KADUPUL_KEY_SHA256'))->getValue());
    expect($details['bits'])->toBe(4096);
    // import_read_package_data() and import_package() pick SHA1 below 200 bytes.
    self::assertGreaterThanOrEqual(200, strlen($pem));
    expect(PackageSigning\is_cacti_public_key($pem . "\n"))->toBeTrue();
    expect(PackageSigning\is_cacti_public_key(PackageSigning\get_public_key_sha256()))->toBeTrue();
    expect(PackageSigning\is_cacti_public_key(self::publicKey(self::key(2048))))->toBeFalse();
});
