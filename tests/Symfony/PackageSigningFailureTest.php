<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * kadupul:package:sign calls these functions unqualified, so each case can
 * stand one in inside the command's namespace, in its own process.
 */
final class PackageSigningFailureTest extends TestCase
{
    private const string KEY_VARIABLE = 'KADUPUL_PACKAGE_SIGNING_KEY';

    /** @return array<string, array{string, string}> */
    public static function failures(): array
    {
        return [
            'the signed package cannot be compressed' => [
                'function gzencode(string $data, int $level = -1): false { return false; }',
                'Cannot write ',
            ],
            // The first call checks the key; the second reads it back to fingerprint it.
            'the public key cannot be decoded' => [
                'function openssl_pkey_get_details(\OpenSSLAsymmetricKey $key): array { static $calls = 0; return ++$calls === 1 ? \openssl_pkey_get_details($key) : ["key" => "not base64!"]; }',
                'Cannot decode signing public key.',
            ],
        ];
    }

    #[DataProvider('failures')]
    #[RunInSeparateProcess]
    public function testAFailureIsNotReportedAsSuccess(string $standIn, string $message): void
    {
        $package = sys_get_temp_dir() . '/kadupul-signing-failure-' . bin2hex(random_bytes(8)) . '.xml.gz';
        file_put_contents($package, gzencode('<xml><files><file><name>Test.xml</name><data>' . base64_encode('<template/>') . '</data></file></files></xml>'));
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        // A fixed string from the data set above, never input.
        eval('namespace Kadupul\Platform\Infrastructure\Symfony\Console; ' . $standIn);
        putenv(self::KEY_VARIABLE . '=' . $pem);
        $kernel = new Kernel('test', true);
        try {
            $kernel->boot();
            $application = new Application($kernel);
            $application->setAutoExit(false);
            $tester = new ApplicationTester($application);

            self::assertSame(1, $tester->run(['command' => 'kadupul:package:sign', 'package' => $package]), $tester->getDisplay());
            self::assertStringContainsString($message, $tester->getDisplay());
            self::assertStringNotContainsString('[OK]', $tester->getDisplay());
        } finally {
            putenv(self::KEY_VARIABLE);
            $kernel->shutdown();
            unlink($package);
        }
    }
}
