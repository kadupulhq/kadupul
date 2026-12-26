<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallerConfiguration;

use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Legacy\LegacyInstallerClient;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InstallerCommand;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

test('presets never accept the license or start a worker during validation', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->never())->method('run');
    foreach (['standalone', 'collector'] as $preset) {
        $command = command($worker);
        expect($command->execute(['--validate' => true, '--preset' => $preset, '--output' => 'json']))->toBe(2)
            ->and($command->getDisplay())->toContain('Accept the license');
        $command = command($worker);
        expect($command->execute(['--validate' => true, '--preset' => $preset, '--accept-eula' => true, '--output' => 'json']))->toBe(0)
            ->and(json_decode($command->getDisplay(), true, 8, JSON_THROW_ON_ERROR))->toBe(['ok' => true, 'valid' => true]);
    }
});

test('collector preset preserves explicit settings and uses an expected native role', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->once())->method('run')->with(
        'legacy-installer.php',
        'KADUPUL_INSTALLER_RESULT',
        $this->callback(static fn(array $request): bool => $request['action'] === 'configure'
            && $request['options'] === ['Mode' => '2', 'AutomationMode' => '1', 'Profile' => '007',
                'Templates' => ['all' => '0'], 'Eula' => true]),
        null
    )->willReturn(['ok' => false, 'output' => '', 'errors' => '', 'result' => ['data' => ['error' => 'Fixture refused persistence.']]]);
    configuration('{"Profile":"007","Templates":{"all":"0"}}', function (string $file) use ($worker): void {
        $command = command($worker);
        expect($command->execute(['--action' => 'configure', '--preset' => 'collector',
            '--configuration' => $file, '--automationmode' => '1', '--accept-eula' => true]))->toBe(1);
    });
});

test('preset conflicts and observation or retry combinations never reach worker', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->never())->method('run');
    foreach ([['--preset' => 'standalone'], ['--preset' => 'collector', '--action' => 'status'],
        ['--preset' => 'standalone', '--install' => true, '--force' => true],
        ['--preset' => 'unknown', '--validate' => true],
        ['--preset' => 'standalone', '--validate' => true, '--mode' => '2']] as $arguments) {
        $command = command($worker);
        expect($command->execute($arguments + ['--accept-eula' => true, '--output' => 'json']))->toBe(2);
        $data = json_decode($command->getDisplay(), true, 8, JSON_THROW_ON_ERROR);
        expect($data['ok'])->toBeFalse();
        \PHPUnit\Framework\Assert::assertArrayHasKey('code', $data['error']);
    }
});

function command(LegacyWorkerRunner $worker): CommandTester
{
    $version = new InstallationVersion(
        dirname(__DIR__, 2),
        DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
        new Filesystem(),
        new MockClock()
    );
    return new CommandTester(new InstallerCommand(new LegacyInstallerClient($worker), new CliPresentation(), $version));
}

/** @param callable(string): void $run */
function configuration(string $contents, callable $run): void
{
    $file = tempnam(sys_get_temp_dir(), 'installer-config-');
    expect($file)->not->toBeFalse();
    try {
        expect(file_put_contents($file, $contents))->toBe(strlen($contents));
        $run($file);
    } finally {
        unlink($file);
    }
}

test('local validation never calls the native worker or returns secret values', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->never())->method('run');
    configuration('{"Eula":true,"AutomationMode":"0","Profile":"01","SnmpOptions":{"SnmpPassword":"private-validation-canary"}}', function (string $file) use ($worker): void {
        $command = command($worker);
        expect($command->execute(['--validate' => true, '--configuration' => $file, '--output' => 'json']))->toBe(0)
            ->and(json_decode($command->getDisplay(), true, 8, JSON_THROW_ON_ERROR))->toBe(['ok' => true, 'valid' => true])
            ->and($command->getDisplay())->not->toContain('private-validation-canary');
    });
});

test('environment references reach only the sensitive worker input', function (): void {
    $name = 'KADUPUL_INSTALLER_TEST_REFERENCE_' . bin2hex(random_bytes(8));
    putenv($name . '=private-reference-canary');
    try {
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->expects($this->once())->method('run')->with(
            'legacy-installer.php',
            'KADUPUL_INSTALLER_RESULT',
            $this->callback(static fn(array $request): bool => $request['options']['SnmpOptions'] === [
                'SnmpCommunity' => 'literal-${UNCHANGED}', 'SnmpPassword' => 'private-reference-canary', 'SnmpPrivPassphrase' => '']),
            null
        )
            ->willReturn(['ok' => false, 'output' => '', 'errors' => '', 'result' => ['data' => ['error' => 'Fixture refused persistence.']]]);
        configuration(json_encode(['Eula' => true, 'SnmpOptions' => ['SnmpCommunity' => 'literal-${UNCHANGED}',
            'SnmpPassword' => ['env' => $name], 'SnmpPrivPassphrase' => '']], JSON_THROW_ON_ERROR), function (string $file) use ($worker): void {
                $command = command($worker);
                expect($command->execute(['--action' => 'configure', '--configuration' => $file, '--output' => 'json']))->toBe(1)
                    ->and($command->getDisplay())->not->toContain('private-reference-canary');
            });
    } finally {
        putenv($name);
    }
});

test('missing or malformed references fail without exposing names or configuration', function (): void {
    $name = 'KADUPUL_INSTALLER_MISSING_' . bin2hex(random_bytes(8));
    $references = [['SnmpPassword' => ['env' => $name]], ['SnmpPassword' => ['env' => 'bad-private-name!']],
        ['SnmpPassword' => ['env' => $name, 'fallback' => 'private-reference-canary']], ['SnmpUsername' => ['env' => $name]]];
    foreach ($references as $reference) {
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->expects($this->never())->method('run');
        configuration(json_encode(['Eula' => true, 'SnmpOptions' => $reference], JSON_THROW_ON_ERROR), function (string $file) use ($worker, $name): void {
            $command = command($worker);
            expect($command->execute(['--validate' => true, '--configuration' => $file, '--output' => 'json']))->toBe(2);
            $error = json_decode($command->getDisplay(), true, 8, JSON_THROW_ON_ERROR);
            expect($error['ok'])->toBeFalse()
                ->and($error['error']['code'])->toBe('invalid_configuration')
                ->and($command->getDisplay())->not->toContain($name)
                ->and($command->getDisplay())->not->toContain('private-reference-canary')
                ->and($command->getDisplay())->not->toContain('bad-private-name');
        });
    }
});

test('resolved secrets keep the existing empty and maximum length rules', function (): void {
    $name = 'KADUPUL_INSTALLER_BOUNDARY_' . bin2hex(random_bytes(8));
    try {
        foreach (['' => 0, str_repeat('x', 4096) => 0, str_repeat('x', 4097) => 2] as $value => $exit) {
            putenv($name . '=' . $value);
            $worker = $this->createMock(LegacyWorkerRunner::class);
            $worker->expects($this->never())->method('run');
            configuration(json_encode(['Eula' => true, 'SnmpOptions' => ['SnmpPrivPassphrase' => ['env' => $name]]], JSON_THROW_ON_ERROR), function (string $file) use ($worker, $exit): void {
                $command = command($worker);
                expect($command->execute(['--validate' => true, '--configuration' => $file, '--output' => 'json']))->toBe($exit)
                    ->and($command->getDisplay())->not->toContain(str_repeat('x', 20));
            });
        }
    } finally {
        putenv($name);
    }
});

test('explicit flags override an unavailable json secret reference', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->never())->method('run');
    $name = 'KADUPUL_INSTALLER_MISSING_' . bin2hex(random_bytes(8));
    configuration(json_encode(['Eula' => true, 'SnmpOptions' => ['SnmpPassword' => ['env' => $name]]], JSON_THROW_ON_ERROR), function (string $file) use ($worker): void {
        $command = command($worker);
        expect($command->execute(['--validate' => true, '--configuration' => $file, '--snmp' => ['Password:private-override-canary'], '--output' => 'json']))->toBe(0)
            ->and($command->getDisplay())->not->toContain('private-override-canary');
    });
});

test('invalid json and domain options use the same validation envelope', function (): void {
    foreach (['{"SnmpOptions":{"SnmpPassword":"private-json-canary"', '{"Eula":true,"Profile":"1e2"}', '{}'] as $contents) {
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->expects($this->never())->method('run');
        configuration($contents, function (string $file) use ($worker): void {
            $command = command($worker);
            expect($command->execute(['--validate' => true, '--configuration' => $file, '--output' => 'json']))->toBe(2);
            $error = json_decode($command->getDisplay(), true, 8, JSON_THROW_ON_ERROR);
            expect(array_keys($error))->toBe(['ok', 'error'])
                ->and($error['ok'])->toBeFalse()
                ->and(array_keys($error['error']))->toBe(['code', 'message'])
                ->and($error['error']['code'])->toBe('invalid_configuration')
                ->and($command->getDisplay())->not->toContain('private-json-canary');
        });
    }
});

test('json lists are rejected even when flags supply the required license', function (): void {
    foreach (['[]', '[{}]', 'null', '"private-root-canary"'] as $contents) {
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->expects($this->never())->method('run');
        configuration($contents, function (string $file) use ($worker): void {
            $command = command($worker);
            expect($command->execute(['--validate' => true, '--accept-eula' => true, '--configuration' => $file, '--output' => 'json']))->toBe(2);
            $error = json_decode($command->getDisplay(), true, 8, JSON_THROW_ON_ERROR);
            expect($error['error']['message'])->toBe('Configuration must be a JSON object.')
                ->and($command->getDisplay())->not->toContain('private-root-canary');
        });
    }
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->never())->method('run');
    configuration('{}', function (string $file) use ($worker): void {
        expect(command($worker)->execute(['--validate' => true, '--accept-eula' => true, '--configuration' => $file]))->toBe(0);
    });
});

test('validation rejects execution status and recovery before any worker', function (): void {
    foreach ([['--install' => true], ['--action' => 'start'], ['--action' => 'status'], ['--action' => 'recover']] as $flags) {
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->expects($this->never())->method('run');
        $command = command($worker);
        expect($command->execute($flags + ['--validate' => true, '--accept-eula' => true, '--output' => 'json']))->toBe(2)
            ->and(json_decode($command->getDisplay(), true, 8, JSON_THROW_ON_ERROR)['error']['code'])->toBe('invalid_arguments');
    }
});
