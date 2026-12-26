<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\UserCopyTransaction;

require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';

test('refused fixture creation preserves unowned tables', function (string $table): void {
    $path = tempnam(sys_get_temp_dir(), 'copy-existing-');
    $db = new \PDO('sqlite:' . $path);
    $db->exec('CREATE TABLE ' . $table . '(owned_value TEXT)');
    $db->exec('INSERT INTO ' . $table . " VALUES('existing-owner')");
    try {
        $environment = getenv();
        $environment['KADUPUL_USER_COPY_TEST_DSN'] = 'sqlite:' . $path;
        $process = proc_open(array(PHP_BINARY, '-d', 'auto_prepend_file=', dirname(__DIR__) . '/Fixtures/user-copy-native.php', 'healthy', sys_get_temp_dir()), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $environment);
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->not->toBe(0, $output . $error)
            ->and($output . $error)->toContain('Actual table creation failed')
            ->and($db->query('SELECT owned_value FROM ' . $table)->fetchColumn())->toBe('existing-owner')
            ->and($db->query("SELECT name FROM sqlite_master WHERE type='table' AND name != 'sqlite_sequence' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN))->toBe(array($table));
    } finally {
        $db = null;
        unlink($path);
    }
})->with('existing tables');

dataset('existing tables', function (): iterable {
    yield 'before any owned creation' => array('user_auth');
    yield 'after three owned creations' => array('settings_user');
});

test('complete copy refuses partial policies and retains caller ownership', function (string $scenario): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/user-copy-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $coverage = \PHPUnit\Runner\CodeCoverage::instance()->isActive() ? \PHPUnit\Runner\CodeCoverage::instance()->codeCoverage() : null;
    try {
        $process = proc_open(array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/user-copy-native.php', $scenario, $directory, $coverage !== null ? 'coverage' : ''), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $error . $output)
            ->and($error)->toBe('');
        $state = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        expect($state['case'])->toBe($scenario)
            ->and($state['source_sha256'])->toBe(hash_file('sha256', $root . '/lib/auth.php'));
        $denied = str_starts_with($scenario, 'delete-') || str_starts_with($scenario, 'insert-') || in_array($scenario, array('new-denied', 'caller-denied', 'update-user_auth', 'membership-denied', 'epoch-denied', 'commit-denied', 'state-write', 'noexecute-state'), true);
        expect($state['complete_rollback'])->toBe($denied)
            ->and($state['caller_owned'])->toBe(str_starts_with($scenario, 'caller-'));
        if (in_array($scenario, array('commit-ended', 'rollback-ended'), true)) {
            expect($state['result'])->toBeNull()
                ->and($state['error'])->toBe(\RuntimeException::class);
        } elseif ($denied) {
            expect($state['result'])->toBeFalse();
        } else {
            expect((int) $state['result'])->toBeGreaterThan(0);
        }
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $markers = array('complete-user-copy-observed');
            $hits = array('lib/auth.php', 'lib/database.php', 'lib/html_validate.php');
            $child = \NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/user-copy-native.php', $scenario, sources(), $markers, $hits);
            if (in_array($scenario, array('healthy', 'membership-denied'), true)) {
                expect(\NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/user-copy-native.php', $scenario, sources(), $markers, $hits, 'lib/rrd.php'))->toBe(count(sources()) + 11);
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
    return array('composer.lock', 'tests/composer.lock', 'tests/Symfony/UserCopyTransactionTest.php', 'cacti.sql', 'lib/auth.php', 'lib/functions.php', 'tests/Helpers/PhpSource.php', 'lib/database.php', 'lib/html_validate.php', 'include/global_constants.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php');
}

dataset('cases', function (): iterable {
    foreach (array('healthy', 'self-overwrite', 'new-healthy', 'new-denied', 'caller-healthy', 'caller-denied', 'delete-user_auth_perms', 'delete-user_auth_realm', 'delete-settings_user', 'delete-settings_tree', 'insert-user_auth_perms', 'insert-user_auth_realm', 'insert-settings_user', 'insert-settings_tree', 'update-user_auth', 'membership-denied', 'epoch-denied', 'epoch-maximum', 'override-epoch', 'override-state', 'commit-denied', 'state-write', 'noexecute-state', 'hook-throw', 'caller-hook-throw', 'commit-ended', 'rollback-ended') as $scenario) {
        yield $scenario => array($scenario);
    }
});
