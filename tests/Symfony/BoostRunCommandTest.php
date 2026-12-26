<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\BoostRunCommand;

use Kadupul\Graphing\Infrastructure\Symfony\BoostRunCommand;
use Kadupul\Graphing\Infrastructure\Symfony\BoostRunHandler;
use Kadupul\Graphing\Infrastructure\Symfony\BoostState;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/kadupul-boost-command-' . bin2hex(random_bytes(8));
});

afterEach(function (): void {
    (new Filesystem())->remove($this->directory);
});

function command(LegacyWorkerRunner $worker): CommandTester
{
    return new CommandTester(new BoostRunCommand(new BoostRunHandler($worker, null), new BoostState(test()->directory)));
}

/** @param array<string, mixed> $result */
function worker(array $result, bool $ok, string $output = ''): LegacyWorkerRunner
{
    $worker = test()->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturnCallback(static function (string $script, string $marker, array $command, ?float $timeout, ?\Closure $progress) use ($result, $ok, $output): array {
        if ($output !== '' && $progress !== null) {
            $progress('out', $output);
        }

        return ['output' => '', 'errors' => '', 'ok' => $ok, 'result' => $result];
    });

    return $worker;
}

test('busy lock exits two without starting the master', function (): void {
    $lock = (new BoostState($this->directory))->lock();
    expect($lock->acquire())->toBeTrue();
    try {
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->expects($this->never())->method('run');
        $tester = command($worker);
        expect($tester->execute(['--json' => true]))->toBe(2)
            ->and(json_decode($tester->getDisplay(), true)['status'])->toBe('busy');
    } finally {
        $lock->release();
    }
});

test('worker failure exits one and releases the lock', function (): void {
    $tester = command(worker(['status' => 'failed'], false));
    expect($tester->execute(['--json' => true]))->toBe(1)
        ->and(json_decode($tester->getDisplay(), true)['status'])->toBe('failed');
    $lock = (new BoostState($this->directory))->lock();
    expect($lock->acquire())->toBeTrue();
    $lock->release();
});

test('json output shape', function (): void {
    $tester = command(worker(['status' => 'ok'], true, "progress line\n"));
    expect($tester->execute(['--json' => true]))->toBe(0);
    // Master progress stays out of machine-readable output.
    expect(trim($tester->getDisplay()))->toBe('{"status":"ok"}');
});

test('force and debug reach the worker', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->once())->method('run')
        ->with('legacy-boost-master.php', 'BOOST_MASTER', ['force' => true, 'debug' => true], null)
        ->willReturn(['output' => '', 'errors' => '', 'ok' => true, 'result' => ['status' => 'ok']]);
    expect(command($worker)->execute(['--force' => true, '--debug' => true]))->toBe(0);
});

test('text mode streams master output', function (): void {
    $tester = command(worker(['status' => 'ok'], true, "INFO: Boost has no items\n"));
    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toContain('INFO: Boost has no items');
});

test('worker exception is sanitized', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willThrowException(new \RuntimeException('private-host'));
    $tester = command($worker);
    expect($tester->execute(['--json' => true]))->toBe(1)
        ->and($tester->getDisplay())->not->toContain('private-');
});

test('command is registered by symfony', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->expects($this->once())->method('run')->willReturn(['output' => '', 'errors' => '', 'ok' => true, 'result' => ['status' => 'ok']]);
        $kernel->getContainer()->get('test.service_container')->set(LegacyWorkerRunner::class, $worker);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        expect($tester->run(['command' => 'kadupul:boost:run', '--json' => true]))->toBe(0)
            ->and(json_decode($tester->getDisplay(), true)['status'])->toBe('ok');
    } finally {
        $kernel->shutdown();
    }
});
