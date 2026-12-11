<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The deprecated csrf-magic functions in include/csrf.php that third-party
 * plugins call. They must carry and check the Symfony page token.
 */
final class CsrfMagicCompatibilityTest extends TestCase
{
    private const CHILD = <<<'PHP'
[, $root, $directory] = $argv;
session_save_path($directory);
session_id('shimfixture' . bin2hex(random_bytes(8)));
session_start();
$_SESSION = ['sess_user_id' => 7];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [];
require $root . '/include/vendor/autoload.php';
require $root . '/include/csrf.php';

$token = csrf_get_tokens();
$result = ['token' => $token !== '' && $token !== 'csrf-token', 'refused' => csrf_check(false)];
$_POST['__csrf_magic'] = $token;
$result['legacy field'] = csrf_check(false);
$_POST = ['_csrf_token' => kadupul_csrf_token()];
$result['field from new name'] = csrf_check();
$_POST = ['_csrf_token' => csrf_get_tokens()];
$result['shim token'] = kadupul_csrf_request_is_valid();
csrf_conf('rewrite', true);
csrf_startup();
$result['buffer'] = csrf_ob_handler('<form method="post"></form>', PHP_OUTPUT_HANDLER_FINAL);
print json_encode($result, JSON_THROW_ON_ERROR);
PHP;

    public function testTheDeprecatedFunctionsUseTheSymfonyPageToken(): void
    {
        $directory = sys_get_temp_dir() . '/csrf-shim-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        try {
            $process = new Process([PHP_BINARY, '-r', self::CHILD, dirname(__DIR__, 3), $directory], timeout: 30);
            self::assertSame(0, $process->run(), $process->getErrorOutput());
            self::assertSame('', $process->getErrorOutput());
            self::assertSame([
                'token' => true,
                'refused' => false,
                'legacy field' => true,
                'field from new name' => true,
                'shim token' => true,
                'buffer' => '<form method="post"></form>',
            ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        } finally {
            array_map('unlink', glob($directory . '/sess_*') ?: []);
            rmdir($directory);
        }
    }
}
