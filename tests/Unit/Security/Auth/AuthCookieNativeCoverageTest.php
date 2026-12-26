<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../Helpers/PestCodeCoverageCompatibility.php';

abstract class AuthCookieNativeCoverageFixture extends TestCase
{
    use \PestCodeCoverageCompatibility;

    protected static bool $coverageEvidenceChecked = false;

    public static function lockoutChecks(): iterable
    {
        yield 'enabled locked local account' => [['locked' => 'on'], true, true];
        yield 'unlocked local account' => [[], false, true];
        yield 'disabled locked account handled by caller' => [['locked' => 'on', 'enabled' => ''], false, true];
        yield 'same name in another realm' => [['locked' => 'on', 'account_realm' => 3], false, true];
        yield 'locked directory account' => [['locked' => 'on', 'principal' => 43, 'account_realm' => 3], true, true];
        yield 'string realm remains bound unchanged' => [['locked' => 'on', 'account_realm' => '0'], true, true];
        yield 'different username' => [['locked' => 'on', 'username' => 'foreign'], false, true];
        yield 'missing account' => [['locked' => 'on', 'username' => 'missing'], false, true];
        yield 'existing caller failure retained' => [['prior_error' => true, 'prior_message' => 'prior failure'], false, true];
        foreach ([0, -1, '0.9', '', false, 'invalid'] as $index => $limit) {
            yield 'disabled threshold ' . $index => [['locked' => 'on', 'config' => ['secpass_lockfailed' => $limit]], false, false];
        }
        foreach ([true, '1', '3.9'] as $index => $limit) {
            yield 'enabled threshold ' . $index => [['locked' => 'on', 'config' => ['secpass_lockfailed' => $limit]], true, true];
        }
    }

    public static function recoveries(): iterable
    {
        yield 'expired' => [[], true];
        yield 'recent' => [['age' => 30], false];
        yield 'future failure' => [['age' => -30], false];
        yield 'disabled account' => [['enabled' => ''], false];
        yield 'missing account' => [['username' => 'missing'], false];
        yield 'same name other realm' => [['account_realm' => 3], false];
        yield 'directory principal' => [['principal' => 43, 'account_realm' => '3'], true];
        yield 'disabled before write' => [['disable_after_read' => true], false];
        yield 'new failure before write' => [['failure_after_read' => true], false];
        yield 'write rejected' => [['reject_recovery' => true], false];
        foreach ([0, -1, '0.9', '', 'invalid'] as $index => $limit) {
            yield 'disabled policy ' . $index => [['config' => ['secpass_lockfailed' => $limit, 'secpass_unlocktime' => 1]], false, false];
        }
        yield 'manual unlock only' => [['config' => ['secpass_lockfailed' => 3, 'secpass_unlocktime' => 0]], false];
        yield 'one day cap' => [['age' => 86410, 'config' => ['secpass_lockfailed' => 3, 'secpass_unlocktime' => 3000]], true];
    }

    public static function acceptedCookies(): array
    {
        return array(
            'legacy local username' => array(array(), 42, 0),
            'explicit local username' => array(array('realm' => '0,'), 42, 0),
            'domain username' => array(array('realm' => '3,'), 43, 3),
            'legacy numeric principal' => array(array('identity' => '42'), 42, 0),
            'domain numeric principal' => array(array('identity' => '43', 'realm' => '3,'), 43, 3),
            'current generation token' => array(array('token' => 'v1.' . str_repeat('a', 64) . '.' . hash_hmac('sha256', str_repeat('a', 64), hash('sha256', ''))), 42, 0),
            'token written within the cookie lifetime' => array(array('age_days' => 29), 42, 0),
        );
    }

    public static function refusedCookies(): array
    {
        return array(
            'unknown username' => array(array('identity' => 'unknown')),
            'unknown realm' => array(array('realm' => '4,')),
            'wrong token' => array(array('wrong_token' => true)),
            'wrong host' => array(array('wrong_host' => true)),
            'disabled local account' => array(array('enabled' => '')),
            'locked local account' => array(array('locked' => 'on')),
            'disabled domain account' => array(array('realm' => '3,', 'principal' => 43, 'enabled' => '')),
            'guest account' => array(array('guest' => 42)),
            'cache disabled' => array(array('cache_disabled' => true)),
            'cache table absent' => array(array('missing_table' => true)),
            'cookie absent' => array(array('missing_cookie' => true)),
            'revoked generation token' => array(array('token' => 'v1.' . str_repeat('a', 64) . '.' . hash_hmac('sha256', str_repeat('a', 64), str_repeat('b', 64)))),
            'malformed generation token' => array(array('token' => 'v1.invalid')),
            // GHSA-xq26-f282-f998: a copied cookie must not outlive the 30-day cookie it came from.
            'token older than the cookie lifetime' => array(array('age_days' => 31)),
        );
    }

    public static function revokedCookies(): array
    {
        return array('legacy local' => array(array(), 42), 'explicit local' => array(array('realm' => '0,'), 42), 'explicit domain' => array(array('realm' => '3,'), 43), 'numeric local bypasses name lookup' => array(array('identity' => '42'), 42), 'numeric domain bypasses name lookup' => array(array('identity' => '43', 'realm' => '3,'), 43));
    }

    public static function missingClearIdentities(): array
    {
        return [[['identity' => 'unknown']], [['realm' => '4,']]];
    }

    public static function localPasswordCases(): array
    {
        return [['test-password',true,0], ['wrong-test-password',false,1], ['',false,1], ['test-password',true,0,true], ['wrong-test-password',false,0,true], ['',false,0,true]];
    }

    public static function historyCases(): array
    {
        return [['current-test-password',1,false], ['retained-test-password',1,false], ['expired-test-password',1,true], ['new-test-password',2,true], ['retained-test-password',0,true]];
    }

    public static function domainCases(): array
    {
        return array(
            'existing configured realm' => array(array(), 43, false, array('bind'), 0),
            'matching name in foreign realm is not accepted' => array(array('foreign_realm' => true), null, true, array('bind'), 0),
            'missing template cannot create a principal' => array(array('foreign_realm' => true, 'missing_template' => true), null, true, array('bind'), 0),
            'rejected bind increments only its realm' => array(array('bind_failure' => true), null, true, array('bind'), 1),
            'search failure never attempts bind' => array(array('search_failure' => true), null, true, array(), 0),
            'locked domain account never attempts bind' => array(array('principal' => 43, 'locked' => 'on'), null, true, array(), 0),
        );
    }

    protected function runCookie(array $scenario): array
    {
        $root = dirname(__DIR__, 4);
        $directory = sys_get_temp_dir() . '/native-auth-cookie-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $command = array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'error_reporting=24575', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/auth-cookie-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $directory);
        if ($coverage !== null) {
            $command[] = 'coverage';
        }
        try {
            $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $stderr . $stdout);
            self::assertSame('', $stderr);
            if ($coverage !== null) {
                $reports = glob($directory . '/*.coverage');
                self::assertCount(1, $reports);
                require_once $root . '/tests/Helpers/NativeChildCoverageEvidence.php';
                $requiredHits = array('lib/auth.php');
                if (in_array($scenario['operation'] ?? '', ['lockout-check', 'local-password', 'domain'], true) || ($scenario['lock_during_restore'] ?? false)) {
                    $requiredHits = array_merge($requiredHits, array('src/IdentityAccess/Application/Query/IsAccountLocked.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php'));
                }
                if (($scenario['operation'] ?? '') === 'local-password' && ($scenario['password'] ?? '') === 'test-password') {
                    $requiredHits = array_merge($requiredHits, array('src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php'));
                }
                $childCoverage = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/auth-cookie-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), array('lib/auth.php', 'src/IdentityAccess/Application/Port/LocalLoginPolicy.php', 'src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php', 'src/IdentityAccess/Domain/PasswordComplexity.php', 'src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php', 'src/IdentityAccess/Application/Port/AccountLockoutStatus.php', 'src/IdentityAccess/Application/Query/IsAccountLocked.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php', 'lib/graph_item_choices.php', 'include/global_constants.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php'), array('native-auth-operation-returned', 'credential-and-audit-readback'), $requiredHits);
                if (!self::$coverageEvidenceChecked) {
                    self::assertSame(35, NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/auth-cookie-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), array('lib/auth.php', 'src/IdentityAccess/Application/Port/LocalLoginPolicy.php', 'src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php', 'src/IdentityAccess/Domain/PasswordComplexity.php', 'src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php', 'src/IdentityAccess/Application/Port/AccountLockoutStatus.php', 'src/IdentityAccess/Application/Query/IsAccountLocked.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php', 'lib/graph_item_choices.php', 'include/global_constants.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php'), array('native-auth-operation-returned', 'credential-and-audit-readback'), $requiredHits, 'lib/rrd.php'));
                    self::$coverageEvidenceChecked = true;
                }
                $coverage->merge($childCoverage);
            }
            return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        } finally {
            foreach (glob($directory . '/*.coverage') as $report) {
                if (is_file($report . '.json')) {
                    unlink($report . '.json');
                }
                unlink($report);
            }
            rmdir($directory);
        }
    }
}

pest()->extend(AuthCookieNativeCoverageFixture::class);

dataset('lockout checks', AuthCookieNativeCoverageFixture::lockoutChecks(...));

dataset('recoveries', AuthCookieNativeCoverageFixture::recoveries(...));

dataset('accepted cookies', AuthCookieNativeCoverageFixture::acceptedCookies(...));

dataset('refused cookies', AuthCookieNativeCoverageFixture::refusedCookies(...));

dataset('revoked cookies', AuthCookieNativeCoverageFixture::revokedCookies(...));

dataset('missing clear identities', AuthCookieNativeCoverageFixture::missingClearIdentities(...));

dataset('local password cases', AuthCookieNativeCoverageFixture::localPasswordCases(...));

dataset('history cases', AuthCookieNativeCoverageFixture::historyCases(...));

dataset('domain cases', AuthCookieNativeCoverageFixture::domainCases(...));

test('shared lockout gate preserves policy identity and caller errors', function (array $scenario, bool $locked, bool $queried): void {
    $state = $this->runCookie(['operation' => 'lockout-check'] + $scenario);
    expect($state['result'])->toBe($locked);
    expect($state['error'])->toBe($locked || ($scenario['prior_error'] ?? false));
    expect($state['error_message'])->toBe($locked ? 'Your account has been locked.  Please contact your Administrator.' : ($scenario['prior_message'] ?? ''));
    expect($state['lockout_queries'])->toBe($queried ? [[$scenario['username'] ?? 'alice', $scenario['account_realm'] ?? 0]] : []);
    expect($state['events'])->toBe([]);
    expect($state['audit'])->toBe([]);
    expect($state['failed_attempts'])->toBe([42 => 0, 43 => 0, 44 => 0]);
    foreach ($state['rows'] as $row) {
        expect($row['token'])->toBe($state['old_hash']);
    }
})->with('lockout checks');

test('timed lockout recovery preserves identity and new failures', function (array $scenario, bool $cleared, bool $queried = true): void {
    $scenario += ['config' => ['secpass_lockfailed' => 3, 'secpass_unlocktime' => 1]];
    $state = $this->runCookie(['operation' => 'recover-lockout', 'locked' => 'on'] + $scenario);
    $account = $state['accounts'][($scenario['principal'] ?? 42) === 43 ? 1 : 0];
    expect($state['result'])->toBeNull();
    expect($account['locked'])->toBe($cleared ? '' : 'on');
    expect($account['failed_attempts'])->toBe($cleared ? 0 : ($scenario['failures'] ?? 3) + (int) ($scenario['failure_after_read'] ?? false));
    expect($state['recovery_queries'])->toBe($queried ? [[$scenario['username'] ?? 'alice', $scenario['account_realm'] ?? 0]] : []);
    expect($state['events'])->toBe([]);
    expect($state['audit'])->toBe([]);
    expect($state['issued'])->toBeNull();
    expect($state['accounts'][2]['failed_attempts'])->toBe(0);
})->with('recoveries');

test('lockout is rechecked before remember me rotation', function (): void {
    $state = $this->runCookie(['lock_during_restore' => true]);
    expect($state['result'])->toBeFalse();
    expect($state['error'])->toBeTrue();
    expect($state['lockout_queries'])->toBe([['alice', 0]]);
    expect($state['issued'])->toBeNull();
    expect($state['events'])->toBe([]);
    expect($state['audit'])->toBe([]);
    foreach ($state['rows'] as $row) {
        expect($row['token'])->toBe($state['old_hash']);
    }
});

test('a valid cookie rotates only its persisted principal and audits the actual identity', function (array $scenario, int $principal, int $realm): void {
    $state = $this->runCookie($scenario);
    expect($state['result'])->toBe($principal);
    expect($state['events'])->toBe(array('clear', 'issue'));
    expect($state['identity_queries'])->toHaveCount(isset($scenario['identity']) && is_numeric($scenario['identity']) ? 0 : 2);
    if ($state['identity_queries'] !== array()) {
        foreach ($state['identity_queries'] as $lookup) {
            expect($lookup['params'])->toBe(isset($scenario['realm']) ? array('alice', (string) $realm) : array('alice'));
        }
    }
    expect($state['issued']['id'])->toBe($principal);
    expect($state['issued']['realm'])->toBe($realm);
    self::assertMatchesRegularExpression('/\Av1\.[0-9a-f]{64}\.[0-9a-f]{64}\z/D', $state['issued']['token']);
    $parts = explode('.', $state['issued']['token']);
    expect($parts[2])->toBe(hash_hmac('sha256', $parts[1], hash('sha256', '')));
    expect($state['audit'])->toBe(array(array('user_id' => $principal, 'result' => 2)));
    expect($state['rows'])->toHaveCount(3);
    foreach ($state['rows'] as $row) {
        expect($row['token'])->toBe($row['user_id'] === $principal ? hash('sha512', $state['issued']['token']) : $state['old_hash']);
    }
})->with('accepted cookies');

test('failed token rotation does not authenticate or record success', function (): void {
    $state = $this->runCookie(['refuse_insert' => true]);
    expect($state['result'])->toBeFalse();
    expect($state['issued'])->toBeNull();
    expect($state['events'])->toBe(['clear']);
    expect($state['audit'])->toBe([]);
    expect(array_column($state['rows'], 'user_id'))->toBe([43, 44]);
});

test('a refused cookie cannot rotate credentials or create an authentication audit', function (array $scenario): void {
    $state = $this->runCookie($scenario);
    expect($state['result'])->toBeFalse();
    expect($state['issued'])->toBeNull();
    expect($state['events'])->toBe(array());
    expect($state['audit'])->toBe(array());
    foreach ($state['rows'] as $row) {
        expect($row['token'])->toBe($state['old_hash']);
    }
})->with('refused cookies');

test('clearing a username cookie revokes only its realm and leaves other tokens', function (array $scenario, int $principal): void {
    $state = $this->runCookie(array_merge($scenario, array('operation' => 'clear')));
    expect(array_column($state['rows'], 'user_id'))->toBe(array_values(array_diff(array(42, 43, 44), array($principal))));
    expect($state['events'])->toBe(array('clear'));
    expect($state['identity_queries'])->toHaveCount(isset($scenario['identity']) ? 0 : 1);
    expect($state['issued'])->toBeNull();
    expect($state['audit'])->toBe(array());
})->with('revoked cookies');

test('clearing an unresolved username does not revoke other accounts', function (array $scenario): void {
    $state = $this->runCookie(['operation' => 'clear'] + $scenario);
    expect(array_column($state['rows'], 'user_id'))->toBe([42,43,44]);
    expect($state['events'])->toBe([]);
    expect($state['issued'])->toBeNull();
    expect($state['audit'])->toBe([]);
    expect($state['identity_queries'])->toHaveCount(1);
})->with('missing clear identities');

test('basic account lookup uses its recorded realm without cookie rotation', function (): void {
    $state = $this->runCookie(['operation' => 'basic']);
    expect($state['result']['id'])->toBe(43);
    expect($state['result']['realm'])->toBe(2);
    expect($state['events'])->toBe([]);
    expect($state['audit'])->toBe([]);
});

test('local password verification and lockout stay in the local realm', function (string $password, bool $accepted, int $failed, bool $legacy = false): void {
    $state = $this->runCookie(['operation' => 'local-password','password' => $password,'legacy_schema' => $legacy,'config' => ['secpass_lockfailed' => $legacy ? 0 : 3]]);
    expect($state['result']['id'] ?? null)->toBe($accepted ? 42 : null);
    expect($state['error'])->toBe(!$accepted);
    expect($state['failed_attempts'][42])->toBe($failed);
    expect($state['failed_attempts'][43])->toBe(0);
    expect($state['events'])->toBe([]);
})->with('local password cases');

test('native password history enforces current and retained hashes but expires old hashes', function (string $password, int $history, bool $allowed): void {
    $state = $this->runCookie(['operation' => 'password-history','password' => $password,'config' => ['secpass_history' => $history]]);
    expect($state['result'])->toBe($allowed);
    expect($state['events'])->toBe([]);
    expect($state['audit'])->toBe([]);
})->with('history cases');

test('directory cn search uses only its configured domain row', function (): void {
    $state = $this->runCookie(['operation' => 'domain-cn']);
    expect($state['result'])->toBe(['error_num' => 0,'cn' => ['cn' => 'Fixture User','mail' => 'fixture@example.invalid']]);
    expect($state['events'])->toBe([]);
    $missing = $this->runCookie(['operation' => 'domain-cn','directory_realm' => 1004]);
    expect($state['directory_calls'])->toBe([['username' => 'alice','host' => 'fixture.example','cn' => ['cn','mail']]]);
    expect($missing['result'])->toBeFalse();
    expect($missing['directory_calls'])->toBe([]);
    expect($missing['events'])->toBe([]);
});

test('directory login binds before accepting only the configured realm and scopes lockout', function (array $scenario, ?int $principal, bool $error, array $events, int $failures): void {
    $state = $this->runCookie(array_merge($scenario, array('operation' => 'domain')));
    expect($state['result']['id'] ?? null)->toBe($principal);
    expect($state['error'])->toBe($error);
    expect($state['events'])->toBe($events);
    expect($state['failed_attempts'][43])->toBe($failures);
    expect($state['failed_attempts'][42])->toBe(0);
    expect($state['failed_attempts'][44])->toBe(0);
    expect($state['issued'])->toBeNull();
})->with('domain cases');
