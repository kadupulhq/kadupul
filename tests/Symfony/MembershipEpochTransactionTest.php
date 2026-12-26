<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\MembershipEpochTransaction;

require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';

/** Removals that a member who joins meanwhile only delays. */
const RETRIED = array('remove-joined', 'remove-joined-stale', 'remove-joined-write');
/** Removals that give up because of members who join meanwhile, and why. */
const JOINED = array(
    'remove-caller-joined' => 'Concurrent membership change requires retry outside caller transaction',
    'remove-joined-repeatedly' => 'Group membership changed repeatedly during removal',
    'remove-joined-stale-repeatedly' => 'Membership snapshot could not be confirmed',
    'remove-joined-lost' => 'Membership snapshot could not be confirmed',
);

test('membership and removal keep confirmed epochs', function (string $scenario): void {
    $directory = sys_get_temp_dir() . '/membership-epoch-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $coverage = \PHPUnit\Runner\CodeCoverage::instance()->isActive() ? \PHPUnit\Runner\CodeCoverage::instance()->codeCoverage() : null;
    try {
        $process = proc_open(array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'pcov.directory=' . dirname(__DIR__, 2), '-d', 'pcov.exclude=~/(include/vendor|tests)/~', dirname(__DIR__) . '/Fixtures/membership-epoch-native.php', $scenario, $directory, $coverage !== null ? 'coverage' : ''), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $errors . $output)
            ->and($errors)->toBe('');
        $state = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $refused = str_contains($scenario, 'denied') || str_contains($scenario, 'mismatch') || str_contains($scenario, 'prepare') || str_contains($scenario, 'sqlstate') || str_contains($scenario, 'commit') || str_contains($scenario, 'retry') || str_contains($scenario, 'myisam') || str_contains($scenario, 'temporary') || str_contains($scenario, 'metadata-') || str_contains($scenario, 'read-') || str_contains($scenario, 'write-') || isset(JOINED[$scenario]);
        $remove = str_starts_with($scenario, 'remove');
        $caller = str_contains($scenario, 'caller');
        expect($state['status'])->toBe($refused ? 'refused' : 'complete')
            ->and($state['transaction'])->toBe($caller);
        $absent = str_contains($scenario, 'absent-group');
        expect($state['groups'])->toBe($refused || $remove && $absent ? array(1) : ($remove || $absent ? array() : array(2)))
            ->and($state['parent'])->toBe($remove && (!$refused || $absent) ? 0 : 1);
        // The group's second-factor policy goes with the group, atomically.
        expect($state['policy'])->toBe($state['parent']);
        $unaffected = str_contains($scenario, 'empty') || str_contains($scenario, 'orphan') || $remove && $absent;
        expect((int) $state['epochs'][42])->toBe($refused || $unaffected ? (str_contains($scenario, 'wrap') ? 4294967295 : 7) : (str_contains($scenario, 'wrap') ? 1 : 8))
            ->and((int) $state['epochs'][43])->toBe($remove && !$refused && !$unaffected ? 1 : 0)
            ->and((int) $state['epochs'][7])->toBe(13);
        // Whoever joins while the group goes away loses its rights like the others.
        expect((int) $state['epochs'][44])->toBe(in_array($scenario, RETRIED, true) ? 100 : 99);
        if (str_contains($scenario, 'joined')) {
            expect($state['cause'])->toBe(JOINED[$scenario] ?? null);
        }
        expect($state['caller'])->toBe($caller ? 1 : 0);
        if (!$refused) {
            expect($state['cache_cleared'])->toBe(!$unaffected);
        }
        if (str_contains($scenario, 'write-')) {
            expect($state['fault_value'])->toBe(0);
        }
        if (str_contains($scenario, 'sqlstate')) {
            expect($state['fault_value'])->toBe(8);
        }
        if (str_contains($scenario, 'pool-swap')) {
            expect($state['pool_changed'])->toBeTrue();
        }
        if (str_contains($scenario, 'later')) {
            expect($state['epoch_updates'])->toBe(2)
                ->and((int) $state['epochs'][1101])->toBe(7)
                ->and((int) $state['epochs'][100])->toBe(7);
        }
        if ($caller) {
            expect($state['after_rollback']['groups'])->toBe(array(1))
                ->and($state['after_rollback']['parent'])->toBe(1)
                ->and((int) $state['after_rollback']['epochs'][42])->toBe(str_contains($scenario, 'wrap') ? 4294967295 : 7)
                ->and($state['after_rollback']['caller'])->toBe(0);
        }
        if (str_contains($scenario, 'retry')) {
            expect($state['retry']['groups'])->toBe(array(2))
                ->and((int) $state['retry']['epochs'][42])->toBe(8);
        }
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $hits = array('lib/auth.php');
            // Caller units use only captured PDO/savepoints; owned units invoke
            // the legacy transaction functions in lib/database.php.
            if (!$caller) {
                $hits[] = 'lib/database.php';
            }
            if ($remove) {
                $hits[] = 'lib/user_group_admin.php';
            }
            $child = \NativeChildCoverageEvidence::load($reports[0], dirname(__DIR__, 2), 'tests/Fixtures/membership-epoch-native.php', $scenario, sources(), array('persisted-membership-epochs-observed'), $hits);
            if ($scenario === 'replace-success' || $scenario === 'remove-success') {
                expect(\NativeChildCoverageEvidence::verifyRejections($reports[0], dirname(__DIR__, 2), 'tests/Fixtures/membership-epoch-native.php', $scenario, sources(), array('persisted-membership-epochs-observed'), $hits, 'lib/rrd.php'))->toBe(32);
            }
            $coverage->merge($child);
        }
    } finally {
        foreach (glob($directory . '/*') as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($directory);
    }
})->with('cases');

function sources(): array
{
    return array('composer.lock', 'tests/composer.lock', 'tests/Symfony/MembershipEpochTransactionTest.php', 'cacti.sql', 'lib/auth.php', 'lib/functions.php', 'tests/Helpers/PhpSource.php', 'lib/database.php', 'lib/user_group_admin.php', 'include/global_constants.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php');
}

dataset('cases', function (): iterable {
    foreach (array('replace', 'remove') as $action) {
        foreach (array('success', 'wrap', 'caller-success', 'denied', 'caller-denied', 'mismatch', 'caller-mismatch', 'prepare', 'sqlstate', 'caller-sqlstate', 'commit', 'pool-swap') as $case) {
            yield $action . '-' . $case => array($action . '-' . $case);
        }
        foreach (array('read-group', 'read-user', 'read-snapshot', 'read-late', 'caller-read-group', 'caller-read-user', 'caller-read-snapshot', 'caller-read-late', 'absent-group') as $case) {
            yield $action . '-' . $case => array($action . '-' . $case);
        }
    }
    foreach (array('replace-write-member-add', 'replace-write-member-delete', 'remove-write-child-delete', 'remove-write-parent-delete', 'replace-caller-write-member-add', 'replace-caller-write-member-delete', 'remove-caller-write-child-delete', 'remove-caller-write-parent-delete') as $case) {
        yield $case => array($case);
    }
    yield 'replacement retry' => array('replace-retry');
    yield 'replacement retry in caller' => array('replace-caller-retry');
    yield 'later removal epoch batch fails' => array('remove-later-denied');
    yield 'later removal epoch batch fails in caller' => array('remove-caller-later-denied');
    yield 'empty removal' => array('remove-empty');
    yield 'orphan-only removal' => array('remove-orphan');
    foreach (array(...RETRIED, ...array_keys(JOINED)) as $case) {
        yield $case => array($case);
    }
    if (str_starts_with(getenv('KADUPUL_MEMBERSHIP_TEST_DSN') ?: '', 'mysql:')) {
        foreach (array('replace', 'remove') as $action) {
            foreach (array('myisam', 'temporary', 'caller-myisam', 'caller-temporary', 'metadata-select', 'metadata-show', 'metadata-fetch', 'caller-metadata-select', 'caller-metadata-show', 'caller-metadata-fetch') as $case) {
                yield $action . '-' . $case => array($action . '-' . $case);
            }
        }
    }
});
