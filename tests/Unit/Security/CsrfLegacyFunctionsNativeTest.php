<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 2) . '/Helpers/ChildProcessCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

/*
 * The shipped include/csrf.php functions that legacy pages and plugins call,
 * with a native session and Symfony's token manager: which token each one
 * issues, which tokens a request may carry, and how a refusal ends the
 * request. Each scenario runs in its own process because a refusal exits.
 */

/**
 * @return array{result: array<string, mixed>, body: string, stderr: string}
 */
function csrf_legacy_run(string $scenario): array
{
    $root = dirname(__DIR__, 3);
    $functions = file_get_contents($root . '/lib/functions.php');
    // validate_redirect_url() needs these two lib/functions.php helpers; the
    // rest of that file needs a database.
    $helpers = test_php_function_source($functions, 'is_urlencoded') . test_php_function_source($functions, 'sanitize_uri');
    $program = <<<'PHP'
[, $root, $directory, $scenario] = $argv;
session_save_path($directory);
session_id('csrflegacy' . bin2hex(random_bytes(8)));
session_start();
$_SESSION = in_array($scenario, ['signed-in-check', 'tokens'], true) ? ['sess_user_id' => 7] : [];
$_COOKIE = ['language' => 'en'];
if ($scenario === 'returned-cookie') {
    $_COOKIE[session_name()] = session_id();
}
function __($message) { return $message; }
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/kadupul/graphs.php?id=1';
$_POST = [];
const POLLER_VERBOSITY_DEBUG = 5;
$result = ['session' => session_id()];
function raise_message($name) { $GLOBALS['result']['raised'][] = $name; }
function cacti_log($message) { $GLOBALS['result']['logged'][] = $message; }
PHP . $helpers . <<<'PHP'
require $root . '/lib/html_utility.php';
require $root . '/include/vendor/autoload.php';
require $root . '/include/csrf.php';
register_shutdown_function(function () {
    $GLOBALS['result']['status'] = http_response_code();
    $GLOBALS['result']['session rotated'] = session_id() !== $GLOBALS['result']['session'];
    unset($GLOBALS['result']['session']);
    $GLOBALS['nativeChildCoverageMarkers'][] = 'csrf-legacy-readback';
    print "\n--RESULT--\n" . json_encode($GLOBALS['result'], JSON_THROW_ON_ERROR);
});

// Symfony masks the page token differently on every call, so tokens are
// compared by whether the request accepts them, never by value.
if ($scenario === 'tokens') {
    $page = kadupul_csrf_token();
    $login = kadupul_csrf_login_token();
    $result['login token differs'] = $login !== '' && $login !== $page;
    $_POST = ['_csrf_token' => $login];
    $result['login token as page token'] = kadupul_csrf_request_is_valid();
    $_POST = ['_csrf_token' => $page];
    $result['page token'] = kadupul_csrf_request_is_valid();
    kadupul_csrf_reset();
    $fresh = kadupul_csrf_token();
    $result['old token after reset'] = kadupul_csrf_request_is_valid();
    $_POST = ['_csrf_token' => $fresh];
    $result['new token after reset'] = kadupul_csrf_request_is_valid();
    csrf_conf('rewrite', true);
    csrf_startup();
    $result['buffer'] = csrf_ob_handler('<form method="post"></form>', PHP_OUTPUT_HANDLER_FINAL);
    $result['token after shims'] = kadupul_csrf_request_is_valid();
    $_POST = ['_csrf_token' => csrf_get_tokens()];
    $result['csrf_get_tokens() token'] = kadupul_csrf_request_is_valid();
    session_write_close();
    kadupul_csrf_reset();
    $_POST = ['_csrf_token' => $fresh];
    $result['reset without a session keeps the token'] = kadupul_csrf_request_is_valid();
} elseif ($scenario !== 'installer-xhr') {
    $_POST = ['_csrf_token' => 'forged'];
    // Page output already buffered, at more than one level, is not sent.
    ob_start();
    print 'outer page output';
    ob_start();
    print 'inner page output';
    csrf_check();
    $result['reached page code'] = true;
} else {
    define('KADUPUL_INSTALLER_WEB', true);
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    $config = ['is_web' => true, 'url_path' => '/kadupul/'];
    kadupul_csrf_enforce();
    $result['reached page code'] = true;
}
PHP;
    $directory = sys_get_temp_dir() . '/csrf-legacy-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        $process = proc_open(
            child_coverage_command(
                [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, $root, $directory, $scenario],
                $coverage_dir,
                child_coverage_registration(__FILE__, 'csrf-legacy-' . $scenario, [$scenario, $helpers], ['csrf-legacy-readback'], ['include/csrf.php'], [])
            ),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        expect($process)->not->toBeFalse();
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0);
        child_coverage_collect($coverage_dir);
    } finally {
        array_map('unlink', glob($directory . '/sess_*') ?: []);
        rmdir($directory);
    }

    [$body, $json] = array_pad(explode("\n--RESULT--\n", $stdout, 2), 2, '');

    return ['result' => json_decode($json, true, flags: JSON_THROW_ON_ERROR), 'body' => $body, 'stderr' => $stderr];
}

test('the page token, login token and reset accept only the token they issued', function () {
    $run = csrf_legacy_run('tokens');

    expect($run['stderr'])->toBe('')
        ->and($run['body'])->toBe('')
        ->and($run['result'])->toBe([
            'login token differs' => true,
            'login token as page token' => false,
            'page token' => true,
            'old token after reset' => false,
            'new token after reset' => true,
            'buffer' => '<form method="post"></form>',
            'token after shims' => true,
            'csrf_get_tokens() token' => true,
            'reset without a session keeps the token' => true,
            'status' => false,
            'session rotated' => false,
        ]);
});

test('a signed-in csrf_check() refusal discards buffered output, rotates the session and returns to the same page', function () {
    $run = csrf_legacy_run('signed-in-check');

    expect($run['stderr'])->toBe('')
        ->and($run['body'])->toBe('')
        ->and($run['result'])->toBe([
            'raised' => ['csrf_timeout'],
            'logged' => ['CSRF: Refused a request without a valid token, redirecting to /kadupul/graphs.php'],
            'status' => 302,
            'session rotated' => true,
        ]);
});

test('an installer XMLHttpRequest refusal answers 403 JSON with a fresh page token', function () {
    $run = csrf_legacy_run('installer-xhr');
    $body = json_decode($run['body'], true, flags: JSON_THROW_ON_ERROR);

    expect($run['stderr'])->toBe('')
        ->and(array_keys($body))->toBe(['error', 'token'])
        ->and($body['error'])->toBe('csrf_expired')
        ->and($body['token'])->toBeString()->not->toBe('')->not->toBe('csrf-token')
        ->and($run['result'])->toBe(['status' => 403, 'session rotated' => true]);
});

test('a missing session cookie gives a configuration diagnostic without redirecting', function () {
    $missing = csrf_legacy_run('missing-cookie');
    expect($missing['stderr'])->toBe('')
        ->and($missing['result'])->toBe(['status' => 403, 'session rotated' => true])
        ->and($missing['body'])->toContain('session cookie', 'URL path', 'cookie domain')
        ->not->toContain('page output', 'graphs.php');

    $returned = csrf_legacy_run('returned-cookie');
    expect($returned['stderr'])->toBe('')
        ->and($returned['body'])->toBe('')
        ->and($returned['result']['raised'])->toBe(['csrf_timeout'])
        ->and($returned['result']['status'])->toBe(303);
});
