<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\PackageSigningFailure;

use Kadupul\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

use function Kadupul\Tests\isolated;

// kadupul:package:sign calls these functions unqualified, so each case can
// stand one in inside the command's namespace, in its own process.

const KEY_VARIABLE = 'KADUPUL_PACKAGE_SIGNING_KEY';

dataset('failures', function (): array {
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
});

test('a failure is not reported as success', function (string $standIn, string $message): void {
    isolated(function () use ($standIn, $message): void {
        $package = sys_get_temp_dir() . '/kadupul-signing-failure-' . bin2hex(random_bytes(8)) . '.xml.gz';
        file_put_contents($package, gzencode('<xml><files><file><name>Test.xml</name><data>' . base64_encode('<template/>') . '</data></file></files></xml>'));
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        // A fixed string from the data set above, never input.
        eval('namespace Kadupul\Platform\Infrastructure\Symfony\Console; ' . $standIn);
        putenv(KEY_VARIABLE . '=' . $pem);
        $kernel = new Kernel('test', true);
        try {
            $kernel->boot();
            $application = new Application($kernel);
            $application->setAutoExit(false);
            $tester = new ApplicationTester($application);

            expect($tester->run(['command' => 'kadupul:package:sign', 'package' => $package]))->toBe(1, $tester->getDisplay())
                ->and($tester->getDisplay())->toContain($message)
                ->and($tester->getDisplay())->not->toContain('[OK]');
        } finally {
            putenv(KEY_VARIABLE);
            $kernel->shutdown();
            unlink($package);
        }
    });
})->with('failures');
