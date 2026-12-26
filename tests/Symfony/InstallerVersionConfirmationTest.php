<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\InstallerVersionConfirmation;

use Installer;
use PDO;
use Symfony;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    // Exercise the actual shared public writer, isolating its legacy class
    // and release constant from other kernel/legacy bootstrap test cases.
    define('CACTI_VERSION', trim(file_get_contents(dirname(__DIR__, 2) . '/include/cacti_version')));
    require_once dirname(__DIR__, 2) . '/lib/installer.php';
    $this->previousGlobals = [];
    foreach (['database_sessions', 'database_hostname', 'database_port', 'database_default'] as $key) {
        $this->previousGlobals[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
    }
    $this->database = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
    $this->database->exec('CREATE TABLE version (cacti TEXT PRIMARY KEY)');
    $GLOBALS['database_hostname'] = 'version-fixture';
    $GLOBALS['database_port'] = 0;
    $GLOBALS['database_default'] = 'version-fixture';
    $GLOBALS['database_sessions'] = ['version-fixture:0:version-fixture' => $this->database];
});

dataset('cache refresh cases', function (): iterable {
    foreach (['installer', 'cli'] as $entry) {
        foreach (['warm', 'fresh', 'fallback', 'command-failure', 'configured-other-php'] as $scenario) {
            yield $entry . '-' . $scenario => [$entry, $scenario];
        }
    }
    yield 'cli-invalid-version' => ['cli', 'invalid-version'];
});

test('upgrade refreshes production cache before mutation or success', function (string $entry, string $scenario): void {
    isolated(function () use ($entry, $scenario): void {
        $process = new Symfony\Component\Process\Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/installer-cache-native.php', $entry, $scenario]);
        expect($process->run())->toBe(0, $process->getErrorOutput() . $process->getOutput())
            ->and($process->getErrorOutput())->toBe('');
        $state = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $failed = in_array($scenario, ['command-failure', 'invalid-version'], true);
        expect($state['before'])->toBe($scenario === 'fresh' ? null : 'old')
            ->and($state['after'])->toBe($failed ? 'old' : 'new')
            ->and($state['dev'])->toBe('keep');
        if ($entry === 'installer') {
            expect($state['mutation'])->toBe($failed ? null : 'new')
                ->and($state['error'] !== null)->toBe($failed);
        } else {
            expect($state['exit'])->toBe($failed ? 1 : 0)
                ->and(str_contains($state['output'], 'already up to date'))->toBe(!$failed);
        }
        if (!$failed) {
            expect($state['console_env'])->toBe(['prod', '0']);
        }
        expect((string) $state['error'] . $state['output'])->not->toContain('private-child-');
    });
})->with('cache refresh cases');

afterEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    if ($this->database->inTransaction()) {
        $this->database->rollBack();
    }
    foreach ($this->previousGlobals as $key => [$present, $value]) {
        if ($present) {
            $GLOBALS[$key] = $value;
        } else {
            unset($GLOBALS[$key]);
        }
    }
});

function confirm(): bool
{
    return Installer::recordInstalledVersion();
}

function versions(): array
{
    return test()->database->query('SELECT cacti FROM version ORDER BY cacti')->fetchAll(PDO::FETCH_COLUMN);
}

dataset('initial versions', function (): iterable {
    yield [null];
    yield ['1.2.33'];
    yield ['current'];
});

test('empty fresh upgrade and idempotent markers are confirmed', function (?string $previous): void {
    isolated(function () use ($previous): void {
        if ($previous !== null) {
            $this->database->prepare('INSERT INTO version VALUES(?)')->execute([$previous === 'current' ? CACTI_VERSION : $previous]);
        }
        expect(confirm())->toBeTrue()
            ->and(versions())->toBe([CACTI_VERSION])
            ->and($this->database->inTransaction())->toBeFalse();
    });
})->with('initial versions');

dataset('write cases', function (): iterable {
    yield ['INSERT', null];
    yield ['UPDATE', '1.2.33'];
});

test('real silent write refusal retains prior marker', function (string $operation, ?string $previous): void {
    isolated(function () use ($operation, $previous): void {
        if ($previous !== null) {
            $this->database->prepare('INSERT INTO version VALUES(?)')->execute([$previous]);
        }
        $this->database->exec("CREATE TRIGGER refuse_version BEFORE $operation ON version BEGIN SELECT RAISE(ABORT,'version write refused'); END");
        expect(confirm())->toBeFalse()
            ->and(versions())->toBe($previous === null ? [] : [$previous])
            ->and($this->database->inTransaction())->toBeFalse();
        $this->database->exec('DROP TRIGGER refuse_version');
        expect(confirm())->toBeTrue()
            ->and(versions())->toBe([CACTI_VERSION]);
    });
})->with('write cases');

test('real readback mismatch rolls back before publishing marker', function (string $operation, ?string $previous): void {
    isolated(function () use ($operation, $previous): void {
        if ($previous !== null) {
            $this->database->prepare('INSERT INTO version VALUES(?)')->execute([$previous]);
        }
        $this->database->exec("CREATE TRIGGER alter_version AFTER $operation ON version BEGIN UPDATE version SET cacti='wrong-marker'; END");
        expect(confirm())->toBeFalse()
            ->and(versions())->toBe($previous === null ? [] : [$previous])
            ->and($this->database->inTransaction())->toBeFalse();
    });
})->with('write cases');

test('caller transaction and earlier writes are preserved', function (): void {
    isolated(function (): void {
        $this->database->exec("INSERT INTO version VALUES('1.2.33')");
        $this->database->exec('CREATE TABLE caller_work (value TEXT)');
        $this->database->beginTransaction();
        $this->database->exec("INSERT INTO caller_work VALUES('preserve')");
        expect(confirm())->toBeFalse()
            ->and($this->database->inTransaction())->toBeTrue()
            ->and(versions())->toBe(['1.2.33'])
            ->and($this->database->query('SELECT value FROM caller_work')->fetchColumn())->toBe('preserve');
    });
});

test('malformed multiple markers are retained on refusal', function (): void {
    isolated(function (): void {
        $this->database->exec("INSERT INTO version VALUES('1.2.32'),('1.2.33')");
        expect(confirm())->toBeFalse()
            ->and(versions())->toBe(['1.2.32', '1.2.33'])
            ->and($this->database->inTransaction())->toBeFalse();
    });
});

test('intermediate marker is confirmed without publishing the final release', function (): void {
    isolated(function (): void {
        $this->database->exec("INSERT INTO version VALUES('1.2.30')");
        expect(Installer::recordUpgradeVersion('1.2.31'))->toBeTrue()
            ->and(versions())->toBe(['1.2.31'])
            ->and($this->database->inTransaction())->toBeFalse()
            ->and(confirm())->toBeTrue()
            ->and(versions())->toBe([CACTI_VERSION]);
    });
});

test('rejected intermediate marker preserves the confirmed retry version', function (): void {
    isolated(function (): void {
        $this->database->exec("INSERT INTO version VALUES('1.2.30')");
        $this->database->exec("CREATE TRIGGER refuse_intermediate BEFORE UPDATE ON version WHEN NEW.cacti='1.2.31' BEGIN SELECT RAISE(ABORT,'intermediate version refused'); END");
        expect(Installer::recordUpgradeVersion('1.2.31'))->toBeFalse()
            ->and(versions())->toBe(['1.2.30'])
            ->and($this->database->inTransaction())->toBeFalse();
        $this->database->exec('DROP TRIGGER refuse_intermediate');
        expect(Installer::recordUpgradeVersion('1.2.31'))->toBeTrue()
            ->and(versions())->toBe(['1.2.31']);
    });
});

test('intermediate commit refusal rolls back and remains retryable', function (): void {
    isolated(function (): void {
        $this->database->exec('PRAGMA foreign_keys = ON');
        $this->database->exec("INSERT INTO version VALUES('1.2.30'); CREATE TABLE admitted (value TEXT PRIMARY KEY); INSERT INTO admitted VALUES('1.2.30'); CREATE TABLE commit_guard (value TEXT REFERENCES admitted(value) DEFERRABLE INITIALLY DEFERRED); CREATE TRIGGER guard_commit AFTER UPDATE ON version BEGIN INSERT INTO commit_guard VALUES(NEW.cacti); END");
        expect(Installer::recordUpgradeVersion('1.2.31'))->toBeFalse()
            ->and(versions())->toBe(['1.2.30'])
            ->and($this->database->query('SELECT value FROM commit_guard')->fetchAll(PDO::FETCH_COLUMN))->toBe([])
            ->and($this->database->inTransaction())->toBeFalse();
        $this->database->exec("INSERT INTO admitted VALUES('1.2.31')");
        expect(Installer::recordUpgradeVersion('1.2.31'))->toBeTrue()
            ->and(versions())->toBe(['1.2.31']);
    });
});
