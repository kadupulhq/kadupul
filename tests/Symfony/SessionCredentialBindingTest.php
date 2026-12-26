<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\SessionCredentialBinding;

require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';

test('real shared sessions require current credential bindings', function (string $scenario, string $storage, bool $accepted): void {
    $directory = sys_get_temp_dir() . '/session-binding-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $coverage = \PHPUnit\Runner\CodeCoverage::instance()->isActive()
        ? \PHPUnit\Runner\CodeCoverage::instance()->codeCoverage()
        : null;
    try {
        // A debug kernel raises SHELL_VERBOSITY to 3 when it is unset, which
        // sends its debug log to stderr; pin it so test order cannot decide.
        $process = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'pcov.directory=' . dirname(__DIR__, 2), '-d', 'pcov.exclude=~/(include/vendor|tests)/~', dirname(__DIR__) . '/Fixtures/symfony-credential-session-native.php', $scenario, $directory, $storage, $coverage !== null ? 'coverage' : ''], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['SHELL_VERBOSITY' => '0'] + getenv());
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $errors . $output)
            ->and($errors)->toBe('');
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $requiredMarkers = ['session-state-observed'];
            $hitSources = ['src/IdentityAccess/Infrastructure/Legacy/SharedSession.php'];
            if ($accepted || !str_contains($scenario, '-policy-')) {
                $hitSources[] = 'lib/auth.php';
            }
            if ($scenario === 'logout' || $scenario === 'about-logout') {
                $hitSources[] = 'src/IdentityAccess/Infrastructure/Legacy/NativeSessionRevocation.php';
            }
            if (str_ends_with($scenario, '-rollback') || str_ends_with($scenario, '-write')) {
                $requiredMarkers[] = 'response-dispatched';
                $hitSources[] = 'src/IdentityAccess/Infrastructure/Symfony/CompleteSessionRevocation.php';
            }
            if ($scenario === 'disabled-rollback') {
                $requiredMarkers[] = 'rollback-resume-observed';
            }
            if (str_starts_with($scenario, 'about-')) {
                $hitSources[] = 'src/IdentityAccess/Infrastructure/Legacy/LegacyAboutAccess.php';
                $hitSources[] = 'src/IdentityAccess/Infrastructure/Legacy/LegacyBrowserAuthentication.php';
            }
            if (str_starts_with($scenario, 'about-restore-') && $accepted) {
                $requiredMarkers[] = 'restore-handoff-observed';
                $hitSources[] = 'src/IdentityAccess/Infrastructure/Legacy/BrowserAuthenticationSql.php';
                $hitSources[] = 'src/IdentityAccess/Infrastructure/Legacy/NativeAuthenticationSession.php';
                $hitSources[] = 'src/IdentityAccess/Infrastructure/Legacy/' . ($storage === 'database' ? 'AuthenticationDatabaseSessionHandler.php' : 'AuthenticationFileSessionHandler.php');
            }
            if (str_contains($scenario, '-policy-')) {
                $requiredMarkers[] = 'restoration-policy-state-observed';
                $hitSources[] = 'src/IdentityAccess/Infrastructure/Legacy/BrowserAuthenticationSql.php';
            }
            $childCoverage = \NativeChildCoverageEvidence::load($reports[0], dirname(__DIR__, 2), 'tests/Fixtures/symfony-credential-session-native.php', $scenario . ':' . $storage, coverageSources(), $requiredMarkers, $hitSources);
            if (($scenario === 'current' || $scenario === 'about-current' || $scenario === 'about-restore-basic') && $storage === 'file'
                || $scenario === 'about-restore-remember' && $storage === 'database'
                || $scenario === 'about-restore-remember-policy-forced' && $storage === 'file') {
                expect(\NativeChildCoverageEvidence::verifyRejections($reports[0], dirname(__DIR__, 2), 'tests/Fixtures/symfony-credential-session-native.php', $scenario . ':' . $storage, coverageSources(), $requiredMarkers, $hitSources, 'src/IdentityAccess/Infrastructure/Symfony/CompleteSessionRevocation.php'))->toBe(39 + count($requiredMarkers));
                if ($scenario !== 'current') {
                    $receipt = file_get_contents($reports[0] . '.json');
                    $evidence = json_decode($receipt, true, 512, JSON_THROW_ON_ERROR);
                    $source = 'src/IdentityAccess/Infrastructure/Legacy/' . ($scenario === 'about-current' ? 'LegacyAboutAccess.php' : 'NativeAuthenticationSession.php');
                    $evidence['sources'][$source] = str_repeat('0', 64);
                    try {
                        file_put_contents($reports[0] . '.json', json_encode($evidence, JSON_THROW_ON_ERROR));
                        expect(fn() => \NativeChildCoverageEvidence::load($reports[0], dirname(__DIR__, 2), 'tests/Fixtures/symfony-credential-session-native.php', $scenario . ':' . $storage, coverageSources(), $requiredMarkers, $hitSources))->toThrow(function (\RuntimeException $error): void {
                            expect($error->getMessage())->toContain('source');
                        }, message: 'Changed native source hash was accepted.');
                    } finally {
                        file_put_contents($reports[0] . '.json', $receipt);
                    }
                }
            }
            $coverage->merge($childCoverage);
        }
        $state = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        expect($state['accepted'])->toBe($accepted)
            ->and($state['unauthenticated'])->toBe(!$accepted);
        if (str_starts_with($scenario, 'unbound-remembered')) {
            expect($state['transition'])->toBe(['cookie_cleared' => true, 'legacy' => false, 'remaining' => 2]);
        }
        expect($state['revoked'])->toBe(!$accepted && !str_contains($scenario, '-policy-')
            && $scenario !== 'about-restore-remember-generation-revoked');
        if (str_starts_with($scenario, 'about-restore-') && $accepted) {
            expect($state['legacy_valid'])->toBeTrue()
                ->and($state['next_console'])->toBeTrue();
        }
        if (str_contains($scenario, '-policy-') && !$accepted) {
            $before = $state['policy_before'];
            $after = $state['policy_after'];
            if ($storage === 'database') {
                expect($before['sessions'])->toHaveCount(2)
                    ->and(array_column($after['sessions'], 'id'))->toBe(array_column($before['sessions'], 'id'))
                    ->and($state['request_started'])->toBeInt()
                    ->and($state['request_finished'])->toBeInt()
                    ->toBeGreaterThanOrEqual($state['request_started']);
                $ownRows = 0;
                foreach ($before['sessions'] as $index => $row) {
                    if ($row['id'] !== $before['session_id']) {
                        expect($after['sessions'][$index])->toBe($row);
                        continue;
                    }
                    $ownRows++;
                    $touched = $after['sessions'][$index]['access'];
                    expect($touched)->toBeInt()
                        ->toBeGreaterThan($row['access'])
                        ->toBeGreaterThanOrEqual($state['request_started'])
                        ->toBeLessThanOrEqual($state['request_finished']);
                    // The read-only handler may refresh this row's expiry, but
                    // its identity, payload and metadata must remain identical.
                    $after['sessions'][$index]['access'] = $row['access'];
                }
                expect($ownRows)->toBe(1);
            }
            expect($after)->toBe($before);
        }
        if (str_ends_with($scenario, '-rollback')) {
            expect($state['refused_while_active'])->toBeTrue();
        }
        if ($scenario === 'disabled-rollback') {
            expect($state['resume_while_active_denied'])->toBeTrue()
                ->and($state['resume_after_rollback_denied'])->toBeTrue();
        }
        if (str_ends_with($scenario, '-write')) {
            expect($state['initial'])->toBe(9);
        }
    } finally {
        foreach (glob($directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
})->with('cases');

function coverageSources(): array
{
    return ['lib/session_metadata.php', 'composer.lock', 'tests/composer.lock', 'tests/Symfony/SessionCredentialBindingTest.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/auth.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeSessionRevocation.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php', 'src/IdentityAccess/Infrastructure/Legacy/SharedSession.php', 'src/IdentityAccess/Infrastructure/Legacy/ReadOnlyDatabaseSessionHandler.php', 'src/Navigation/Infrastructure/Legacy/LegacyLinkAccess.php', 'src/IdentityAccess/Infrastructure/Symfony/CompleteSessionRevocation.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyAboutAccess.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyBrowserAuthentication.php', 'src/IdentityAccess/Infrastructure/Legacy/BrowserAuthenticationSql.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeAuthenticationSession.php', 'src/IdentityAccess/Infrastructure/Legacy/AuthenticationDatabaseSessionHandler.php', 'src/IdentityAccess/Infrastructure/Legacy/AuthenticationFileSessionHandler.php'];
}

dataset('cases', function (): iterable {
    foreach (['file', 'database'] as $storage) {
        yield $storage . '-logout' => ['logout', $storage, false];
        yield $storage . '-about-logout' => ['about-logout', $storage, false];
        yield $storage . '-remembered-generation-current' => ['about-restore-remember-generation-current', $storage, true];
        yield $storage . '-remembered-generation-revoked' => ['about-restore-remember-generation-revoked', $storage, false];
        foreach (['disabled-rollback' => false, 'current' => true, 'unbound' => false, 'reset' => false, 'reset-write' => false, 'rehash' => true, 'rehash-write' => true, 'successive-rehash' => true, 'unbound-remembered' => false, 'unbound-remembered-name' => false, 'unbound-remembered-rollback' => false, 'unbound-remembered-marker-missing-rollback' => false, 'unbound-remembered-marker-malformed-rollback' => false, 'about-current' => true, 'about-unbound' => false, 'about-reset' => false, 'about-rehash' => true, 'about-restore-basic' => true, 'about-restore-remember' => true, 'about-restore-remember-policy-forced' => false, 'about-restore-remember-policy-must-off' => true, 'about-restore-remember-policy-change-off' => true, 'about-restore-remember-policy-nonlocal' => true, 'about-restore-basic-policy-forced' => true, 'empty' => false, 'malformed' => false, 'deleted-live' => false, 'about-empty' => false, 'about-malformed' => false, 'about-deleted-live' => false] as $scenario => $accepted) {
            yield $storage . '-' . $scenario => [$scenario, $storage, $accepted];
        }
    }
});
