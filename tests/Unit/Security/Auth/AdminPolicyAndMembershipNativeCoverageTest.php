<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/Helpers/PestCodeCoverageCompatibility.php';

abstract class AdminPolicyAndMembershipNativeCoverageFixture extends TestCase
{
    use \PestCodeCoverageCompatibility;

    protected static bool $coverageEvidenceChecked = false;

    public static function policyCases(): array
    {
        return array(
            'user subset' => array(false, array('policy_graphs' => 2, 'policy_hosts' => 2)),
            'user all' => array(false, array('policy_graphs' => 2, 'policy_trees' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2)),
            'group subset' => array(true, array('policy_trees' => 2, 'policy_graph_templates' => 2)),
            'self user policy' => array(false, array('policy_graphs' => 2), true),
            'self group policy' => array(true, array('policy_graphs' => 2), true),
        );
    }

    public static function failedWriteCases(): array
    {
        return array('user policy failure' => array(false), 'group policy failure' => array(true));
    }

    protected function assertInvalidation(array $state, bool $group, bool $changed, bool $self): void
    {
        foreach ($state['reset'] as $account) {
            if ($changed && ($account['id'] === 42 || ($group && $account['id'] === 44))) {
                self::assertGreaterThan(0, $account['reset_perms']);
            } else {
                self::assertSame(0, $account['reset_perms']);
            }
        }
        self::assertSame(!$changed, $state['next_valid'], 'An existing target session must observe the persistent epoch on its next request.');
        self::assertSame(!($self && $changed), $state['perms_valid']);
        self::assertSame($self && $changed && !$group ? array('sess_user_id' => 42, 'sess_user_perms_key' => 0) : $state['initial_session'], $state['session']);
    }

    protected function runController(array $scenario): array
    {
        $root = dirname(__DIR__, 4);
        $directory = sys_get_temp_dir() . '/admin-permission-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        mkdir($directory . '/include', 0700);
        file_put_contents($directory . '/include/auth.php', '<?php');
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $command = array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'error_reporting=24575', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/admin-permission-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $directory);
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
                $sources = array('src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php', 'src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php', 'tests/Unit/Security/Auth/AdminPermissionPersistenceNativeCoverageTest.php', 'tests/Unit/Security/Auth/AdminPolicyAndMembershipNativeCoverageTest.php', 'lib/auth.php', 'include/global_constants.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php');
                $markers = array('admin-state-readback', 'permission-epoch-checked', 'mutation-sql-outcomes-readback', 'next-request-epoch-checked');
                $evidence = array($reports[0], $root, 'tests/Fixtures/admin-permission-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $sources, $markers, array('lib/auth.php', 'src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php'));
                $childCoverage = NativeChildCoverageEvidence::load(...$evidence);
                if (!self::$coverageEvidenceChecked) {
                    self::assertSame(count($sources) + count($markers) + 10, NativeChildCoverageEvidence::verifyRejections(...array_merge($evidence, array('lib/rrd.php'))));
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
            unlink($directory . '/include/auth.php');
            rmdir($directory . '/include');
            if (is_file($directory . '/state.sqlite')) {
                unlink($directory . '/state.sqlite');
            }
            rmdir($directory);
        }
    }
}

pest()->extend(AdminPolicyAndMembershipNativeCoverageFixture::class);

dataset('policy cases', AdminPolicyAndMembershipNativeCoverageFixture::policyCases(...));

dataset('failed write cases', AdminPolicyAndMembershipNativeCoverageFixture::failedWriteCases(...));

test('policy update changes only posted policies for the target', function (bool $group, array $policies, bool $self = false): void {
    $state = $this->runController(array('group' => $group, 'operation' => 'policy', 'policies' => $policies, 'self' => $self));
    foreach ($state['policies'] as $row) {
        foreach (array('policy_graphs', 'policy_trees', 'policy_hosts', 'policy_graph_templates') as $policy) {
            expect($row[$policy])->toBe($row['id'] === 42 ? ($policies[$policy] ?? 1) : 1);
        }
    }
    expect($state['permissions'])->toHaveCount(12);
    $this->assertInvalidation($state, $group, $policies !== array(), $self);
    expect($state['output'])->toBe('');
})->with('policy cases');

test('failed authorization writes leave permission epochs unchanged', function (bool $group): void {
    $state = $this->runController(array('group' => $group, 'operation' => 'policy', 'policies' => array('policy_graphs' => 2), 'write_error' => true));
    $this->assertInvalidation($state, $group, false, false);
    expect($state['permissions'])->toHaveCount(12);
    expect($state['policy_writes'])->toBe(array(false), 'A failed write is reported, so that the worker answers "failed".');
    foreach ($state['policies'] as $row) {
        expect($row['policy_graphs'])->toBe(1);
    }
})->with('failed write cases');
