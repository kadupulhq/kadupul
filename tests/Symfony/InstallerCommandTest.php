<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallerCommand;

use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Legacy\LegacyInstallerClient;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\InstallerCommand;
use Kadupul\Platform\Infrastructure\Symfony\Console\InstallerLegacyArguments;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

function plan(): array
{
    return ['mode' => 'install', 'schema' => 'new_install', 'target' => '1.2.44',
        'ready' => true, 'discovery' => false, 'job' => ['state' => 'not_started'],
        'checks' => [['name' => 'PHP', 'ok' => true, 'observed' => '8.4.25', 'remedy' => 'Enable the required runtime.']]];
}

function statusReceipt(string $state): array
{
    $complete = in_array($state, ['succeeded', 'partial'], true);
    return ['state' => $state, 'schema' => $complete ? '1.2.44' : 'new_install', 'phase' => 'Waiting for the installation worker',
        'progress' => $complete ? 100 : 0, 'attempt' => 1, 'pending_collectors' => $state === 'partial' ? 1 : 0,
        'error' => in_array($state, ['failed', 'partial'], true) ? 'Installation stopped.' : null];
}

function command(LegacyWorkerRunner $worker, ?CliPresentation $presentation = null): CommandTester
{
    $version = new InstallationVersion(
        dirname(__DIR__, 2),
        DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
        new Filesystem(),
        new MockClock()
    );
    return new CommandTester(new InstallerCommand(new LegacyInstallerClient($worker), $presentation ?? new CliPresentation(), $version));
}

test('legacy help and version do not start any worker', function (): void {
    foreach ([LegacyRequest::Help, LegacyRequest::Version] as $request) {
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->expects($this->never())->method('run');
        $presentation = new CliPresentation();
        $presentation->forLegacy($request);
        $command = command($worker, $presentation);
        expect($command->execute([]))->toBe(0)
            ->and($command->getDisplay())->toContain('Kadupul Installer');
    }
});

test('untouched configure fails before starting native worker', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->never())->method('run');
    $command = command($worker);
    expect($command->execute(['--action' => 'configure']))->toBe(2)
        ->and($command->getDisplay())->toContain('Accept the license');
});

test('valid options preserve disabled mode and profile identity through stdin', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->once())->method('run')->with(
        'legacy-installer.php',
        'KADUPUL_INSTALLER_RESULT',
        $this->callback(static fn(array $request): bool => $request['options']['AutomationMode'] === '0'
            && $request['options']['Profile'] === '01' && $request['action'] === 'configure'),
        null
    )
        ->willReturn(['ok' => true, 'output' => '', 'errors' => '', 'result' => ['data' => plan()]]);
    $command = command($worker);
    expect($command->execute(['--action' => 'configure', '--accept-eula' => true,
        '--automationmode' => '0', '--collection-profile' => '01', '--output' => 'json']))->toBe(0)
        ->and(json_decode($command->getDisplay(), true))->toBe(plan());
});

test('empty worker receipt cannot be reported as success', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturn(['ok' => true, 'output' => '', 'errors' => '', 'result' => ['data' => []]]);
    $command = command($worker);
    expect($command->execute(['--output' => 'json']))->toBe(1);
    \PHPUnit\Framework\Assert::assertArrayHasKey('error', json_decode($command->getDisplay(), true));
});

test('discovery receipt without its range fails before text rendering', function (): void {
    $plan = plan();
    $plan['discovery'] = true;
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturn(['ok' => true, 'output' => '', 'errors' => '', 'result' => ['data' => $plan]]);
    $command = command($worker);
    expect($command->execute([]))->toBe(1)
        ->and($command->getDisplay())->toContain('Installer worker did not confirm an outcome.');
});

test('nonempty but incomplete receipt cannot publish success', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturn(['ok' => true, 'output' => '', 'errors' => '', 'result' => ['data' => ['state' => 'succeeded']]]);
    $command = command($worker);
    expect($command->execute(['--action' => 'status', '--output' => 'json']))->toBe(1);
    \PHPUnit\Framework\Assert::assertArrayHasKey('error', json_decode($command->getDisplay(), true));
});

test('worker exceptions remain unconfirmed without printing sensitive diagnostics', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->once())->method('run')->willThrowException(new \RuntimeException('private-worker-stdin-canary'));
    $command = command($worker);
    expect($command->execute(['--output' => 'json']))->toBe(1)
        ->and($command->getDisplay())->not->toContain('private-worker-stdin-canary')
        ->and($command->getDisplay())->toContain('Check status before retrying');
});

test('start does not claim completion for a waiting receipt', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturn(['ok' => true, 'output' => '', 'errors' => '', 'result' => ['data' => statusReceipt('waiting')]]);
    expect(command($worker)->execute(['--install' => true, '--accept-eula' => true, '--output' => 'json']))->toBe(1);
});

test('start requires a complete receipt for the expected schema', function (): void {
    foreach (['1.2.44' => 0, '1.2.43' => 1, '1.2.33' => 1] as $schema => $expectedExit) {
        $receipt = statusReceipt('succeeded');
        $receipt['schema'] = $schema;
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->method('run')->willReturn(['ok' => true, 'output' => '', 'errors' => '', 'result' => ['data' => $receipt]]);
        expect(command($worker)->execute(['--install' => true, '--accept-eula' => true, '--output' => 'json']))->toBe($expectedExit);
    }
});

test('partial collector completion still returns failure', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturn(['ok' => true, 'output' => '', 'errors' => '', 'result' => ['data' => statusReceipt('partial')]]);
    $command = command($worker);
    expect($command->execute(['--install' => true, '--accept-eula' => true, '--output' => 'json']))->toBe(1)
        ->and(json_decode($command->getDisplay(), true)['state'])->toBe('partial');
});

test('completed schema does not hide a rejected runtime check', function (): void {
    $plan = plan();
    $plan['mode'] = 'complete';
    $plan['schema'] = $plan['target'];
    $plan['ready'] = false;
    $plan['checks'][0]['ok'] = false;
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturn(['ok' => true, 'output' => '', 'errors' => '', 'result' => ['data' => $plan]]);
    expect(command($worker)->execute(['--output' => 'json']))->toBe(1);
});

test('recovery requires an exact attempt and explicit stopped worker acknowledgement', function (): void {
    foreach ([[], ['--attempt' => '1'], ['--attempt' => '1e2', '--force' => true], ['--attempt' => '0', '--force' => true]] as $arguments) {
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->expects($this->never())->method('run');
        expect(command($worker)->execute(['--action' => 'recover'] + $arguments))->toBe(2);
    }
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->once())->method('run')->with(
        'legacy-installer.php',
        'KADUPUL_INSTALLER_RESULT',
        $this->callback(static fn(array $request): bool => $request['action'] === 'recover'
            && $request['attempt'] === 12 && $request['retry'] === true),
        null
    )
        ->willReturn(['ok' => true, 'output' => '', 'errors' => '', 'result' => ['data' => statusReceipt('failed')]]);
    expect(command($worker)->execute(['--action' => 'recover', '--attempt' => '12', '--force' => true, '--output' => 'json']))->toBe(0);
});

test('malformed ini does not print source values and restores the error handler', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'installer-ini-');
    expect($file)->toBeString();
    file_put_contents($file, 'SnmpPassword = "private-parser-canary');
    $notices = [];
    set_error_handler(static function (int $level, string $message) use (&$notices): bool {
        $notices[] = $message;
        return true;
    });
    try {
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->expects($this->never())->method('run');
        $command = command($worker);
        expect($command->execute(['--action' => 'configure', '--ini' => $file]))->toBe(2)
            ->and($command->getDisplay())->not->toContain('private-parser-canary')
            ->and($notices)->toBe([]);
        trigger_error('handler-restored', E_USER_NOTICE);
        expect($notices)->toBe(['handler-restored']);
    } finally {
        restore_error_handler();
        unlink($file);
    }
});

test('legacy repeated flags and aliases preserve the original argument boundaries', function (): void {
    [$input, $special] = (new InstallerLegacyArguments())->translate(['--path=php_binary:/path with spaces/php',
        '--path=rrdtool:/usr/bin/rrdtool', '--snmp=Password:fixture:delimiter', '-p=01', '-am=0', '-j=/tmp/config with spaces.json']);
    expect($special)->toBeNull()
        ->and($input['--path'])->toBe(['php_binary:/path with spaces/php', 'rrdtool:/usr/bin/rrdtool'])
        ->and($input['--snmp'])->toBe(['Password:fixture:delimiter'])
        ->and($input['--collection-profile'])->toBe('01')
        ->and($input['--automationmode'])->toBe('0')
        ->and($input['--configuration'])->toBe('/tmp/config with spaces.json')
        ->and(implode(' ', (new InstallerLegacyArguments())->invalid('--snmp=sensitive-value')))->not->toContain('sensitive-value');
});
