<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\LegacyLinkSession;

use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';
require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';

beforeEach(function (): void {
    $this->database = null;
    $this->schema = null;
    $this->environment = [];
    $this->fullPageEvidenceChecked = false;
    $this->directory = sys_get_temp_dir() . '/native-link-session-' . bin2hex(random_bytes(8));
    mkdir($this->directory, 0700);
});

afterEach(function (): void {
    if ($this->database !== null && $this->schema !== null) {
        $this->database->exec('DROP DATABASE `' . $this->schema . '`');
    }
    foreach (glob($this->directory . '/include/content/*') ?: [] as $file) {
        unlink($file);
    }
    if (is_dir($this->directory . '/include/content')) {
        rmdir($this->directory . '/include/content');
    }
    foreach (glob($this->directory . '/include/*') ?: [] as $file) {
        unlink($file);
    }
    if (is_dir($this->directory . '/include')) {
        rmdir($this->directory . '/include');
    }
    foreach (glob($this->directory . '/*') as $file) {
        unlink($file);
    }
    rmdir($this->directory);
});

function request(string $scenario, string $storage, string $stage): array
{
    if ($storage === 'database' && test()->database === null) {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if ($dsn === false) test()->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN for native database sessions.');
        $adminUser = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER');
        $user = $adminUser !== false ? $adminUser : (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
        $adminPassword = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD');
        $password = $adminPassword !== false ? $adminPassword : (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
        test()->database = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        test()->schema = 'link_session_' . bin2hex(random_bytes(8));
        test()->database->exec('CREATE DATABASE `' . test()->schema . '` CHARACTER SET utf8mb4');
        $childDsn = preg_replace('/;dbname=[^;]*/', '', $dsn) . ';dbname=' . test()->schema;
        test()->environment = ['KADUPUL_LINK_TEST_DSN' => $childDsn, 'KADUPUL_LINK_TEST_USER' => $user, 'KADUPUL_LINK_TEST_PASSWORD' => $password];
    }
    $coverage = $stage !== 'init' && \PHPUnit\Runner\CodeCoverage::instance()->isActive() ? \PHPUnit\Runner\CodeCoverage::instance()->codeCoverage() : null;
    $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'pcov.directory=' . dirname(__DIR__, 2), '-d', 'pcov.exclude=~/(include/vendor|tests)/~', dirname(__DIR__) . '/Fixtures/legacy-link-session-native.php', $scenario, test()->directory, $storage, $stage, $coverage !== null ? 'coverage' : ''], env: test()->environment, timeout: 60);
    $process->run();
    $result = ['status' => $process->getExitCode(), 'out' => $process->getOutput(), 'err' => $process->getErrorOutput()];
    expect($result['status'])->toBe(0, $result['err'] . $result['out'])
        ->and($result['err'])->toBe('');
    $state = json_decode($result['out'], true, 512, JSON_THROW_ON_ERROR);
    if ($coverage !== null) {
        $hits = ['lib/auth.php', $stage === 'save' ? 'src/Navigation/Infrastructure/Legacy/LegacyLinkStore.php' : 'link.php'];
        if ($stage === 'save') {
            $hits[] = 'src/Navigation/Infrastructure/Legacy/LegacyLinkAccess.php';
        }
        if ($storage === 'database') {
            if ($stage === 'save') {
                $hits[] = 'src/IdentityAccess/Infrastructure/Legacy/ReadOnlyDatabaseSessionHandler.php';
            } else {
                array_push($hits, 'include/session.php', 'lib/session_store.php', 'lib/session_data.php', 'src/Platform/Infrastructure/Legacy/LegacyConnectionRegistry.php');
            }
        }
        $report = test()->directory . '/' . $stage . '.coverage';
        $sources = sources();
        $markers = ['persisted-link-state-observed'];
        $child = \NativeChildCoverageEvidence::load($report, dirname(__DIR__, 2), 'tests/Fixtures/legacy-link-session-native.php', "$scenario:$storage:$stage", $sources, $markers, $hits);
        if ($scenario === 'current' || ($scenario === 'grant-full-edit' && $stage === 'viewer-after' && !test()->fullPageEvidenceChecked)) {
            $rejections = \NativeChildCoverageEvidence::verifyRejections(
                $report,
                dirname(__DIR__, 2),
                'tests/Fixtures/legacy-link-session-native.php',
                "$scenario:$storage:$stage",
                $sources,
                $markers,
                $hits,
                $storage === 'database' ? 'lib/session_store.php' : 'src/Navigation/Infrastructure/Legacy/LegacyLinkStore.php',
            );
            // One rejection per registered source and marker, plus ten fixed evidence checks.
            expect($rejections)->toBe(count($sources) + count($markers) + 10);
            test()->fullPageEvidenceChecked = true;
        }
        $coverage->merge($child);
    }
    return $state;
}

function sources(): array
{
    return ['composer.lock', 'tests/Helpers/PhpSource.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'include/session.php', 'cacti.sql', 'lib/session_data.php', 'lib/session_metadata.php', 'lib/session_store.php', 'src/Platform/Infrastructure/Legacy/LegacyConnectionRegistry.php', 'lib/functions.php', 'lib/auth.php', 'link.php', 'templates/navigation/native_link.html.twig', 'src/Navigation/Infrastructure/Symfony/NativeLinkPage.php', 'src/Navigation/Domain/ExternalLink.php', 'src/Navigation/Infrastructure/Legacy/LegacyLinkStore.php', 'src/Navigation/Infrastructure/Legacy/LegacyLinkAccess.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php', 'src/IdentityAccess/Infrastructure/Legacy/SharedSession.php', 'src/IdentityAccess/Infrastructure/Legacy/ReadOnlyDatabaseSessionHandler.php'];
}

test('installed content retains html and global execution scope', function (): void {
    request('current', 'file', 'init');
    $state = request('current', 'file', 'content-present');
    expect($state['status'])->toBe(200)
        ->and($state['output'])->toContain('<div id="content"><strong>Native scope:/</strong></div>');
});

test('missing content keeps the native notice', function (): void {
    request('current', 'file', 'init');
    $state = request('current', 'file', 'content-missing');
    expect($state['status'])->toBe(200)
        ->and(html_entity_decode($state['output']))->toContain("The file 'page.php' does not exist!!");
});

test('viewer escapes the frame attributes and keeps the sandbox', function (): void {
    request('current', 'file', 'init');
    $state = request('current', 'file', 'frame-attributes');
    expect($state['output'])->toContain('src="https://example.com/view?a=1&amp;b=2"')
        ->toContain('title="Viewer &quot;A&quot; &lt;tag&gt;"')
        ->toContain('sandbox="allow-scripts allow-popups allow-forms"')
        ->not->toContain('allow-same-origin');
});

test('missing content displays the filename as text', function (): void {
    request('current', 'file', 'init');
    $state = request('current', 'file', 'unsafe-filename');
    expect($state['output'])->toContain('&lt;tag&gt;.php')->not->toContain('<tag>');
});

test('header suppressed viewer rechecks credentials before lookup', function (string $scenario, string $storage): void {
    request($scenario, $storage, 'init');
    $state = request($scenario, $storage, 'viewer');
    if (in_array($scenario, ['current', 'disabled-guest', 'auth-disabled'], true)) {
        expect($state['status'])->toBe(200)
            ->and($state['output'])->toContain('<iframe id="content"')
            ->and($state['actor'])->toBe($scenario === 'auth-disabled' ? null : 9)
            ->and($state['protected_queries'])->toBe(1)
            ->and($state['revoked'])->toBe($scenario === 'auth-disabled' && $storage === 'database');
    } elseif ($scenario === 'anonymous') {
        expect($state['message'])->toBe('permission_denied')
            ->and($state['actor'])->toBeNull()
            ->and($state['protected_queries'])->toBe(1)
            ->and($state['output'])->toBe('');
    } else {
        expect($state['status'])->toBe(403)
            ->and($state['output'])->toBe('')
            ->and($state['actor'])->toBeNull()
            ->and($state['protected_queries'])->toBe(0)
            ->and($state['revoked'])->toBeTrue()
            ->and($state['remaining'])->toBe(2);
        if ($scenario === 'stale' || str_starts_with($scenario, 'unbound')) {
            expect($state['replay'])->toBeFalse();
        }
    }
})->with('viewer cases');

dataset('viewer cases', function (): iterable {
    foreach (['file', 'database'] as $storage) {
        foreach (['current', 'stale', 'unbound', 'unbound-missing-cookie', 'unbound-malformed-cookie', 'locked', 'disabled', 'disabled-guest', 'missing', 'query-failure', 'anonymous', 'auth-disabled'] as $scenario) {
            yield "$scenario:$storage" => [$scenario, $storage];
        }
    }
});

test('committed grant invalidates actual cached viewer denial', function (string $scenario, string $storage): void {
    request($scenario, $storage, 'init');
    $denied = request($scenario, $storage, 'viewer-before');
    expect($denied['message'])->toBe('permission_denied');
    $saved = request($scenario, $storage, 'save');
    expect($saved['transaction'])->toBeFalse();
    if (in_array($scenario, ['grant-rollback', 'grant-coerce'], true)) {
        expect($saved['failed'])->toBeTrue()
            ->and($saved['grant'])->toBe(0)
            ->and($saved['epoch'])->toBe(0)
            ->and($saved['title'])->toBe('Native viewer')
            ->and(request($scenario, $storage, 'viewer-after')['message'])->toBe('permission_denied');
    } else {
        expect($saved['failed'])->toBeFalse()
            ->and($saved['grant'])->toBe(1)
            ->and($saved['epoch'])->toBe(1)
            ->and($saved['title'])->toBe('Saved viewer');
        $refresh = request($scenario, $storage, 'viewer-after');
        expect($refresh['output'])->toContain('cactiRedirect')
            ->and(request($scenario, $storage, 'viewer-next')['output'])->toContain('<iframe id="content"');
    }
})->with('grant cases');

dataset('grant cases', function (): iterable {
    foreach (['file', 'database'] as $storage) {
        foreach (['grant', 'grant-wrap', 'grant-rollback', 'grant-coerce'] as $scenario) {
            yield "$scenario:$storage" => [$scenario, $storage];
        }
    }
});

test('first full page viewer after save refreshes permissions synchronously', function (string $scenario, string $storage): void {
    request($scenario, $storage, 'init');
    $saved = request($scenario, $storage, 'save');
    expect($saved['failed'])->toBeFalse()
        ->and($saved['epoch'])->toBe(1)
        ->and($saved['grant'])->toBe(1);
    $viewer = request($scenario, $storage, 'viewer-after');
    expect($viewer['status'])->toBe(200)
        ->and($viewer['output'])->toContain('<iframe id="content"')
        ->not->toContain('cactiRedirect')
        ->and($viewer['permission_key'])->toBe(1)
        ->and($viewer['realms'][$saved['id'] + 10000])->toBeTrue()
        ->and($viewer['actor'])->toBe(9)
        ->and($viewer['protected_queries'])->toBe(1)
        ->and($viewer['revoked'])->toBeFalse();
    $repeated = request($scenario, $storage, 'viewer-after');
    expect($repeated['status'])->toBe(200)
        ->and($repeated['output'])->toContain('<iframe id="content"')
        ->not->toContain('cactiRedirect')
        ->and($repeated['permission_key'])->toBe(1)
        ->and($repeated['realms'][$saved['id'] + 10000])->toBeTrue();
})->with('full page cases');

dataset('full page cases', function (): iterable {
    foreach (['file', 'database'] as $storage) {
        foreach (['grant-full-create', 'grant-full-edit', 'grant-full-true'] as $scenario) {
            yield "$scenario:$storage" => [$scenario, $storage];
        }
    }
});

test('full page refresh preserves revocation and rejects malformed header', function (string $scenario, string $storage, string $stage): void {
    request($scenario, $storage, 'init');
    if (in_array($scenario, ['stale', 'locked'], true)) {
        $state = request($scenario, $storage, $stage);
        expect($state['status'])->toBe(403)
            ->and($state['actor'])->toBeNull()
            ->and($state['protected_queries'])->toBe(0);
    } else {
        expect(request($scenario, $storage, 'save')['failed'])->toBeFalse();
        $state = request($scenario, $storage, 'viewer-after');
        expect($state['actor'])->toBe(9);
        if ($scenario === 'grant-full-malformed') {
            expect($state['status'])->toBe(400)
                ->and($state['protected_queries'])->toBe(0);
        } else {
            expect($state['message'])->toBe('permission_denied')
                ->and($state['permission_key'])->toBe(2)
                ->and($state['realms'][10001])->toBeFalse()
                ->and($state['protected_queries'])->toBe(1);
        }
    }
    expect($state['output'])->toBe('');
})->with('full page failure cases');

dataset('full page failure cases', function (): iterable {
    foreach (['file', 'database'] as $storage) {
        foreach (['grant-full-revoked' => ['viewer-after'], 'grant-full-malformed' => ['viewer-after'], 'stale' => ['viewer-malformed', 'viewer-full'], 'locked' => ['viewer-full']] as $scenario => $stages) {
            foreach ($stages as $stage) {
                yield "$scenario:$storage:$stage" => [$scenario, $storage, $stage];
            }
        }
    }
});
