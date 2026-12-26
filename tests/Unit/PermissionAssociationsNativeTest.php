<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 1) . '/Helpers/PestCodeCoverageCompatibility.php';

abstract class PermissionAssociationsNativeFixture extends TestCase
{
    use \PestCodeCoverageCompatibility;

    protected static array $coverageEvidenceChecked = array();

    public static function associations(): array
    {
        $cases = array();
        foreach (array('user_admin.php', 'user_group_admin.php') as $page) {
            $flags = array('associate_host' => 3, 'associate_graph' => 1, 'associate_template' => 4, 'associate_tree' => 2, $page === 'user_admin.php' ? 'associate_groups' : 'associate_member' => 0);
            foreach ($flags as $flag => $type) {
                foreach (array(false, true) as $add) {
                    $cases[$page . ' ' . $flag . ($add ? ' add' : ' remove')] = array($page, $flag, $type, $add);
                }
            }
        }
        return $cases;
    }

    /** @param list<int> $expired */
    protected static function assertCacheExpiration(array $result, array $expired): void
    {
        self::assertSame(array(7, 41, 42, 43, 77), array_map('intval', array_keys($result['cache_before'])));
        self::assertSame(array(2, 2, 2, 2, 2), array_map('count', array_values($result['cache_before'])));
        $expected = $result['cache_before'];
        foreach ($expired as $user) {
            unset($expected[$user]);
        }
        self::assertSame($expected, $result['cache_after']);
    }

    protected function render(array $scenario, bool $failureExpected = false): array
    {
        $root = dirname(__DIR__, 2);
        $directory = sys_get_temp_dir() . '/permission-associations-' . bin2hex(random_bytes(8));
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $command = array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'error_reporting=24575', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/permission-associations-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $directory);
        if ($coverage !== null) {
            $command[] = 'coverage';
        }
        try {
            $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            if ($failureExpected) {
                self::assertNotSame(0, $exit);
                self::assertStringContainsString('Native association unexpectedly failed.', $error);
            } else {
                self::assertSame(0, $exit, $error . $output);
                self::assertSame('', $error);
            }
            if ($coverage !== null) {
                $reports = glob($directory . '/*.coverage');
                self::assertCount(1, $reports);
                require_once $root . '/tests/Helpers/NativeChildCoverageEvidence.php';
                $childCoverage = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/permission-associations-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), array('src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php', 'lib/auth.php', 'lib/html.php', 'src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php'), isset($scenario['association']) ? array('association-state-readback') : array('association-contract-returned'), array('src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php'));
                $evidenceKind = isset($scenario['association']) ? 'association' : 'contract';
                if (!isset(self::$coverageEvidenceChecked[$evidenceKind])) {
                    self::assertSame(26, NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/permission-associations-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), array('src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php', 'lib/auth.php', 'lib/html.php', 'src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php'), isset($scenario['association']) ? array('association-state-readback') : array('association-contract-returned'), array('src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php'), 'lib/rrd.php'));
                    self::$coverageEvidenceChecked[$evidenceKind] = true;
                }
                $coverage->merge($childCoverage);
            }
            return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } finally {
            foreach (glob($directory . '/*.coverage') as $report) {
                if (is_file($report . '.json')) {
                    unlink($report . '.json');
                }
                unlink($report);
            }
            unlink($directory . '/include/auth.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }
}

pest()->extend(PermissionAssociationsNativeFixture::class);

dataset('associations', PermissionAssociationsNativeFixture::associations(...));

test('native association writes preserve other items and subjects', function (string $page, string $flag, int $type, bool $add): void {
    $result = $this->render(array('page' => $page, 'association' => $flag, 'type' => $type, 'add' => $add));
    $expected = $add ? array(array('subject' => 7, 'item' => 41), array('subject' => 7, 'item' => 42), array('subject' => 7, 'item' => 43), array('subject' => 77, 'item' => 41))
        : array(array('subject' => 7, 'item' => 42), array('subject' => 77, 'item' => 41));
    expect($result['rows'])->toBe($expected);
    $writes = array_values(array_filter($result['queries'], static fn(array $query): bool => str_starts_with($query[0], 'REPLACE INTO') || str_starts_with($query[0], 'DELETE FROM')));
    expect($writes)->toHaveCount(2);
    expect($result['delete_counts'])->toBe($add ? array() : array(1, 0));
    self::assertCacheExpiration($result, $page === 'user_admin.php' ? array(7)
        : ($type === 0 ? ($add ? array(41, 43) : array(41)) : array(41, 42)));
    if ($page === 'user_group_admin.php' && $type === 0 && !$add) {
        expect((int) $result['epochs'][41])->toBeGreaterThan(0);
        foreach (array(7, 42, 43, 77) as $unaffected) {
            expect((int) $result['epochs'][$unaffected])->toBe(0);
        }
    }
})->with('associations');

test('explicit selection does not read ambient post fields', function (): void {
    foreach (array('user_admin.php', 'user_group_admin.php') as $page) {
        foreach (array('associate_graph' => 1, $page === 'user_admin.php' ? 'associate_groups' : 'associate_member' => 0) as $flag => $type) {
            foreach (array(false, true) as $add) {
                foreach (array(array(), array('chk_42', 'chk_invalid', 'chk_41_extra', 41)) as $fields) {
                    $result = $this->render(array('page' => $page, 'association' => $flag, 'type' => $type, 'add' => $add, 'submitted_fields' => $fields));
                    // The fixture's ambient POST selects 41 and 43. Only the
                    // explicit field list may select 42 for this operation.
                    $expected = array(array('subject' => 7, 'item' => 41), array('subject' => 77, 'item' => 41));
                    if ($add || $fields === array()) {
                        array_splice($expected, 1, 0, array(array('subject' => 7, 'item' => 42)));
                    }
                    expect($result['rows'])->toBe($expected);
                    $writes = array_values(array_filter($result['queries'], static fn(array $query): bool => str_starts_with($query[0], 'REPLACE INTO') || str_starts_with($query[0], 'DELETE FROM')));
                    expect($writes)->toHaveCount($fields === array() ? 0 : 1);
                    self::assertCacheExpiration($result, $fields === array() ? array()
                        : ($page === 'user_admin.php' ? array(7) : ($type === 0 ? array(42) : array(41, 42))));
                    if ($fields !== array()) {
                        expect($writes[0][1])->toBe(array(7, 42, ...($type === 0 ? array() : array($type))));
                    }
                }
            }
        }
    }
});

test('other actions do not write associations', function (): void {
    foreach (array('user_admin.php', 'user_group_admin.php') as $page) {
        $result = $this->render(array('page' => $page, 'no_association' => true, 'unrelated_association' => '1'));
        expect($result['tab'])->toBeNull();
        expect($result['queries'])->toBe(array());
        self::assertCacheExpiration($result, array());
    }
});

test('rejected cache expiry preserves permissions epochs and all remembered logins', function (): void {
    foreach (array('user_admin.php', 'user_group_admin.php') as $page) {
        $scenario = array('page' => $page, 'association' => 'associate_host', 'type' => 3, 'add' => true);
        $admitted = $this->render($scenario);
        self::assertCacheExpiration($admitted, $page === 'user_admin.php' ? array(7) : array(41, 42));
        $failed = $this->render($scenario + array('fail_cache_expiry' => true), true);
        expect($failed['rows'])->toBe(array(array('subject' => 7, 'item' => 41), array('subject' => 7, 'item' => 42), array('subject' => 77, 'item' => 41)));
        expect(array_map('intval', array_values($failed['epochs'])))->toBe(array(0, 0, 0, 0, 0));
        self::assertCacheExpiration($failed, array());
    }
});
