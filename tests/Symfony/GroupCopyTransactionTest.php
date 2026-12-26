<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\GroupCopyTransaction;

require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';

test('copy preserves complete policies and caller ownership', function (string $scenario): void {
    $directory = sys_get_temp_dir() . '/group-copy-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $coverage = \PHPUnit\Runner\CodeCoverage::instance()->isActive() ? \PHPUnit\Runner\CodeCoverage::instance()->codeCoverage() : null;
    try {
        $process = proc_open(array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'pcov.directory=' . dirname(__DIR__, 2), '-d', 'pcov.exclude=~/(include/vendor|tests)/~', dirname(__DIR__) . '/Fixtures/group-copy-native.php', $scenario, $directory, $coverage !== null ? 'coverage' : ''), array(1 => array('pipe','w'), 2 => array('pipe','w')), $pipes);
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $error . $output)
            ->and($error)->toBe('');
        $state = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $cleanup = str_contains($scenario, 'cleanup-failed');
        $caller = str_contains($scenario, 'caller');
        $success = in_array($scenario, array('success','caller-success','empty'), true);
        expect($state['status'])->toBe($cleanup ? 'thrown' : $success)
            ->and($state['cause'])->toBe($cleanup ? 'Membership write could not be confirmed' : null)
            ->and($state['transaction'])->toBe($caller || $cleanup)
            ->and($state['messages'])->toBe(array())
            ->and($state['caller'])->toBe($caller ? 1 : 0)
            ->and($state['copies'])->toHaveCount($success || $cleanup ? 1 : 0);
        if ($success) {
            expect($state['copies'][0]['name'])->toBe('Copied 1')
                ->and($state['copies'][0]['description'])->toBe('policy');
        }
        $sourcePerms = array_values(array_filter($state['perms'], static fn($row) => (int) $row['group_id'] === 5));
        $otherPerms = array_values(array_filter($state['perms'], static fn($row) => (int) $row['group_id'] === 7));
        expect($sourcePerms)->toHaveCount($scenario === 'empty' ? 0 : 2)
            ->and((int) $otherPerms[0]['item_id'])->toBe(11)
            ->and($otherPerms)->toHaveCount(1);
        $copiedPerms = array_values(array_filter($state['perms'], static fn($row) => !in_array((int) $row['group_id'], array(5,7), true)));
        $copiedRealms = array_values(array_filter($state['realms'], static fn($row) => !in_array((int) $row['group_id'], array(5,7), true)));
        expect($copiedPerms)->toHaveCount($cleanup ? 1 : ($success && $scenario !== 'empty' ? 2 : 0))
            ->and($copiedRealms)->toHaveCount($success && $scenario !== 'empty' ? 1 : 0);
        if (str_contains($scenario, 'sqlstate')) {
            expect($state['persisted_before_fault'])->toBe(1);
        }
        if ($caller || $cleanup) {
            expect($state['after_rollback']['copies'])->toHaveCount(0)
                ->and($state['after_rollback']['perms'])->toHaveCount(3)
                ->and($state['after_rollback']['realms'])->toHaveCount(2)
                ->and($state['after_rollback']['caller'])->toBe(0);
        }
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $hits = array('lib/auth.php', 'lib/user_group_admin.php');
            if (!$caller) {
                $hits[] = 'lib/database.php';
            }
            $child = \NativeChildCoverageEvidence::load($reports[0], dirname(__DIR__, 2), 'tests/Fixtures/group-copy-native.php', $scenario, sources(), array('persisted-group-copy-observed'), $hits);
            if ($scenario === 'success') {
                expect(\NativeChildCoverageEvidence::verifyRejections($reports[0], dirname(__DIR__, 2), 'tests/Fixtures/group-copy-native.php', $scenario, sources(), array('persisted-group-copy-observed'), $hits, 'lib/rrd.php'))->toBe(32);
            }
            $coverage->merge($child);
        }
    } finally {
        foreach (glob($directory . '/*') as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        } rmdir($directory);
    }
})->with('cases');

function sources(): array
{
    return array('composer.lock', 'tests/composer.lock', 'tests/Symfony/GroupCopyTransactionTest.php', 'cacti.sql', 'lib/auth.php', 'lib/functions.php', 'tests/Helpers/PhpSource.php', 'lib/database.php', 'lib/user_group_admin.php', 'include/global_constants.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php');
}

dataset('cases', function (): iterable {
    foreach (array('cleanup-failed','caller-cleanup-failed','success','caller-success','denied','caller-denied','prepare','caller-prepare','parent-sqlstate','child-sqlstate','caller-child-sqlstate','mismatch','caller-mismatch','altered','caller-altered','identity','caller-identity','source-read','late-source','commit','empty','absent') as $case) {
        yield $case => array($case);
    }
});
