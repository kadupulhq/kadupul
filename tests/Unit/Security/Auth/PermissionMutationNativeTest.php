<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../Helpers/PestCodeCoverageCompatibility.php';

abstract class PermissionMutationNativeFixture extends TestCase
{
    use \PestCodeCoverageCompatibility;

    protected static bool $evidenceChecked = false;

    public static function singleAssociationCases(): array
    {
        $cases = array();
        foreach (array(array(false, true), array(false, false), array(true, false)) as [$group, $associate]) {
            foreach (array(false, true) as $caller) {
                foreach (array('', 'epoch', 'mismatch') as $failure) {
                    $cases[] = array(array('group' => $group, 'associate' => $associate, 'caller' => $caller, 'failure' => $failure));
                }
            }
        }
        return $cases;
    }

    public static function deleteReceiptCases(): array
    {
        $cases = array();
        foreach (array(false, true) as $group) {
            foreach (array(false, true) as $caller) {
                foreach (array('typed', 'membership') as $kind) {
                    $cases[] = array(array('group' => $group, 'caller' => $caller, 'kind' => $kind, 'absent' => true));
                }
                foreach (array(false, -1, '1', null) as $outcome) {
                    $cases[] = array(array('group' => $group, 'caller' => $caller, 'affected_outcome' => $outcome));
                }
            }
        }
        return $cases;
    }

    public static function mixedDeleteCases(): array
    {
        $cases = array();
        foreach (array(false, true) as $group) {
            foreach (array(false, true) as $caller) {
                foreach (array(array(999, 100), array(100, 999)) as $selected) {
                    $cases[] = array(array('group' => $group, 'caller' => $caller, 'selected' => $selected));
                }
            }
        }
        return $cases;
    }

    public static function cases(): array
    {
        $cases = array();
        foreach (array(false, true) as $group) {
            foreach (array('typed', 'membership', 'policy') as $kind) {
                foreach (array('', 'epoch', 'mismatch') as $failure) {
                    foreach (array(false, true) as $caller) {
                        $cases[($group ? 'group ' : 'user ') . $kind . ' ' . $failure . ($caller ? ' caller' : '')] = array(array('group' => $group, 'kind' => $kind, 'failure' => $failure, 'caller' => $caller, 'failed_user' => $group && $kind !== 'membership' ? 44 : 42));
                    }
                }
            }
        }
        foreach (array(0, 4294967295) as $epoch) {
            $cases['uint32 epoch ' . $epoch] = array(array('epoch' => $epoch));
        }
        $cases['legacy false mutation outcome'] = array(array('failure' => 'mutation'));
        foreach (array(false, true) as $caller) {
            $cases['remembered login expiry failure' . ($caller ? ' caller' : '')] = array(array('failure' => 'token', 'caller' => $caller));
        }
        return $cases;
    }

    public static function batchCases(): array
    {
        return array('user' => array(false, 2), 'group with 2500 members' => array(true, 2500));
    }

    /** A permission change that advanced a user's epoch also expires that user's remembered logins (upstream Cacti #7600). */
    protected static function assertRememberedLoginsFollowEpochs(array $state): void
    {
        $epochs = array_column($state['epochs'], 'reset_perms', 'id');
        $unchanged = array();
        foreach ($state['initial_epochs'] as $id => $epoch) {
            if ((int) $epochs[$id] === (int) $epoch) {
                $unchanged[] = (int) $id;
            }
        }
        self::assertSame($unchanged, $state['remembered']);
    }

    protected function runNative(array $scenario): array
    {
        $root = dirname(__DIR__, 4);
        $directory = sys_get_temp_dir() . '/permission-mutation-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $encoded = json_encode($scenario, JSON_THROW_ON_ERROR);
        $command = array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'error_reporting=24575', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/permission-mutation-native.php', $encoded, $directory);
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
                $sources = array('src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php', 'src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php', 'lib/auth.php', 'lib/database.php', 'include/global_constants.php', 'tests/Unit/Security/Auth/PermissionMutationNativeTest.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php');
                $markers = array('mutation-and-epochs-readback', 'transaction-ownership-readback');
                $hits = array('src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php');
                if (!in_array($scenario['failure'] ?? '', array('myisam', 'shadow'), true)) {
                    $hits[] = 'lib/database.php';
                }
                if (in_array($scenario['kind'] ?? '', array('batch', 'single'), true)) {
                    $hits[] = 'src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php';
                }
                $child = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/permission-mutation-native.php', $encoded, $sources, $markers, $hits);
                if (!self::$evidenceChecked) {
                    self::assertSame(29, NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/permission-mutation-native.php', $encoded, $sources, $markers, $hits, 'lib/rrd.php'));
                    self::$evidenceChecked = true;
                }
                $coverage->merge($child);
            }
            return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        } finally {
            foreach (glob($directory . '/*') as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }
}

pest()->extend(PermissionMutationNativeFixture::class);

dataset('single association cases', PermissionMutationNativeFixture::singleAssociationCases(...));

dataset('delete receipt cases', PermissionMutationNativeFixture::deleteReceiptCases(...));

dataset('mixed delete cases', PermissionMutationNativeFixture::mixedDeleteCases(...));

dataset('cases', PermissionMutationNativeFixture::cases(...));

dataset('batch cases', PermissionMutationNativeFixture::batchCases(...));

test('single association writes retain atomic epochs and caller ownership', function (array $scenario): void {
    $scenario['engine'] = getenv('PERMISSION_MUTATION_TEST_ENGINE') ?: 'sqlite';
    $scenario['kind'] = 'single';
    $state = $this->runNative($scenario);
    self::assertRememberedLoginsFollowEpochs($state);
    $failed = $scenario['failure'] !== '';
    expect($state['result'])->toBe(!$failed);
    expect($state['error'])->toBeNull();
    expect($state['transaction_open'])->toBe($scenario['caller']);
    expect(array_map('intval', array_column($state['epochs'], 'reset_perms')))->toBe(array(0, $failed ? 7 : 8, 7, !$failed && $scenario['group'] ? 8 : 7));
    $column = $scenario['group'] ? 'group_id' : 'user_id';
    $expected = array(array($column => 42, 'item_id' => 100, 'type' => 1), array($column => 42, 'item_id' => 101, 'type' => 1), array($column => 43, 'item_id' => 100, 'type' => 1));
    if (!$failed) {
        if ($scenario['associate']) {
            array_splice($expected, 2, 0, array(array($column => 42, 'item_id' => 102, 'type' => 1)));
        } else {
            array_shift($expected);
        }
    }
    expect($state['permissions'])->toBe($expected);
    expect($state['memberships'])->toHaveCount(3);
    expect($state['session'])->toBe($state['initial_session']);
    expect($state['messages'])->toBe(array());
    if ($scenario['caller']) {
        expect($state['caller_work'])->toBe(1);
        expect($state['rollback_caller_work'])->toBe(0);
        expect($state['rollback_permissions'])->toBe(2);
    }
})->with('single association cases');

test('absent deletes and unconfirmed receipts preserve state', function (array $scenario): void {
    $scenario['engine'] = getenv('PERMISSION_MUTATION_TEST_ENGINE') ?: 'sqlite';
    $scenario['self'] = true;
    $state = $this->runNative($scenario);
    self::assertRememberedLoginsFollowEpochs($state);
    expect($state['result'])->toBe(!array_key_exists('affected_outcome', $scenario));
    expect($state['error'])->toBeNull();
    expect($state['transaction_open'])->toBe($scenario['caller']);
    expect(array_map('intval', array_column($state['epochs'], 'reset_perms')))->toBe(array(0, 7, 7, 7));
    expect($state['permissions'])->toHaveCount(3);
    expect($state['memberships'])->toHaveCount(3);
    expect($state['session'])->toBe($state['initial_session']);
    expect($state['messages'])->toBe(array());
    if ($scenario['caller']) {
        expect($state['caller_work'])->toBe(1);
        expect($state['rollback_caller_work'])->toBe(0);
    }
})->with('delete receipt cases');

test('noop selections do not consume the real mutations epoch', function (array $scenario): void {
    $scenario['engine'] = getenv('PERMISSION_MUTATION_TEST_ENGINE') ?: 'sqlite';
    $scenario['kind'] = 'mixed';
    $scenario['self'] = true;
    $state = $this->runNative($scenario);
    self::assertRememberedLoginsFollowEpochs($state);
    expect($state['result'])->toBe('permsg');
    expect($state['error'])->toBeNull();
    expect($state['transaction_open'])->toBe($scenario['caller']);
    expect(array_map('intval', array_column($state['epochs'], 'reset_perms')))->toBe(array(0, 8, 7, $scenario['group'] ? 8 : 7));
    expect($state['permissions'])->toHaveCount(2);
    expect($state['session'])->toBe($scenario['group'] ? $state['initial_session'] : array('sess_user_id' => 42));
    expect($state['messages'])->toBe(array());
    if ($scenario['caller']) {
        expect($state['caller_work'])->toBe(1);
        expect($state['rollback_caller_work'])->toBe(0);
    }
})->with('mixed delete cases');

test('atomic mutation and epoch outcomes', function (array $scenario): void {
    $scenario['engine'] = getenv('PERMISSION_MUTATION_TEST_ENGINE') ?: 'sqlite';
    $state = $this->runNative($scenario);
    self::assertRememberedLoginsFollowEpochs($state);
    $failure = $scenario['failure'] ?? '';
    $failed = $failure !== '';
    expect($state['result'])->toBe(!$failed);
    expect($state['transaction_open'])->toBe($scenario['caller'] ?? false);
    expect($state['error'])->toBeNull();
    $epochs = array_column($state['epochs'], 'reset_perms', 'id');
    $old = $scenario['epoch'] ?? 7;
    expect((int) $epochs[42])->toBe($failed ? $old : ($old === 4294967295 ? 1 : $old + 1));
    expect((int) $epochs[41])->toBe(0);
    expect((int) $epochs[43])->toBe(7);
    $group = $scenario['group'] ?? false;
    $kind = $scenario['kind'] ?? 'typed';
    expect((int) $epochs[44])->toBe(!$failed && $group && $kind !== 'membership' ? 8 : 7);
    expect($state['permissions'])->toHaveCount(!$failed && $kind === 'typed' ? 2 : 3);
    expect($state['memberships'])->toHaveCount(!$failed && $kind === 'membership' ? 2 : 3);
    expect($state['policy'])->toBe(!$failed && $kind === 'policy' ? 1 : 2);
    if ($scenario['caller'] ?? false) {
        expect($state['caller_work'])->toBe(1);
        expect($state['rollback_caller_work'])->toBe(0);
        expect($state['rollback_permissions'])->toBe(2);
    }
    if ($kind === 'membership' && !$group) {
        $queries = $state['first_mutation_queries'];
        $groupLock = array_search('SELECT id FROM user_auth_group WHERE id = ?' . ($scenario['engine'] === 'sqlite' ? '' : ' FOR UPDATE'), $queries, true);
        $userLock = array_search('SELECT id, reset_perms FROM user_auth WHERE id IN (?) ORDER BY id' . ($scenario['engine'] === 'sqlite' ? '' : ' FOR UPDATE'), $queries, true);
        self::assertIsInt($groupLock);
        self::assertIsInt($userLock);
        self::assertLessThan($userLock, $groupLock);
    }
})->with('cases');

test('maximum configured batch has bounded metadata and epoch work', function (bool $group, int $members): void {
    $scenario = array('engine' => getenv('PERMISSION_MUTATION_TEST_ENGINE') ?: 'sqlite', 'kind' => 'batch', 'group' => $group, 'size' => 5000, 'members' => $members);
    $state = $this->runNative($scenario);
    self::assertRememberedLoginsFollowEpochs($state);
    expect($state['result'])->toBe('permsg');
    expect($state['error'])->toBeNull();
    expect($state['transaction_open'])->toBeFalse();
    expect($state['permissions'])->toHaveCount(1);
    expect((int) array_column($state['epochs'], 'reset_perms', 'id')[42])->toBe(8);
    // Remembered-login expiry adds one statement per 1000-user epoch chunk.
    self::assertLessThanOrEqual(3 * $scenario['size'] + 20 + intdiv($members + 999, 1000), $state['mutation_queries']);
    expect($state['messages'])->toBe(array());
    if ($group) {
        expect($state['epochs'])->toHaveCount($members + 2);
        foreach ($state['epochs'] as $account) {
            expect((int) $account['reset_perms'])->toBe($account['id'] == 41 ? 0 : ($account['id'] == 43 ? 7 : 8));
        }
    }
})->with('batch cases');

test('failure in later epoch chunk rolls back earlier chunk and permission', function (): void {
    $state = $this->runNative(array('engine' => getenv('PERMISSION_MUTATION_TEST_ENGINE') ?: 'sqlite', 'group' => true, 'members' => 2500, 'failure' => 'epoch', 'failed_user' => 1500));
    self::assertRememberedLoginsFollowEpochs($state);
    expect($state['result'])->toBeFalse();
    expect($state['permissions'])->toHaveCount(3);
    expect($state['transaction_open'])->toBeFalse();
    expect($state['epochs'])->toHaveCount(2502);
    foreach ($state['epochs'] as $account) {
        expect((int) $account['reset_perms'])->toBe($account['id'] == 41 ? 0 : 7);
    }
});

test('supported engine refuses nontransactional and temporary tables before mutation', function (): void {
    $engine = getenv('PERMISSION_MUTATION_TEST_ENGINE');
    if (!$engine) {
        self::markTestSkipped('Actual MySQL/MariaDB table-contract cases require the isolated engine runner.');
    }
    foreach (array('myisam', 'shadow') as $failure) {
        $state = $this->runNative(array('engine' => $engine, 'failure' => $failure));
        expect($state['result'])->toBeFalse();
        expect($state['error'])->toBe(RuntimeException::class);
        expect($state['permissions'])->toHaveCount(3);
        expect($state['transaction_open'])->toBeFalse();
    }
});
