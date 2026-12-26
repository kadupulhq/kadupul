<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\InstallerCsrfRefresh;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

test('an expired token gets a fresh one before dispatch and preserves session state', function (): void {
    $directory = sys_get_temp_dir() . '/installer-csrf-refresh-' . bin2hex(random_bytes(12));
    $filesystem = new Filesystem();
    $filesystem->mkdir($directory, 0700);
    $program = <<<'PHP'
define('IN_CACTI_INSTALL', true);
define('KADUPUL_INSTALLER_WEB', true);
session_save_path($argv[2]);
session_id('installer-refresh-fixture-session');
session_start();
$original = session_id();
$_SESSION['fixture_selection'] = 'retain';
$_COOKIE = ['PHPSESSID' => $original];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_POST = ['_csrf_token' => 'expired.token.value'];
$config = ['include_path' => $argv[1] . '/include', 'base_path' => $argv[1], 'is_web' => true, 'url_path' => '/'];
$dispatched = false;
register_shutdown_function(static function () use (&$dispatched, $original): void {
    print "\nEVIDENCE=" . json_encode(['status' => http_response_code(), 'session' => session_id(),
        'preserved' => ($_SESSION['fixture_selection'] ?? null) === 'retain',
        'regenerated' => session_id() !== $original, 'dispatched' => $dispatched], JSON_THROW_ON_ERROR);
});
require $argv[1] . '/include/vendor/autoload.php';
require $argv[1] . '/include/csrf.php';
kadupul_csrf_enforce();
$dispatched = true;
PHP;
    try {
        $process = new Process([PHP_BINARY, '-r', $program, dirname(__DIR__, 2), $directory]);
        expect($process->run())->toBe(0, $process->getErrorOutput())
            ->and($process->getErrorOutput())->toBe('');
        [$response, $evidence] = explode("\nEVIDENCE=", $process->getOutput(), 2);
        $body = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
        $state = json_decode($evidence, true, flags: JSON_THROW_ON_ERROR);
        expect($body['error'])->toBe('csrf_expired')
            ->and($body['token'])->toBeString();
        $session = $state['session'];
        unset($state['session']);
        expect($state)->toBe(['status' => 403, 'preserved' => true, 'regenerated' => true, 'dispatched' => false]);

        // The browser retries with the token from the body under the new session.
        $retry = <<<'PHP'
session_save_path($argv[2]);
session_id($argv[3]);
session_start();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['_csrf_token' => $argv[4]];
require $argv[1] . '/include/vendor/autoload.php';
require $argv[1] . '/include/csrf.php';
print kadupul_csrf_request_is_valid() ? 'valid' : 'refused';
PHP;
        foreach ([[$session, 'valid'], ['installer-refresh-fixture-session', 'refused']] as [$id, $outcome]) {
            $check = new Process([PHP_BINARY, '-r', $retry, dirname(__DIR__, 2), $directory, $id, $body['token']]);
            expect($check->run())->toBe(0, $check->getErrorOutput())
                ->and($check->getOutput())->toBe($outcome, $id);
        }
    } finally {
        $filesystem->remove($directory);
    }
});
