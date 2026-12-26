<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\Security\Auth\AuthControllerNativeCoverage;

use DOMDocument;
use DOMXPath;
use NativeChildCoverageEvidence;

require_once dirname(__DIR__, 3) . '/Helpers/PestCodeCoverageCompatibility.php';
require_once dirname(__DIR__, 3) . '/Helpers/NativeChildCoverageEvidence.php';

test('malformed login stops before verification and credential publication', function (array $request): void {
    $state = runController(['malformed_login' => true, 'request' => $request]);
    expect($state['status'])->toBe(400)
        ->and($state['html'])->toBe('')
        ->and($state['events'])->toBe([])
        ->and($state['audit'])->toBe([])
        ->and($state['failed_attempts'])->toBe(0);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('sess_user_id', $state['session']);
    expect($state['password_matches_original'])->toBeTrue()
        ->and($state['cache_users'])->toBe([42, 43]);
})->with('malformed logins');

dataset('malformed logins', function (): iterable {
    yield 'username collection' => [['login_username' => ['alice']]];
    yield 'password collection' => [['login_password' => ['fixture-value']]];
    yield 'nested password collection' => [['login_password' => [['fixture-value']]]];
    yield 'realm collection' => [['realm' => ['0']]];
    yield 'invalid scalar realm' => [['realm' => 'invalid']];
});

test('login renders an accessible document heading', function (): void {
    $state = runController(array('render_login' => true, 'request' => array('action' => '', 'login_username' => '')));
    $document = new DOMDocument();
    expect($document->loadHTML($state['html'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING))->toBeTrue();
    $xpath = new DOMXPath($document);
    expect($document->documentElement->getAttribute('lang'))->toBe('en-US')
        ->and($xpath->query('//h1[@class="loginHeading"]')->length)->toBe(1)
        ->and($xpath->evaluate('string(//h1)'))->toBe('User Login')
        ->and($xpath->query('//legend')->length)->toBe(0)
        ->and($xpath->query('//form[@id="login"]//input[@name="login_password"]')->length)->toBe(1);
    // The table only lays out the form, and each control sits under exactly one label.
    expect($xpath->query('//table[@class="cactiLoginTable"][@role="presentation"]')->length)->toBe(1);
    foreach ($xpath->query('//form[@id="login"]//input[@type="text" or @type="password" or @type="checkbox"]') as $input) {
        expect($xpath->query('//label[@for="' . $input->getAttribute('id') . '"]')->length)->toBe(1, $input->getAttribute('id'));
    }
    expect($state['audit'])->toBe(array());
});

test('remembered credential is published after authentication transition', function (): void {
    $state = runController(array(
        'options' => array('auth_cache_enabled' => 'on'),
        'request' => array('remember_me' => 'on'),
    ));

    expect($state['error'])->toBeFalse()
        ->and($state['remember_cookie_had_identity'])->toBeTrue()
        ->and(array_search('AUTH_TRANSITION_COMPLETED', $state['events'], true))->toBeLessThan(array_search('REMEMBER_COOKIE_PUBLISHED', $state['events'], true))
        ->and($state['cache_users'])->toContain(42);
});

test('rejected post credential transition does not publish remembered credential', function (): void {
    $state = runController(array(
        'lock_during_transition' => true,
        'options' => array('auth_cache_enabled' => 'on'),
        'request' => array('remember_me' => 'on'),
    ));

    expect($state['error'])->toBeTrue()
        ->and($state['locked'])->toBe('on')
        ->and($state['remember_cookie_had_identity'])->toBeNull()
        ->and($state['events'])->not->toContain('REMEMBER_COOKIE_PUBLISHED');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('sess_remember_token', $state['session']);
    expect($state['cache_users'])->toBe(array(42, 43));
});

test('login persists authentication decision', function (array $scenario, array $expected): void {
    $state = runController($scenario);
    foreach ($expected as $key => $value) {
        expect($state[$key])->toBe($value, $key);
    }
    if (!$expected['error']) {
        $sessionKeys = array_keys($state['session']);
        sort($sessionKeys);
        expect($sessionKeys)->toBe(array('sess_user_credential', 'sess_user_id'))
            ->and($state['session']['sess_user_id'])->toBe(42)
            ->and($state['credential_valid'])->toBeTrue()
            ->and($state['events'])->toContain('ROTATE_SESSION');
    } else {
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('sess_user_id', $state['session']);
        expect($state['error_message'])->not->toBe('');
    }
    expect($state['other_realm_policy'])->toBe(array('lastlogin' => 0, 'must_change_password' => ''))
        ->and($state['cache_users'])->toBe(array(42, 43))
        ->and($state['session_users'])->toBe(array(42, 43));
})->with('login cases');

dataset('login cases', function (): array {
    return array(
        'valid local login' => array(array(), array('error' => false, 'failed_attempts' => 0, 'lastlogin' => true, 'audit' => array(1))),
        'legacy password rehashed' => array(array('legacy_hash' => true), array('error' => false, 'legacy_hash_retained' => false, 'password_matches_original' => true, 'audit' => array(1))),
        'wrong password increments attempts' => array(array('request' => array('login_password' => 'Wrong1!')), array('error' => true, 'failed_attempts' => 1, 'locked' => '', 'audit' => array(0, 0))),
        'empty password increments attempts' => array(array('request' => array('login_password' => '')), array('error' => true, 'failed_attempts' => 1, 'audit' => array(0, 0))),
        'unknown username' => array(array('request' => array('login_username' => 'missing')), array('error' => true, 'failed_attempts' => 0, 'audit' => array(0))),
        'empty username' => array(array('request' => array('login_username' => '')), array('error' => true, 'failed_attempts' => 0, 'audit' => array(0))),
        'disabled account' => array(array('account' => array('enabled' => '')), array('error' => true, 'failed_attempts' => 0, 'audit' => array(0))),
        'active lockout' => array(array('account' => array('locked' => 'on', 'lastfail' => 'recent')), array('error' => true, 'locked' => 'on', 'lastlogin' => false, 'audit' => array(0))),
        'expired lockout' => array(array('account' => array('locked' => 'on', 'lastfail' => 1, 'failed_attempts' => 3)), array('error' => false, 'locked' => '', 'failed_attempts' => 0, 'audit' => array(1))),
        'threshold locks account' => array(array('request' => array('login_password' => 'Wrong1!'), 'account' => array('failed_attempts' => 2, 'lastfail' => 'recent')), array('error' => true, 'failed_attempts' => 3, 'locked' => 'on', 'audit' => array(0, 0))),
        'no area access' => array(array('no_realm' => true), array('error' => true, 'failed_attempts' => 0, 'audit' => array(1))),
        'group area access' => array(array('no_realm' => true, 'group_realm' => true), array('error' => false, 'audit' => array(1))),
    );
});

test('forced complexity retains authenticated password change handoff', function (bool $allowed): void {
    $state = runController(array('options' => array('secpass_forceold' => 'on', 'secpass_minlen' => 32),
        'account' => array('password_change' => $allowed ? 'on' : '')));
    expect($state['error'])->toBe(!$allowed)
        ->and($state['must_change'])->toBe($allowed ? 'on' : '');
    if ($allowed) {
        expect($state['session']['sess_user_id'])->toBe(42)
            ->and($state['credential_valid'])->toBeTrue()
            ->and($state['session']['sess_change_password'] ?? false)->toBeTrue()
            ->and($state['messages'])->toContain('forced_password')
            ->and($state['audit'])->toBe(array(1));
    } else {
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('sess_user_id', $state['session']);
        expect($state['lastlogin'])->toBeFalse()
            ->and($state['error_message'])->not->toBe('');
    }
    expect($state['other_realm_policy'])->toBe(array('lastlogin' => 0, 'must_change_password' => ''))
        ->and($state['cache_users'])->toBe(array(42, 43))
        ->and($state['session_users'])->toBe(array(42, 43));
})->with('forced password cases');

dataset('forced password cases', function (): array {
    return array('password change permitted' => array(true), 'password change prohibited' => array(false));
});

test('password change preserves or revokes credentials', function (array $request, bool $changed, string $message): void {
    $request = array_merge(array('action' => 'changepassword', 'password' => 'NewCorrect2!', 'password_confirm' => 'NewCorrect2!', 'current_password' => 'Correct1!'), $request);
    $state = runController(array('mode' => 'password', 'request' => $request));
    expect($state['password_matches_new'])->toBe($changed)
        ->and($state['password_matches_original'])->toBe(!$changed)
        ->and($state['cache_users'])->toBe($changed ? array(43) : array(42, 43))
        ->and($state['session_users'])->toBe($changed ? array(43) : array(42, 43));
    if ($changed) {
        expect($state['audit'])->toBe(array(3))
            ->and($state['messages'])->toContain('password_success');
        // The change ends the session itself rather than redirecting to the logout confirmation.
        $teardown = array('logout_pre_session_destroy', 'CLEAR_COOKIES', 'DESTROY_SESSION', 'logout_post_session_destroy');
        expect(array_values(array_intersect($state['events'], $teardown)))->toBe($teardown)
            ->and($state['session'])->toBe(array());
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('sess_user_id', $state['session']);
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('sess_change_password', $state['session']);
    } else {
        expect($state['audit'])->toBe($request['current_password'] === 'Wrong1!' ? array(0) : array())
            ->and($state['password_error'])->toContain($message)
            ->and($state['session']['sess_user_id'])->toBe(42);
    }
})->with('password cases');

test('password change runs every shared complexity rule', function (string $password, string $error): void {
    $state = runController(array(
        'mode' => 'password',
        'options' => array('secpass_reqnum' => 'on', 'secpass_reqmixcase' => 'on', 'secpass_reqspec' => 'on'),
        'request' => array('action' => 'changepassword', 'password' => $password, 'password_confirm' => $password, 'current_password' => 'Correct1!'),
    ));
    if ($error !== '') {
        expect($state['password_error'])->toContain($error)
            ->and($state['password_matches_original'])->toBeTrue()
            ->and($state['messages'])->not->toContain('password_success')
            ->and($state['cache_users'])->toBe(array(42, 43))
            ->and($state['session']['sess_user_id'])->toBe(42);
    } else {
        expect($state['password_matches_new'])->toBeTrue()
            ->and($state['messages'])->toContain('password_success')
            ->and($state['cache_users'])->toBe(array(43));
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('sess_user_id', $state['session']);
    }
    expect($state['other_realm_policy'])->toBe(array('lastlogin' => 0, 'must_change_password' => ''));
})->with('complexity cases');

dataset('complexity cases', function (): array {
    return array(
        'number' => array('LettersOnly!', 'at least 1 numerical character'),
        'case' => array('lowercase1!', 'mix of lower case and upper case'),
        'special' => array('Mixedcase1', 'at least 1 special character'),
        'all requirements met' => array('NewCorrect2!', ''),
    );
});

dataset('password cases', function (): array {
    return array(
        'successful change' => array(array(), true, ''),
        'incorrect current password' => array(array('current_password' => 'Wrong1!'), false, 'current password is not correct'),
        'mismatched confirmation' => array(array('password_confirm' => 'Mismatch2!'), false, 'new passwords do not match'),
        'too short' => array(array('password' => 'x', 'password_confirm' => 'x'), false, 'at least 8'),
        'same as current' => array(array('password' => 'Correct1!', 'password_confirm' => 'Correct1!'), false, 'same as the old password'),
    );
});

test('logout clears session and renders reason', function (string $action, string $reason): void {
    $state = runController(array('mode' => 'logout', 'request' => array('action' => $action)));
    expect($state['session'])->toBe(array())
        ->and($state['events'])->toBe(array('logout_pre_session_destroy', 'CLEAR_COOKIES', 'DESTROY_SESSION', 'logout_post_session_destroy'))
        ->and($state['html'])->toContain($reason)
        ->and($state['audit'])->toBe(array());
})->with('logout cases');

test('logout request boundary', function (string $method, string $token, mixed $action, int $status, bool $form, string $host = 'localhost'): void {
    $state = runController(['mode' => 'logout', 'host' => $host, 'method' => $method, 'csrf' => $token, 'request' => ['action' => $action]]);
    expect($state['status'])->toBe($status)
        ->and($state['events'])->toBe([])
        ->and($state['session']['sess_user_id'])->toBe(42)
        ->and($state['cache_users'])->toBe([42, 43])
        ->and($state['session_users'])->toBe([42, 43]);
    if ($form) {
        $document = new \DOMDocument();
        @$document->loadHTML($state['html']);
        $xpath = new \DOMXPath($document);
        expect($xpath->evaluate('string(//form/@method)'))->toBe('post')
            ->and($xpath->evaluate('string(//form/@action)'))->toBe('/monitoring/logout.php')
            ->and($xpath->evaluate('string(//input[@name="action"]/@value)'))->toBe($action)
            ->and($xpath->evaluate('string(//input[@name="_csrf_token"]/@value)'))->not->toBe('')
            ->and($xpath->evaluate('string(//button)'))->toBe('Logout');
    } else {
        expect($state['html'])->toBe('');
    }
})->with('logout requests');

dataset('logout requests', function (): iterable {
    foreach (['', 'timeout', 'disabled', 'remote'] as $action) {
        yield 'confirm ' . $action => ['GET', 'missing', $action, 200, true];
    }
    yield 'Host header is not reflected into the CSRF form target' => ['GET', 'missing', '', 200, true, 'attacker.example'];
    yield 'HEAD is safe' => ['HEAD', 'missing', 'timeout', 200, false];
    foreach (['missing', 'invalid', 'expired'] as $token) {
        yield $token => ['POST', $token, 'timeout', 403, false];
    }
    yield 'unsupported method' => ['DELETE', 'valid', '', 405, false];
    yield 'array action' => ['POST', 'valid', ['timeout'], 400, false];
});

test('server initiated logout ends the session without starting another', function (): void {
    // Database sessions never store an anonymous session, so a replacement
    // could not carry anything; callers pass the reason in the redirect.
    $state = runController(['mode' => 'end_session']);
    expect($state['events'])->toBe(['logout_pre_session_destroy', 'CLEAR_COOKIES', 'DESTROY_SESSION', 'logout_post_session_destroy'])
        ->and($state['session'])->toBe([]);
});

test('get reports a completed logout without performing one', function (array $scenario, ?string $message): void {
    $state = runController($scenario + ['mode' => 'logout', 'method' => 'GET', 'csrf' => 'missing', 'request' => []]);
    expect($state['status'])->toBe(200)
        ->and($state['events'])->toBe([], 'A GET must never run logout hooks or teardown.');
    $document = new \DOMDocument();
    expect($document->loadHTML($state['html'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING))->toBeTrue();
    $xpath = new \DOMXPath($document);
    if ($message === null) {
        expect($xpath->query('//form[@method="post"]')->length)->toBe(1);
    } else {
        expect($xpath->query('//form')->length)->toBe(0)
            ->and($state['html'])->toContain($message);
    }
})->with('completed logout pages');

test('same origin timeout ends a live session and shows the notice', function (): void {
    // The idle timer lands here by GET when its token is stale or missing.
    $state = runController(['mode' => 'logout', 'method' => 'GET', 'csrf' => 'missing', 'site' => 'same-origin', 'request' => ['action' => 'timeout']]);
    expect($state['status'])->toBe(303)
        ->and($state['events'])->toBe(['logout_pre_session_destroy', 'CLEAR_COOKIES', 'DESTROY_SESSION', 'logout_post_session_destroy'])
        ->and($state['session'])->toBe([]);
});

test('logout without a session or reason redirects home', function (): void {
    $state = runController(['mode' => 'logout', 'method' => 'GET', 'csrf' => 'missing', 'anonymous' => true, 'request' => []]);
    expect($state['status'])->toBe(303)
        ->and($state['events'])->toBe([])
        ->and($state['html'])->toBe('');
});

dataset('completed logout pages', function (): iterable {
    yield 'server remote logout' => [['anonymous' => true, 'request' => ['action' => 'remote']], 'Remote Data Collector'];
    yield 'expired session timeout' => [['anonymous' => true, 'request' => ['action' => 'timeout']], 'session timeout'];
    yield 'live session remote still confirms' => [['request' => ['action' => 'remote']], null];
    yield 'live session disabled still confirms' => [['request' => ['action' => 'disabled']], null];
    yield 'live session timeout still confirms' => [['request' => ['action' => 'timeout']], null];
    yield 'cross-site live session timeout still confirms' => [['site' => 'cross-site', 'request' => ['action' => 'timeout']], null];
    yield 'expired session suspension claim still confirms' => [['anonymous' => true, 'request' => ['action' => 'disabled']], null];
});

dataset('logout cases', function (): array {
    return array('timeout' => array('timeout', 'session timeout'), 'disabled' => array('disabled', 'account suspension'));
});

function runController(array $scenario): array
{
    $root = dirname(__DIR__, 4);
    $directory = sys_get_temp_dir() . '/auth-controller-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    mkdir($directory . '/include', 0700);
    foreach (array('auth', 'global', 'global_session') as $file) {
        file_put_contents($directory . '/include/' . $file . '.php', '<?php');
    }
    $coverage = test()->getTestResultObject()->getCodeCoverage();
    $command = array(PHP_BINARY, '-d', 'memory_limit=2G', '-d', 'auto_prepend_file=', '-d', 'error_reporting=24575', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/auth-controller-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $directory);
    if ($coverage !== null) {
        $command[] = 'coverage';
    }
    try {
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        expect($process)->toBeResource();
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stderr . $stdout)
            ->and($stderr)->toBe('');
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $sources = array('tests/Unit/Security/Auth/AuthControllerNativeCoverageTest.php', 'composer.lock', 'tests/composer.lock', 'include/csrf.php', 'src/Platform/Infrastructure/Legacy/LegacyRequestForgeryGuard.php', 'src/Platform/Application/Port/RequestForgeryProtection.php', 'src/Platform/Infrastructure/Symfony/Csrf/SymfonyRequestForgeryProtection.php', 'src/Platform/Infrastructure/Symfony/Csrf/CsrfTokenIds.php', 'tests/Fixtures/auth-controller-native.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/auth.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php', 'src/IdentityAccess/Application/Port/LocalCredentials.php', 'src/IdentityAccess/Application/Command/VerifyLocalCredentials.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeLocalCredentials.php', 'src/IdentityAccess/Application/Port/LocalLoginPolicy.php', 'src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php', 'src/IdentityAccess/Domain/PasswordComplexity.php', 'src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php', 'src/IdentityAccess/Application/Port/AccountLockoutStatus.php', 'src/IdentityAccess/Application/Query/IsAccountLocked.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php', 'src/IdentityAccess/Application/Command/TransitionAuthenticationSession.php', 'src/IdentityAccess/Application/Port/AuthenticationTransitionAccounts.php', 'src/IdentityAccess/Application/Port/AuthenticationTransitionSession.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeAuthenticationTransitionAccounts.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeAuthenticationTransitionSession.php', 'auth_login.php', 'src/IdentityAccess/Infrastructure/Symfony/LoginPageRenderer.php', 'templates/identity_access/login.html.twig', 'config/services.yaml', 'auth_changepassword.php', 'src/IdentityAccess/Infrastructure/Symfony/ChangePasswordPage.php', 'templates/identity_access/change_password.html.twig', 'logout.php', 'src/Platform/Infrastructure/Symfony/LegacyLogoutPage.php', 'src/Platform/Infrastructure/Symfony/NativeLogoutPage.php', 'src/Platform/Infrastructure/Symfony/Controller/LogoutMessageController.php', 'templates/platform/logout_message.html.twig', 'lib/ldap.php', 'include/global_constants.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php');
            $mode = $scenario['mode'] ?? 'login';
            $controller = array('login' => 'auth_login.php', 'password' => 'auth_changepassword.php', 'logout' => 'logout.php', 'end_session' => 'lib/auth.php')[$mode];
            $markers = array('auth-controller-observed:' . $mode, 'auth-controller-persisted-state-readback');
            $hits = $mode === 'logout' ? [$controller, 'src/Platform/Infrastructure/Symfony/LegacyLogoutPage.php'] : array_values(array_unique(['lib/auth.php', $controller]));
            if ($scenario['malformed_login'] ?? false) {
                // Shape refusal precedes any authentication helper execution.
                $hits = [$controller];
            }
            if ($scenario['render_login'] ?? false) {
                $hits[] = 'src/IdentityAccess/Infrastructure/Symfony/LoginPageRenderer.php';
            }
            if ($scenario === [] || ($scenario['legacy_hash'] ?? false) || isset($scenario['options']['secpass_forceold'])) {
                $hits[] = 'src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php';
                $hits[] = 'src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php';
            }
            if (isset($scenario['options']['secpass_forceold'])) {
                $hits[] = 'src/IdentityAccess/Domain/PasswordComplexity.php';
                $hits[] = 'src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php';
            }
            if ($scenario === [] || ($scenario['legacy_hash'] ?? false)) {
                $hits[] = 'src/IdentityAccess/Application/Query/IsAccountLocked.php';
                $hits[] = 'src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php';
                $hits[] = 'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php';
                $hits[] = 'src/IdentityAccess/Application/Command/VerifyLocalCredentials.php';
                $hits[] = 'src/IdentityAccess/Infrastructure/Legacy/NativeLocalCredentials.php';
            }
            if ($mode === 'login' && ($scenario === [] || ($scenario['legacy_hash'] ?? false)
                || ($scenario['group_realm'] ?? false) || ($scenario['lock_during_transition'] ?? false))) {
                $hits = array_merge($hits, array(
                    'src/IdentityAccess/Application/Command/TransitionAuthenticationSession.php',
                    'src/IdentityAccess/Infrastructure/Legacy/NativeAuthenticationTransitionAccounts.php',
                    'src/IdentityAccess/Infrastructure/Legacy/NativeAuthenticationTransitionSession.php',
                ));
            }
            // A GET or HEAD logout renders the page unless logout.php redirects first:
            // a live same-origin timeout ends the session, and an anonymous request
            // without a reason has nothing to confirm.
            $logoutAction = $scenario['request']['action'] ?? '';
            $anonymous = $scenario['anonymous'] ?? false;
            $logoutRedirects = ($logoutAction === 'timeout' && !$anonymous && ($scenario['site'] ?? '') === 'same-origin')
                || ($logoutAction === '' && $anonymous);
            if ($mode === 'logout' && !$logoutRedirects && (!isset($scenario['method']) || $scenario['method'] === 'GET' || $scenario['method'] === 'HEAD')) {
                $hits = array_merge($hits, ['src/Platform/Infrastructure/Symfony/NativeLogoutPage.php', 'src/Platform/Infrastructure/Symfony/Controller/LogoutMessageController.php']);
            }
            $arguments = array($reports[0], $root, 'tests/Fixtures/auth-controller-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $sources, $markers, $hits);
            $measured = NativeChildCoverageEvidence::load(...$arguments);
            static $verifiedOmissions = false;
            if (!$verifiedOmissions) {
                expect(NativeChildCoverageEvidence::verifyRejections(...array_merge($arguments, array('lib/boost.php'))))->toBe(count($sources) + 12);
                $verifiedOmissions = true;
            }
            $coverage->merge($measured);
        }
        return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    } finally {
        foreach (glob($directory . '/child-*') as $report) {
            unlink($report);
        }
        foreach (glob($directory . '/sess_*') as $file) {
            unlink($file);
        }
        foreach (glob($directory . '/include/*') as $file) {
            unlink($file);
        }
        rmdir($directory . '/include');
        rmdir($directory);
    }
}
