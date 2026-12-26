<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallerExecution;

use Kadupul\Platform\Application\Installer\InstallationExecution;
use Kadupul\Platform\Domain\Installer\InstallationMode;

use function Kadupul\Tests\isolated;

// Exercise the installation phase contract through both application and native worker entry points.

dataset('modes', function (): iterable {
    yield 'fresh-primary' => [InstallationMode::Install, true, ['installSelectedTemplates', 'installPrimaryServer', 'disableIncompatiblePlugins']];
    yield 'fresh-remote' => [InstallationMode::Install, false, ['installSelectedTemplates', 'installPrimaryServer', 'disableIncompatiblePlugins']];
    yield 'collector' => [InstallationMode::Collector, false, ['installRemoteCollector']];
    yield 'collector-primary-id' => [InstallationMode::Collector, true, ['installRemoteCollector']];
    yield 'upgrade' => [InstallationMode::Upgrade, true, ['upgradeInstallationDatabase', 'installSelectedTemplates', 'disableIncompatiblePlugins']];
    yield 'downgrade' => [InstallationMode::Downgrade, true, ['disableIncompatiblePlugins']];
    yield 'none' => [InstallationMode::None, true, ['disableIncompatiblePlugins']];
});

// The same phase order reaches native progress/outcome adapters for each persisted mode.
test('application and native entry preserve phase order', function (InstallationMode $mode, bool $primary, array $modeCalls): void {
    isolated(function () use ($mode, $primary, $modeCalls): void {
        $expected = ['checkInstallationStorage', 'refreshInstallationCache', 'beginInstallation', 'convertInstallationTables', ...$modeCalls, 'migrateInstallationDefaults'];
        if ($primary && $mode !== InstallationMode::Collector) {
            $expected[] = 'isPrimaryInstallation';
            $expected[] = 'installPrimaryReferenceContract';
        }
        if (!$primary && $mode !== InstallationMode::Collector) {
            $expected[] = 'isPrimaryInstallation';
        }
        $expected = [...$expected, 'confirmInstallationVersion', 'finishInstallation'];
        if ($mode !== InstallationMode::Collector) {
            $expected[] = 'synchronizeInstallationCollectors';
        }
        $expected[] = 'completeInstallation';
        foreach ([false, true] as $native) {
            $calls = [];
            $actions = actions($calls);
            executeSequence($actions, $mode, $primary, $native);
            expect(array_column($calls, 0))->toBe($expected)
                ->and($calls[2][1])->toBe([$mode->processName()])
                ->and($calls[array_search('finishInstallation', $expected, true)][1])->toBe([$mode->processName(), ''])
                ->and($calls[array_key_last($calls)][1])->toBe(['']);
        }
    });
})->with('modes');

dataset('returned failures', function (): iterable {
    yield 'template' => [InstallationMode::Install, 'installSelectedTemplates', ['installPrimaryServer', 'migrateInstallationDefaults', 'installPrimaryReferenceContract', 'confirmInstallationVersion', 'synchronizeInstallationCollectors']];
    yield 'server' => [InstallationMode::Install, 'installPrimaryServer', ['migrateInstallationDefaults', 'installPrimaryReferenceContract', 'confirmInstallationVersion', 'synchronizeInstallationCollectors']];
    yield 'upgrade' => [InstallationMode::Upgrade, 'upgradeInstallationDatabase', ['installSelectedTemplates', 'migrateInstallationDefaults', 'installPrimaryReferenceContract', 'confirmInstallationVersion', 'synchronizeInstallationCollectors']];
    yield 'collector' => [InstallationMode::Collector, 'installRemoteCollector', ['disableIncompatiblePlugins', 'migrateInstallationDefaults', 'installPrimaryReferenceContract', 'confirmInstallationVersion', 'synchronizeInstallationCollectors']];
    yield 'defaults' => [InstallationMode::Install, 'migrateInstallationDefaults', ['installPrimaryReferenceContract', 'confirmInstallationVersion', 'synchronizeInstallationCollectors']];
    yield 'reference' => [InstallationMode::Install, 'installPrimaryReferenceContract', ['confirmInstallationVersion', 'synchronizeInstallationCollectors']];
    yield 'version' => [InstallationMode::Install, 'confirmInstallationVersion', ['synchronizeInstallationCollectors']];
});

// Returned failures retain diagnostics and never publish a successful completion.
test('returned failure stops later mutation phases', function (InstallationMode $mode, string $phase, array $forbidden): void {
    isolated(function () use ($mode, $phase, $forbidden): void {
        foreach ([false, true] as $native) {
            $calls = [];
            $actions = actions($calls, [$phase => 'fixture failure']);
            executeSequence($actions, $mode, true, $native);
            $names = array_column($calls, 0);
            expect($names)->toContain($phase);
            foreach ($forbidden as $name) {
                expect($names)->not->toContain($name);
            }
            expect($calls[count($calls) - 2])->toBe(['finishInstallation', [$mode->processName(), 'fixture failure']])
                ->and($calls[count($calls) - 1])->toBe(['completeInstallation', ['fixture failure']]);
            if ($mode !== InstallationMode::Collector) {
                expect($names)->toContain('disableIncompatiblePlugins');
            }
        }
    });
})->with('returned failures');

dataset('thrown failures', function (): iterable {
    foreach (['checkInstallationStorage', 'refreshInstallationCache', 'beginInstallation', 'convertInstallationTables', 'installSelectedTemplates', 'installPrimaryServer', 'disableIncompatiblePlugins', 'migrateInstallationDefaults', 'installPrimaryReferenceContract', 'confirmInstallationVersion', 'finishInstallation', 'synchronizeInstallationCollectors', 'completeInstallation'] as $phase) {
        yield $phase => [$phase];
    }
});

// An exception at any phase propagates unchanged and prevents all later callbacks.
test('thrown failure retains the native stop boundary', function (string $phase): void {
    isolated(function () use ($phase): void {
        foreach ([false, true] as $native) {
            $calls = [];
            $failure = new \RuntimeException('fixture interrupted');
            $actions = actions($calls, [], $phase, $failure);
            expect(fn() => executeSequence($actions, InstallationMode::Install, true, $native))->toThrow(function (\RuntimeException $caught) use (&$failure): void {
                expect($caught)->toBe($failure);
            }, message: 'Interrupted installation returned normally.');
            expect($calls[array_key_last($calls)][0])->toBe($phase);
            if ($phase !== 'completeInstallation') {
                expect(array_column($calls, 0))->not->toContain('completeInstallation');
            }
        }
    });
})->with('thrown failures');

// Collector identity is observed after defaults, preserving the native mutation boundary.
test('collector identity is read after preceding operations', function (): void {
    isolated(function (): void {
        foreach ([false, true] as $native) {
            $calls = [];
            $actions = null;
            $afterPhase = static function (string $phase) use (&$actions): void {
                if ($phase === 'migrateInstallationDefaults') {
                    $actions->primary = false;
                }
            };
            $actions = actions($calls, afterPhase: $afterPhase);
            executeSequence($actions, InstallationMode::Upgrade, true, $native);
            expect(array_column($calls, 0))->toContain('isPrimaryInstallation')
                ->and(array_column($calls, 0))->not->toContain('installPrimaryReferenceContract')
                ->and($calls[array_key_last($calls)])->toBe(['completeInstallation', ['']]);
        }
    });
});

// The compatibility adapter reads current configuration rather than retaining an earlier role.
test('native collector identity remains live', function (): void {
    isolated(function (): void {
        require_once dirname(__DIR__, 2) . '/lib/installer.php';
        $instance = (new \ReflectionClass(\Installer::class))->newInstanceWithoutConstructor();
        $present = array_key_exists('config', $GLOBALS);
        $previous = $GLOBALS['config'] ?? null;
        try {
            foreach ([0 => true, 1 => true, 2 => false, 7 => false] as $id => $expected) {
                $GLOBALS['config'] = ['poller_id' => $id];
                expect($instance->isPrimaryInstallation())->toBe($expected);
            }
        } finally {
            if ($present) {
                $GLOBALS['config'] = $previous;
            } else {
                unset($GLOBALS['config']);
            }
        }
    });
});

// Native persisted constants and PHP enum values cannot drift independently.
test('mode numbers match the existing native contract', function (): void {
    isolated(function (): void {
        $calls = [];
        actions($calls);
        expect(array_column(InstallationMode::cases(), 'value'))->toBe([\Installer::MODE_NONE, \Installer::MODE_INSTALL, \Installer::MODE_POLLER, \Installer::MODE_UPGRADE, \Installer::MODE_DOWNGRADE]);
    });
});

/** @param list<array{string, list<mixed>}> $calls
 * @param array<string, string> $failures
 * @param (\Closure(string): void)|null $afterPhase
 * @return \Installer&object{primary: bool}
 */
function actions(array &$calls, array $failures = [], string $throwAt = '', ?\Throwable $error = null, ?\Closure $afterPhase = null): \Installer
{
    require_once dirname(__DIR__, 2) . '/lib/installer.php';
    $record = static function (string $name, array $arguments = []) use (&$calls, $failures, $throwAt, $error, $afterPhase): string {
        $calls[] = [$name, $arguments];
        if ($name === $throwAt && $error !== null) {
            throw $error;
        }
        if ($afterPhase !== null) {
            $afterPhase($name);
        }
        return $failures[$name] ?? '';
    };
    return new class ($record) extends \Installer {
        /** Current native collector identity, read only when the sequence needs it. */
        public bool $primary = true;

        /** @param \Closure(string, list<mixed>): string $record */
        public function __construct(private readonly \Closure $record) {}
        /** Observe collector identity at the reference-contract boundary. */
        public function isPrimaryInstallation(): bool
        {
            ($this->record)(__FUNCTION__, []);
            return $this->primary;
        }

        /** Record this external native capability without database or process I/O. */
        public function checkInstallationStorage(): void
        {
            ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function refreshInstallationCache(): void
        {
            ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function beginInstallation(string $process): void
        {
            ($this->record)(__FUNCTION__, [$process]);
        }
        /** Record this external native capability without database or process I/O. */
        public function convertInstallationTables(): void
        {
            ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function installRemoteCollector(): string
        {
            return ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function installSelectedTemplates(): string
        {
            return ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function installPrimaryServer(): string
        {
            return ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function upgradeInstallationDatabase(): string
        {
            return ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function disableIncompatiblePlugins(): void
        {
            ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function migrateInstallationDefaults(): string
        {
            return ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function installPrimaryReferenceContract(): string
        {
            return ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function confirmInstallationVersion(): string
        {
            return ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function finishInstallation(string $process, string $failure): void
        {
            ($this->record)(__FUNCTION__, [$process, $failure]);
        }
        /** Record this external native capability without database or process I/O. */
        public function synchronizeInstallationCollectors(): void
        {
            ($this->record)(__FUNCTION__, []);
        }
        /** Record this external native capability without database or process I/O. */
        public function completeInstallation(string $failure): void
        {
            ($this->record)(__FUNCTION__, [$failure]);
        }
    };
}

/** Exercise the real private native handoff without running its constructor or external capabilities. */
function executeSequence(\Installer $actions, InstallationMode $mode, bool $primary, bool $native): void
{
    $actions->primary = $primary;
    if (!$native) {
        (new InstallationExecution())->run($actions, $mode);
        return;
    }
    (new \ReflectionProperty(\Installer::class, 'mode'))->setValue($actions, $mode->value);
    (new \ReflectionMethod(\Installer::class, 'install'))->invoke($actions);
}
