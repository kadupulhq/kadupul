<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceRemovalCommandInput;

use Kadupul\Inventory\Domain\DeviceRemovalPolicy;
use RuntimeException;

require_once __DIR__ . '/../Helpers/PhpSource.php';
// A fixed first-party function body; the worker itself needs a Cacti bootstrap.
eval('namespace ' . __NAMESPACE__ . '; use RuntimeException; use Kadupul\Inventory\Domain\DeviceRemovalPolicy;' . \test_php_function_source(file_get_contents(__DIR__ . '/../../bin/legacy-device-remove.php'), 'device_removal_command'));

// nosemgrep: php.lang.security.eval-use.eval-use

/** @return array{actor: int, selection: array<string, mixed>, policy: string} */
function command(array $selection = ['7' => ['revision' => 'a']]): array
{
    return ['actor' => 3, 'selection' => $selection, 'policy' => 'retain'];
}

test('a payload at the limit is accepted', function (): void {
    $padding = command(['7' => ['revision' => '']]);
    $json = json_encode($padding, JSON_THROW_ON_ERROR);
    $padding['selection']['7']['revision'] = str_repeat('a', 16000 - strlen($json));
    $json = json_encode($padding, JSON_THROW_ON_ERROR);

    expect(strlen($json))->toBe(16000)
        ->and(device_removal_command($json)['actor'])->toBe(3);
});

test('a payload over the limit is rejected', function (): void {
    $over = command(['7' => ['revision' => str_repeat('a', 16001)]]);

    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('Payload too large');
    device_removal_command(json_encode($over, JSON_THROW_ON_ERROR));
});

test('nesting deeper than the decoder allows is rejected', function (): void {
    $deep = command(['7' => ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => ['g' => 1]]]]]]]]);

    $this->expectException(\JsonException::class);
    device_removal_command(json_encode($deep, JSON_THROW_ON_ERROR));
});

test('a malformed command is rejected', function (array $command): void {
    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('Invalid command');
    device_removal_command(json_encode($command, JSON_THROW_ON_ERROR));
})->with('malformed');

dataset('malformed', function (): iterable {
    yield 'unknown key' => [command() + ['extra' => 1]];
    yield 'actor is not an id' => [array_merge(command(), ['actor' => 0])];
    yield 'actor is a string' => [array_merge(command(), ['actor' => '3'])];
    yield 'selection is not an array' => [array_merge(command(), ['selection' => 'all'])];
    yield 'policy is unknown' => [array_merge(command(), ['policy' => 'erase'])];
});

test('the accepted policies are the declared ones', function (): void {
    foreach (DeviceRemovalPolicy::cases() as $policy) {
        expect(device_removal_command(json_encode(array_merge(command(), ['policy' => $policy->value]), JSON_THROW_ON_ERROR))['policy'])->toBe($policy->value);
    }
});
