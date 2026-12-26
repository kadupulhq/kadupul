<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 3) . '/Helpers/PestCodeCoverageCompatibility.php';

use PHPUnit\Framework\TestCase;

abstract class AdminPermissionPersistenceNativeCoverageFixture extends TestCase
{
    use \PestCodeCoverageCompatibility;

    protected static bool $coverageEvidenceChecked = false;

    protected static bool $parentCoverageEvidenceChecked = false;

    protected static bool $userCoverageEvidenceChecked = false;

    public static function affectedUserCases(): iterable
    {
        foreach (array(false, true) as $group) {
            foreach (array(false, true) as $associate) {
                foreach (array(false, true) as $missing) {
                    foreach (array(false, true) as $caller) {
                        yield ($group ? 'group ' : 'user ') . ($associate ? 'add ' : 'remove ') . ($missing ? 'missing ' : 'present ') . ($caller ? 'caller' : 'owned') => array($group, $associate, $missing, $caller);
                    }
                }
            }
        }
    }

    public static function affectedUserReadFaults(): iterable
    {
        foreach (array(false, true) as $group) {
            foreach (array('early', 'late') as $fault) {
                foreach (array(false, true) as $caller) {
                    yield ($group ? 'group ' : 'user ') . $fault . ($caller ? ' caller' : ' owned') => array($group, $fault, $caller);
                }
            }
        }
    }

    public static function affectedUserCleanupFaults(): iterable
    {
        foreach (array(false, true) as $group) {
            foreach (array(false, true) as $caller) {
                yield ($group ? 'group ' : 'user ') . ($caller ? 'caller' : 'owned') => array($group, $caller, true);
            }
            foreach (array('executed-hy000', 'not-executed-hy000', 'active') as $fault) {
                yield ($group ? 'group ' : 'user ') . $fault => array($group, $fault !== 'active', $fault);
            }
        }
    }

    public static function reverseMembershipCases(): iterable
    {
        foreach (array(false, true) as $associate) {
            foreach (array(false, true) as $missing) {
                foreach (array(false, true) as $caller) {
                    yield ($associate ? 'add' : 'remove') . ($missing ? ' missing' : ' present') . ($caller ? ' caller' : ' owned') => array($associate, $missing, $caller);
                }
            }
        }
    }

    public static function parentCleanupFailures(): iterable
    {
        foreach (array(array(true, 'bulk'), array(false, 'membership')) as [$group, $operation]) {
            foreach (array(false, true) as $caller) {
                yield ($group ? 'group ' : 'user ') . $operation . ($caller ? ' caller' : ' owned') => array($group, $operation, $caller, true);
            }
            foreach (array('executed-hy000', 'not-executed-hy000', 'active') as $fault) {
                $caller = $fault !== 'active';
                yield ($group ? 'group ' : 'user ') . $operation . ' ' . $fault => array($group, $operation, $caller, $fault);
            }
        }
    }

    public static function parentReadFaults(): iterable
    {
        foreach (array('early', 'late') as $fault) {
            foreach (array(false, true) as $caller) {
                yield $fault . ($caller ? ' caller' : ' owned') => array($fault, $caller);
            }
        }
    }

    public static function groupParentCases(): iterable
    {
        foreach (array('remove', 'bulk', 'membership') as $operation) {
            foreach (array(false, true) as $missing) {
                foreach (array(false, true) as $caller) {
                    foreach (array(false, true) as $empty) {
                        yield $operation . ($missing ? ' missing' : ' present') . ($caller ? ' caller' : ' owned') . ($empty ? ' empty' : ' selected') => array($operation, $missing, $caller, $empty);
                    }
                }
            }
        }
    }

    public static function epochFailureCases(): array
    {
        $cases = array();
        foreach (array(false, true) as $group) {
            foreach (array('bulk', 'membership') as $operation) {
                foreach (array('epoch_failure', 'epoch_mismatch') as $failure) {
                    foreach (array(false, true) as $caller) {
                        $cases[($group ? 'group ' : 'user ') . $operation . ' ' . $failure . ($caller ? ' caller transaction' : '')] = array($group, $operation, $failure, $caller);
                    }
                }
            }
        }
        return $cases;
    }

    public static function epochPartialCases(): array
    {
        return array('failed epoch first' => array(array(42,44)), 'failed epoch last' => array(array(44,42)));
    }

    public static function bulkCases(): array
    {
        $cases = [];
        foreach ([false, true] as $group) {
            foreach (['graph' => 1, 'tree' => 2, 'host' => 3, 'template' => 4, 'membership' => 0] as $kind => $type) {
                foreach ([false, true] as $replace) {
                    foreach ([false, true] as $self) {
                        $cases[] = [$group, $kind, $type, $replace, $self];
                    }
                }
            }
        }
        return $cases;
    }

    public static function failedMutationCases(): array
    {
        $cases = [];
        foreach ([false, true] as $group) {
            foreach (['graph', 'tree', 'template'] as $kind) {
                $cases[] = [$group, 'bulk', false, false, false, $kind];
            }
            foreach (['bulk', 'membership'] as $operation) {
                foreach ([false, true] as $replace) {
                    foreach ([false, true] as $partial) {
                        $cases[] = [$group, $operation, $replace, $partial];
                        if ($partial) {
                            $cases[] = [$group, $operation, $replace, true, true];
                        }
                    }
                }
            }
        }
        return $cases;
    }

    public static function absentDeleteCases(): array
    {
        return ['user' => [false], 'group' => [true]];
    }

    public static function emptySelectionCases(): array
    {
        return [[false, 'bulk'], [true, 'bulk'], [false, 'membership'], [true, 'membership']];
    }

    protected static function coverageSources(): array
    {
        return array('src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php', 'src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php', 'tests/Unit/Security/Auth/AdminPermissionPersistenceNativeCoverageTest.php', 'tests/Unit/Security/Auth/AdminPolicyAndMembershipNativeCoverageTest.php', 'lib/auth.php', 'include/global_constants.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php');
    }

    protected function runController(array $scenario): array
    {
        $root = dirname(__DIR__, 4);
        $directory = sys_get_temp_dir() . '/admin-permission-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        mkdir($directory . '/include', 0700);
        file_put_contents($directory . '/include/auth.php', '<?php');
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $command = [PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-d', 'error_reporting=24575', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/admin-permission-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $directory];
        if ($coverage !== null) {
            $command[] = 'coverage';
        }
        try {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
            if ($scenario['parent_cleanup_failure'] ?? false) {
                self::assertNotSame(0, $status, $stderr . $stdout);
                self::assertStringContainsString(($scenario['affected_user_missing'] ?? false) ? 'MissingPermissionUser: Permission user does not exist.' : 'MissingPermissionGroup: Permission group does not exist.', $stderr);
            } elseif (isset($scenario['parent_read_fault']) && !($scenario['user_read_fault'] ?? false)) {
                // An unread parent is no missing parent: the worker answers "failed".
                self::assertNotSame(0, $status, $stderr . $stdout);
                self::assertStringContainsString('PermissionEpochFailure: Permission mutation read failed.', $stderr);
            } else {
                self::assertSame(0, $status, $stderr . $stdout);
                self::assertSame('', $stderr);
            }
            if ($coverage !== null) {
                $reports = glob($directory . '/*.coverage');
                self::assertCount(1, $reports);
                require_once $root . '/tests/Helpers/NativeChildCoverageEvidence.php';
                $markers = array('admin-state-readback', 'permission-epoch-checked', 'mutation-sql-outcomes-readback');
                if (!str_starts_with(getenv('KADUPUL_ADMIN_PERMISSION_TEST_DSN') ?: 'sqlite:', 'mysql:')) {
                    $markers[] = 'next-request-epoch-checked';
                }
                $hits = array('lib/auth.php', 'src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php');
                if ($scenario['group'] || !isset($scenario['selected']) || $scenario['selected'] !== array()) {
                    $hits[] = 'src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php';
                }
                $childCoverage = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/admin-permission-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), self::coverageSources(), $markers, $hits);
                $parentRejection = ($scenario['parent_missing'] ?? false) && !self::$parentCoverageEvidenceChecked;
                $userRejection = ($scenario['affected_user_missing'] ?? false) && ($scenario['replace'] ?? false) && !self::$userCoverageEvidenceChecked;
                if (!self::$coverageEvidenceChecked || $parentRejection || $userRejection) {
                    self::assertSame(count(self::coverageSources()) + 10 + count($markers), NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/admin-permission-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), self::coverageSources(), $markers, $hits, 'lib/rrd.php'));
                    self::$coverageEvidenceChecked = true;
                    if ($userRejection) {
                        self::$userCoverageEvidenceChecked = true;
                    }
                    if ($parentRejection) {
                        self::$parentCoverageEvidenceChecked = true;
                    }
                }
                $coverage->merge($childCoverage);
            }
            $state = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            $state['child_failed'] = $status !== 0;
            return $state;
        } finally {
            foreach (glob($directory . '/*.coverage') as $report) {
                if (is_file($report . '.json')) {
                    unlink($report . '.json');
                }
                unlink($report);
            }
            if (is_file($directory . '/state.sqlite')) {
                unlink($directory . '/state.sqlite');
            }
            unlink($directory . '/include/auth.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }
}

pest()->extend(AdminPermissionPersistenceNativeCoverageFixture::class);

dataset('affected user cases', AdminPermissionPersistenceNativeCoverageFixture::affectedUserCases(...));

dataset('affected user read faults', AdminPermissionPersistenceNativeCoverageFixture::affectedUserReadFaults(...));

dataset('affected user cleanup faults', AdminPermissionPersistenceNativeCoverageFixture::affectedUserCleanupFaults(...));

dataset('reverse membership cases', AdminPermissionPersistenceNativeCoverageFixture::reverseMembershipCases(...));

dataset('parent cleanup failures', AdminPermissionPersistenceNativeCoverageFixture::parentCleanupFailures(...));

dataset('parent read faults', AdminPermissionPersistenceNativeCoverageFixture::parentReadFaults(...));

dataset('group parent cases', AdminPermissionPersistenceNativeCoverageFixture::groupParentCases(...));

dataset('epoch failure cases', AdminPermissionPersistenceNativeCoverageFixture::epochFailureCases(...));

dataset('epoch partial cases', AdminPermissionPersistenceNativeCoverageFixture::epochPartialCases(...));

dataset('bulk cases', AdminPermissionPersistenceNativeCoverageFixture::bulkCases(...));

dataset('failed mutation cases', AdminPermissionPersistenceNativeCoverageFixture::failedMutationCases(...));

dataset('absent delete cases', AdminPermissionPersistenceNativeCoverageFixture::absentDeleteCases(...));

dataset('empty selection cases', AdminPermissionPersistenceNativeCoverageFixture::emptySelectionCases(...));

test('membership addition requires its locked user', function (bool $group, bool $associate, bool $missing, bool $caller): void {
    $state = $this->runController(array('group' => $group, 'operation' => 'membership', 'replace' => $associate, 'selected' => array(43), 'affected_user_missing' => $missing, 'parent_contract' => true, 'caller_transaction' => $caller));
    $denied = $associate && $missing;
    expect($state['messages'])->toBe($denied ? array(2) : array());
    expect($state['missing_group'])->toBeFalse();
    expect($state['transaction_open'])->toBe($caller);
    $target = array_values(array_filter($state['memberships'], static fn($row) => (int) $row['group_id'] === ($group ? 42 : 43) && (int) $row['user_id'] === ($group ? 43 : 42)));
    expect($target)->toHaveCount($associate && !$missing ? 1 : 0);
    if ($denied) {
        expect($state['write_outcomes'])->toBe(array());
        expect($state['memberships'])->toBe($state['parent_before_state']['memberships']);
        expect($state['reset'])->toBe($state['parent_before_state']['reset']);
    } else {
        expect($state['write_outcomes'])->toHaveCount(1);
        expect($state['write_outcomes'][0]['success'])->toBeTrue();
        $epochs = array_column($state['reset'], 'reset_perms', 'id');
        if (!$missing) {
            expect($epochs[$group ? 43 : 42])->toBe(1);
        } else {
            expect($state['reset'])->toBe($state['parent_before_state']['reset']);
        }
    }
    if ($caller) {
        expect($state['caller_work'])->toBe(1);
        expect($state['caller_rollback_confirmed'])->toBeTrue();
        expect($state['after_caller_rollback']['caller_work'])->toBe(0);
    }
})->with('affected user cases');

test('failed locked user read refuses membership', function (bool $group, string $fault, bool $caller): void {
    $state = $this->runController(array('group' => $group, 'operation' => 'membership', 'replace' => true, 'selected' => array(43), 'user_read_fault' => true, 'parent_read_fault' => $fault, 'parent_contract' => true, 'caller_transaction' => $caller));
    expect($state['messages'])->toBe(array(2));
    expect($state['write_outcomes'])->toBe(array());
    expect($state['missing_group'])->toBeFalse();
    expect($state['memberships'])->toBe($state['parent_before_state']['memberships']);
    expect($state['reset'])->toBe($state['parent_before_state']['reset']);
    expect($state['transaction_open'])->toBe($caller);
    if ($caller) {
        expect($state['caller_work'])->toBe(1);
        expect($state['after_caller_rollback']['caller_work'])->toBe(0);
    }
})->with('affected user read faults');

test('unconfirmed user cleanup preserves original error', function (bool $group, bool $caller, bool|string $fault): void {
    $state = $this->runController(array('group' => $group, 'operation' => 'membership', 'replace' => true, 'selected' => array(43), 'affected_user_missing' => true, 'parent_cleanup_failure' => $fault, 'parent_contract' => true, 'caller_transaction' => $caller));
    expect($state['child_failed'])->toBeTrue();
    expect($state['transaction_open'])->toBeTrue();
    expect($state['messages'])->toBe(array());
    expect($state['missing_group'])->toBeFalse();
    expect($state['write_outcomes'])->toBe(array());
    expect($state['memberships'])->toBe($state['parent_before_state']['memberships']);
    expect($state['reset'])->toBe($state['parent_before_state']['reset']);
    if ($caller) {
        expect($state['caller_work'])->toBe(1);
        expect($state['caller_rollback_confirmed'])->toBeFalse();
        expect($state['caller_cleanup_state']['caller_work'])->toBe(1);
    }
})->with('affected user cleanup faults');

test('reverse membership requires a parent only for admission', function (bool $associate, bool $missing, bool $caller): void {
    $state = $this->runController(array('group' => false, 'operation' => 'membership', 'replace' => $associate, 'selected' => array(43), 'selected_group_missing' => $missing, 'parent_contract' => true, 'caller_transaction' => $caller));
    expect($state['transaction_open'])->toBe($caller);
    expect($state['missing_group'])->toBeFalse();
    $denied = $associate && $missing;
    expect($state['messages'])->toBe($denied ? array(2) : array());
    if ($denied) {
        expect($state['write_outcomes'])->toBe(array());
        expect($state['memberships'])->toBe($state['parent_before_state']['memberships']);
        expect($state['reset'])->toBe($state['parent_before_state']['reset']);
    } else {
        expect($state['write_outcomes'])->toHaveCount(1);
        expect($state['write_outcomes'][0]['success'])->toBeTrue();
        $target = array_values(array_filter($state['memberships'], static fn($row) => (int) $row['group_id'] === 43 && (int) $row['user_id'] === 42));
        expect($target)->toHaveCount($associate ? 1 : 0);
        expect($state['reset'][1]['reset_perms'])->toBe(1);
    }
    if ($caller) {
        expect($state['caller_work'])->toBe(1);
        expect($state['caller_rollback_confirmed'])->toBeTrue();
        expect($state['after_caller_rollback']['caller_work'])->toBe(0);
        expect($state['after_caller_rollback']['permissions'])->toBe($state['parent_before_state']['permissions']);
    }
})->with('reverse membership cases');

test('unconfirmed parent cleanup preserves the original error', function (bool $group, string $operation, bool $caller, bool|string $fault): void {
    $scenario = array('group' => $group, 'operation' => $operation, 'kind' => 'graph', 'type_id' => 1, 'parent_contract' => true, 'parent_cleanup_failure' => $fault, 'caller_transaction' => $caller);
    $scenario[$group ? 'parent_missing' : 'selected_group_missing'] = true;
    $scenario['replace'] = true;
    $scenario['selected'] = array($group ? 109 : 43);
    $state = $this->runController($scenario);
    expect($state['child_failed'])->toBeTrue();
    expect($state['transaction_open'])->toBeTrue();
    expect($state['messages'])->toBe(array());
    expect($state['missing_group'])->toBeFalse();
    expect($state['write_outcomes'])->toBe(array());
    foreach (array('permissions', 'memberships', 'reset') as $component) {
        expect($state[$component])->toBe($state['parent_before_state'][$component]);
    }
    if ($caller) {
        expect($state['caller_work'])->toBe(1);
        expect($state['caller_rollback_confirmed'])->toBeFalse();
        expect($state['caller_cleanup_state']['caller_work'])->toBe(1);
        self::assertArrayNotHasKey('after_caller_rollback', $state);
    }
})->with('parent cleanup failures');

test('failed parent read receipt refuses the group write', function (string $fault, bool $caller): void {
    $state = $this->runController(array('group' => true, 'operation' => 'bulk', 'kind' => 'graph', 'type_id' => 1, 'replace' => false, 'parent_contract' => true, 'parent_read_fault' => $fault, 'caller_transaction' => $caller));
    expect($state['child_failed'])->toBeTrue();
    expect($state['messages'])->toBe(array());
    expect($state['missing_group'])->toBeFalse();
    expect($state['write_outcomes'])->toBe(array());
    foreach (array('permissions', 'memberships', 'reset') as $component) {
        expect($state[$component])->toBe($state['parent_before_state'][$component]);
    }
    expect($state['transaction_open'])->toBe($caller);
    if ($caller) {
        expect($state['caller_work'])->toBe(1);
        expect($state['after_caller_rollback']['caller_work'])->toBe(0);
    }
})->with('parent read faults');

test('group mutations require their locked parent', function (string $operation, bool $missing, bool $caller, bool $empty): void {
    $scenario = array('group' => true, 'operation' => $operation === 'remove' ? 'bulk' : $operation, 'kind' => 'graph', 'type_id' => 1, 'parent_contract' => true, 'parent_missing' => $missing, 'caller_transaction' => $caller);
    if ($operation === 'remove') {
        $scenario['replace'] = false;
        $scenario['selected'] = array($empty ? 109 : 100);
    } else {
        $scenario['replace'] = true;
        $scenario['selected'] = $empty ? array() : array($operation === 'membership' ? 43 : 109);
    }
    $state = $this->runController($scenario);
    expect($state['transaction_open'])->toBe($caller);
    expect($state['output'])->toBe('');
    if ($missing) {
        expect($state['messages'])->toBe(array());
        expect($state['missing_group'])->toBeTrue();
        expect($state['write_outcomes'])->toBe(array());
        expect($state['permissions'])->toBe($state['parent_before_state']['permissions']);
        expect($state['memberships'])->toBe($state['parent_before_state']['memberships']);
        expect($state['reset'])->toBe($state['parent_before_state']['reset']);
    } else {
        expect($state['messages'])->toBe(array());
        expect($state['missing_group'])->toBeFalse();
        if ($empty) {
            expect($state['permissions'])->toBe($state['parent_before_state']['permissions']);
            expect($state['memberships'])->toBe($state['parent_before_state']['memberships']);
            expect($state['reset'])->toBe($state['parent_before_state']['reset']);
        } else {
            expect($state['write_outcomes'])->toHaveCount(1);
            expect($state['write_outcomes'][0]['success'])->toBeTrue();
            self::assertNotSame($state['parent_before_state']['reset'], $state['reset']);
        }
    }
    if ($caller) {
        expect($state['caller_work'])->toBe(1);
        expect($state['after_caller_rollback']['caller_work'])->toBe(0);
        expect($state['after_caller_rollback']['permissions'])->toBe($state['parent_before_state']['permissions']);
    }
})->with('group parent cases');

test('failed epoch writes undo only their permission unit', function (bool $group, string $operation, string $failure, bool $caller): void {
    $scenario = array('group' => $group, 'operation' => $operation, 'kind' => 'graph', 'type_id' => 1, 'replace' => false, $failure => $group ? 44 : 42, 'caller_transaction' => $caller);
    if ($operation === 'membership') {
        $scenario[$failure] = 42;
    }
    $state = $this->runController($scenario);
    expect($state['permissions'])->toHaveCount(12);
    expect($state['memberships'])->toBe(array(array('group_id' => 42, 'user_id' => 42), array('group_id' => 42, 'user_id' => 44), array('group_id' => 43, 'user_id' => 43)));
    foreach ($state['reset'] as $account) {
        expect($account['reset_perms'])->toBe(0);
    }
    expect($state['transaction_open'])->toBe($caller);
    if ($caller) {
        expect($state['caller_work'])->toBe(1);
        expect($state['after_caller_rollback']['caller_work'])->toBe(0);
        expect($state['after_caller_rollback']['permissions'])->toBe($state['permissions']);
    }
    expect($state['output'])->toBe('');
    expect($state['messages'])->toBe(array(2));
})->with('epoch failure cases');

test('removed member epoch failure retains independent successful units', function (array $selected): void {
    $state = $this->runController(array('group' => true, 'operation' => 'membership', 'replace' => false, 'selected' => $selected, 'epoch_failure' => 42));
    expect($state['memberships'])->toBe(array(array('group_id' => 42, 'user_id' => 42), array('group_id' => 43, 'user_id' => 43)));
    expect(array_column($state['reset'], 'reset_perms'))->toBe(array(0, 0, 0, 1));
    expect($state['next_valid_accounts'])->toBe(array(41 => true, 42 => true, 43 => true, 44 => false));
    expect($state['messages'])->toBe(array(2));
    expect($state['transaction_open'])->toBeFalse();
})->with('epoch partial cases');

test('group removal preserves the caller transaction and single atomic epoch', function (): void {
    $state = $this->runController(array('group' => true, 'operation' => 'bulk', 'kind' => 'graph', 'type_id' => 1, 'replace' => false, 'caller_transaction' => true));
    expect($state['permission_delete_calls'])->toBe(1);
    expect($state['transaction_open'])->toBeTrue();
    expect($state['caller_work'])->toBe(1);
    expect($state['permissions'])->toHaveCount(11);
    expect(array_column($state['reset'], 'reset_perms'))->toBe(array(0, 1, 0, 1));
    expect($state['after_caller_rollback']['permissions'])->toHaveCount(12);
    expect(array_column($state['after_caller_rollback']['reset'], 'reset_perms'))->toBe(array(0, 0, 0, 0));
    expect($state['after_caller_rollback']['caller_work'])->toBe(0);
});

test('bulk writes invalidate only affected principals and existing sessions', function (bool $group, string $kind, int $type, bool $replace, bool $self): void {
    $membership = $kind === 'membership';
    $state = $this->runController(['group' => $group, 'operation' => $membership ? 'membership' : 'bulk', 'kind' => $kind, 'type_id' => $type, 'replace' => $replace, 'self' => $self]);
    foreach ($state['reset'] as $account) {
        $affected = $account['id'] === 42 || ($group && !$membership && $account['id'] === 44);
        if ($affected) {
            expect($account['reset_perms'])->toBeGreaterThan(0);
        } else {
            expect($account['reset_perms'])->toBe(0);
        }
    }
    expect($state['next_valid'])->toBeFalse('The target existing session must invalidate on its next request.');
    expect($state['perms_valid'])->toBe(!$self);
    expect($state['session'])->toBe($self && !$group || $self && $membership ? ['sess_user_id' => 42, 'sess_user_perms_key' => 0] : $state['initial_session']);
    $principal = $group ? 'group_id' : 'user_id';
    $expected = [];
    foreach ([42 => [100, 101], 43 => [100]] as $id => $items) {
        foreach ($items as $item) {
            foreach (range(1, 4) as $permission) {
                if (!$membership && !$replace && $id === 42 && $item === 100 && $permission === $type) {
                    continue;
                }
                $expected[] = [$principal => $id, 'item_id' => $item, 'type' => $permission];
            }
        }
    }
    expect($state['permissions'])->toBe($expected);
    $members = [['group_id' => 42, 'user_id' => 42], ['group_id' => 42, 'user_id' => 44], ['group_id' => 43, 'user_id' => 43]];
    if ($membership && !$replace) {
        array_shift($members);
    }
    expect($state['memberships'])->toBe($members);
    expect($state['output'])->toBe('');
})->with('bulk cases');

test('native sql failures preserve unchanged epochs and invalidate only successful writes', function (bool $group, string $operation, bool $replace, bool $partial, bool $failureLast = false, string $kind = 'host'): void {
    $membership = $operation === 'membership';
    $selected = $membership ? ($group ? [42, 44] : [42, 43]) : [100, 101];
    $failed = $partial ? [$selected[$failureLast ? 1 : 0]] : $selected;
    $typeId = ['graph' => 1, 'tree' => 2, 'host' => 3, 'template' => 4][$kind];
    $state = $this->runController(['group' => $group, 'operation' => $operation, 'kind' => $kind, 'type_id' => $typeId, 'replace' => $replace, 'self' => true, 'selected' => $selected, 'failed_ids' => $failed]);
    expect($state['write_outcomes'])->toHaveCount(count($selected));
    expect(array_column($state['write_outcomes'], 'success'))->toBe($partial ? ($failureLast ? [true, false] : [false, true]) : array_fill(0, count($selected), false));
    foreach ($state['reset'] as $account) {
        $affected = $partial && ($group && $membership ? $account['id'] === $selected[$failureLast ? 0 : 1] : ($account['id'] === 42 || ($group && $account['id'] === 44)));
        $affected ? expect($account['reset_perms'])->toBeGreaterThan(0) : expect($account['reset_perms'])->toBe(0);
        expect($state['next_valid_accounts'][$account['id']])->toBe(!$affected);
    }
    $targetChanged = $partial && (!$group || !$membership || !in_array(42, $failed, true));
    expect($state['perms_valid'])->toBe(!$targetChanged);
    expect($state['next_valid'])->toBe(!$targetChanged);
    expect($state['session'])->toBe($targetChanged && (!$group || $membership) ? ['sess_user_id' => 42, 'sess_user_perms_key' => 0] : $state['initial_session']);
    foreach ($selected as $id) {
        if ($membership) {
            $row = ['group_id' => $group ? 42 : $id, 'user_id' => $group ? $id : 42];
            $exists = in_array($row, $state['memberships'], true);
        } else {
            $row = [$group ? 'group_id' : 'user_id' => 42, 'item_id' => $id, 'type' => $typeId];
            $exists = in_array($row, $state['permissions'], true);
        }
        expect($exists)->toBe(in_array($id, $failed, true) ? !$replace : $replace);
    }
    expect($state['output'])->toBe('');
})->with('failed mutation cases');

test('deleting an absent exception leaves epochs unchanged', function (bool $group): void {
    $state = $this->runController(['group' => $group, 'operation' => 'bulk', 'kind' => 'host', 'type_id' => 3, 'replace' => false, 'self' => true, 'selected' => [999]]);
    expect(array_column($state['reset'], 'reset_perms'))->toBe([0, 0, 0, 0]);
    expect($state['session'])->toBe($state['initial_session']);
    expect($state['perms_valid'])->toBeTrue();
})->with('absent delete cases');

test('empty selection preserves all epochs and sessions', function (bool $group, string $operation): void {
    $state = $this->runController(['group' => $group, 'operation' => $operation, 'kind' => 'host', 'type_id' => 3, 'replace' => false, 'self' => true, 'selected' => []]);
    expect($state['write_outcomes'])->toBe([]);
    expect(array_column($state['reset'], 'reset_perms'))->toBe([0, 0, 0, 0]);
    expect($state['session'])->toBe($state['initial_session']);
    expect($state['perms_valid'])->toBeTrue();
    expect($state['next_valid_accounts'])->toBe([41 => true, 42 => true, 43 => true, 44 => true]);
    expect($state['permissions'])->toHaveCount(12);
    expect($state['memberships'])->toHaveCount(3);
})->with('empty selection cases');
