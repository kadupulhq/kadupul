<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\InstallerWorkflow;

use Kadupul\Platform\Application\Installer\InstallerBackend;
use Kadupul\Platform\Application\Installer\InstallerWorkflow;
use Kadupul\Platform\Domain\Installer\InstallerOptions;

dataset('invalid options', function (): iterable {
    yield 'untouched' => [[]];
    yield 'unchecked license' => [['Eula' => false]];
    yield 'nested license' => [['Eula' => [true]]];
    yield 'array profile' => [['Eula' => true, 'Profile' => []]];
    yield 'step injection' => [['Eula' => true, 'Step' => 97]];
    yield 'runtime injection' => [['Eula' => true, 'Runtime' => 'Cli']];
    yield 'nested map' => [['Eula' => true, 'Paths' => ['path_php_binary' => ['bad']]]];
    yield 'oversized value' => [['Eula' => true, 'AutomationRange' => str_repeat('x', 4097)]];
    yield 'null byte' => [['Eula' => true, 'Paths' => ['path_php_binary' => "bad\0path"]]];
    yield 'oversized batch' => [['Eula' => true, 'Templates' => array_fill(0, 501, true)]];
});

test('invalid forms fail before native settings or worker calls', function (array $options): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $backend->expects($this->never())->method('configure');
    $backend->expects($this->never())->method('start');
    $this->expectException(\InvalidArgumentException::class);
    (new InstallerWorkflow($backend))->configure($options);
})->with('invalid options');

test('accepted false and omitted values are not coerced', function (): void {
    foreach ([false, 0, '', '0', 'false', null] as $value) {
        $options = InstallerOptions::fromArray(['Eula' => true, 'AutomationMode' => $value]);
        expect($options->values['AutomationMode'])->toBe($value);
        \PHPUnit\Framework\Assert::assertArrayNotHasKey('AutomationOverride', $options->values);
    }
});

test('blank browser secrets retain values while explicit cli clears remain writable', function (): void {
    foreach ([false, true] as $retainBlankSecrets) {
        $backend = $this->createMock(InstallerBackend::class);
        $backend->expects($this->once())->method('authorize');
        $backend->expects($this->once())->method('configure')->with($this->callback(
            static fn(InstallerOptions $options): bool => array_key_exists('SnmpPassword', $options->values['SnmpOptions']) === !$retainBlankSecrets
                && $options->values['SnmpOptions']['SnmpUsername'] === ''
        ))->willReturn([]);
        (new InstallerWorkflow($backend))->configure(['Eula' => true,
            'SnmpOptions' => ['SnmpPassword' => '', 'SnmpUsername' => '']], $retainBlankSecrets);
    }
});

dataset('invalid starts', function (): iterable {
    yield 'no confirmation' => [str_repeat('a', 64), false, false, true, false];
    yield 'invalid revision' => ['1', true, false, true, false];
    yield 'discovery not confirmed' => [str_repeat('a', 64), true, true, true, false];
    yield 'preflight blocked' => [str_repeat('a', 64), true, false, false, false];
});

test('invalid starts never reserve or launch work', function (string $revision, bool $confirmed, bool $discovery, bool $ready, bool $discoveryConfirmed): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $backend->method('inspect')->willReturn(['ready' => $ready, 'discovery' => $discovery]);
    $backend->expects($this->never())->method('start');
    $this->expectException(\Exception::class);
    (new InstallerWorkflow($backend))->start($revision, $confirmed, $discoveryConfirmed);
})->with('invalid starts');

test('confirmed start passes the reviewed revision and explicit retry', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $backend->method('inspect')->willReturn(['ready' => true, 'discovery' => true]);
    $backend->expects($this->once())->method('start')->with(str_repeat('a', 64), true, true);
    (new InstallerWorkflow($backend))->start(str_repeat('a', 64), true, true, true);
});

test('status cannot configure inspect or start installation', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $backend->expects($this->never())->method('inspect');
    $backend->expects($this->never())->method('configure');
    $backend->expects($this->never())->method('start');
    $backend->expects($this->once())->method('status')->willReturn(['state' => 'failed', 'progress' => 41]);
    expect((new InstallerWorkflow($backend))->status())->toBe(['state' => 'failed', 'progress' => 41]);
});

test('forced completed run returns the verified receipt without mutations', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $backend->expects($this->once())->method('inspect')->willReturn(['mode' => 'complete']);
    $backend->expects($this->once())->method('status')->willReturn(['state' => 'succeeded']);
    $backend->expects($this->never())->method('configure');
    $backend->expects($this->never())->method('start');
    expect((new InstallerWorkflow($backend))->run(['Eula' => true], true, false))->toBe(['state' => 'succeeded']);
});

test('completed run without explicit retry keeps the native refusal', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->never())->method('inspect');
    $backend->expects($this->never())->method('status');
    $backend->expects($this->once())->method('configure')->willThrowException(new \RuntimeException('already complete'));
    $backend->expects($this->never())->method('start');
    $this->expectException(\RuntimeException::class);
    (new InstallerWorkflow($backend))->run(['Eula' => true], false, false);
});

test('completed run still validates supplied options before inspecting', function (array $options): void {
    if ($options === []) {
        $options = ['Step' => 97];
    }
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $backend->expects($this->never())->method('inspect');
    $backend->expects($this->never())->method('status');
    $backend->expects($this->never())->method('configure');
    $backend->expects($this->never())->method('start');
    $this->expectException(\InvalidArgumentException::class);
    (new InstallerWorkflow($backend))->run($options, true, false);
})->with('invalid options');

dataset('unfinished receipts', function (): iterable {
    foreach (['failed', 'partial', 'running', 'not_started'] as $state) {
        yield $state => [$state];
    }
});

test('current schema without succeeded receipt cannot invent success', function (string $state): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->method('inspect')->willReturn(['mode' => 'complete']);
    $backend->method('status')->willReturn(['state' => $state]);
    $backend->expects($this->once())->method('configure')->willThrowException(new \RuntimeException('already complete'));
    $backend->expects($this->never())->method('start');
    $this->expectException(\RuntimeException::class);
    (new InstallerWorkflow($backend))->run(['Eula' => true], true, false);
})->with('unfinished receipts');

test('finishing retry retains its plan and returns its actual outcome', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->method('inspect')->willReturn(['mode' => 'finish', 'revision' => str_repeat('a', 64), 'ready' => true]);
    $backend->expects($this->never())->method('configure');
    $backend->expects($this->once())->method('start')->with(str_repeat('a', 64), true, false);
    $backend->expects($this->once())->method('status')->willReturn(['state' => 'partial']);
    expect((new InstallerWorkflow($backend))->run(['Eula' => true], true, false))->toBe(['state' => 'partial']);
});

test('recovery cannot proceed without stopped worker confirmation', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $backend->expects($this->never())->method('recover');
    $backend->expects($this->never())->method('start');
    $this->expectException(\InvalidArgumentException::class);
    (new InstallerWorkflow($backend))->recover(1, false);
});

test('confirmed recovery only recovers the specified attempt', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $backend->expects($this->once())->method('recover')->with(12);
    $backend->expects($this->never())->method('start');
    $backend->expects($this->never())->method('configure');
    (new InstallerWorkflow($backend))->recover(12, true);
});

test('denial precedes protected reads and input processing', function (): void {
    foreach (['inspect', 'configure', 'start', 'status'] as $operation) {
        $backend = $this->createMock(InstallerBackend::class);
        $backend->method('authorize')->willThrowException(new \RuntimeException('denied'));
        $backend->expects($this->never())->method('inspect');
        $backend->expects($this->never())->method('configure');
        $backend->expects($this->never())->method('start');
        $backend->expects($this->never())->method('status');
        $workflow = new InstallerWorkflow($backend);
        expect(fn() => match ($operation) {
            'configure' => $workflow->configure([]),
            'start' => $workflow->start('', false, false),
            default => $workflow->$operation(),
        })->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toBe('denied');
        }, message: 'Denied operation was admitted.');
    }
});
