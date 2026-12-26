<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyDiscoveredDeviceAdd;

use Kadupul\Automation\Infrastructure\Legacy\LegacyDiscoveredDeviceAdd;

// What bin/legacy-discovered-device-add.php suggests and adds, with the legacy calls recorded.

/** automation_devices rows as db_fetch_row_prepared() returns them. */
const DEVICES = [
    7 => ['id' => '7', 'network_id' => '2', 'hostname' => 'edge', 'ip' => '10.0.0.7', 'sysName' => 'edge.example', 'sysDescr' => 'Cisco IOS'],
    8 => ['id' => '8', 'network_id' => '9', 'hostname' => ' ', 'ip' => '10.0.0.8', 'sysName' => '', 'sysDescr' => 'Linux'],
];

beforeEach(function (): void {
    $this->calls = [];
    $this->command = null;
    $this->matches = [];
});

test('the suggestion is the template every selected result matches', function (): void {
    $this->command = ['command' => 'suggest', 'devices' => [7, 8]];
    $this->matches = ['Cisco IOS' => ['host_template' => '5', 'availability_method' => '3'], 'Linux' => ['host_template' => '5', 'availability_method' => '2']];
    expect(worker()->run())->toBe(['status' => 'ok', 'host_template' => 5, 'availability_method' => 2])
        ->and($this->calls)->toBe([['strict', null], ['rows', [7, 8]], ['os', ['Cisco IOS', 'edge.example']], ['os', ['Linux', '']]]);

    foreach ([
        'different templates' => ['Cisco IOS' => ['host_template' => '5', 'availability_method' => '3'], 'Linux' => ['host_template' => '6', 'availability_method' => '3']],
        'one unmatched' => ['Cisco IOS' => ['host_template' => '5', 'availability_method' => '3'], 'Linux' => false],
        'no template' => ['Cisco IOS' => ['host_template' => '0', 'availability_method' => '3']],
    ] as $case => $matches) {
        $this->matches = $matches;
        expect(worker()->run())->toBe(['status' => 'ok', 'host_template' => 0, 'availability_method' => 0], $case);
    }
});

test('adding uses the chosen settings and the finding networks ping options', function (): void {
    $this->command = ['command' => 'add', 'actor' => 42, 'devices' => [7, 8, 9], 'poller_id' => 2, 'host_template' => 5, 'availability_method' => 3];
    expect(worker()->run())->toBe(['status' => 'ok', 'devices' => [
        7 => ['outcome' => 'added', 'description' => 'edge'],
        // A refused save, named by address when the result has no host name.
        8 => ['outcome' => 'failed', 'description' => '10.0.0.8'],
        9 => ['outcome' => 'missing', 'description' => ''],
    ]]);
    $added = array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'add'));
    expect(array_diff_key($added[0][1], DEVICES[7]))->toBe(['poller_id' => 2, 'host_template' => 5, 'availability_method' => 3, 'notes' => 'Added manually.', 'snmp_sysName' => 'edge.example',
        'ping_method' => '2', 'ping_port' => '23', 'ping_timeout' => '400', 'ping_retries' => '1']);
    // Network 9 is gone, so the device keeps its own ping settings.
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('ping_method', $added[1][1]);
    // Each result starts from a clean session, so one refusal's messages do not mark the next.
    expect(array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'session')))->toBe([['session', 42], ['session', 42], ['session', 42]]);
});

test('a malformed command adds nothing and a failed read fails the run', function (): void {
    $add = ['command' => 'add', 'actor' => 42, 'devices' => [7], 'poller_id' => 1, 'host_template' => 5, 'availability_method' => 3];
    foreach ([
        'not JSON' => new \JsonException('Syntax error'),
        'not an object' => 'add',
        'unknown command' => ['command' => 'delete', 'devices' => [7]],
        'no devices' => ['command' => 'suggest', 'devices' => []],
        'too many devices' => ['command' => 'suggest', 'devices' => range(1, 101)],
        'keyed devices' => ['command' => 'suggest', 'devices' => ['a' => 7]],
        'string device' => ['command' => 'suggest', 'devices' => ['7']],
        'suggest with settings' => ['command' => 'suggest', 'devices' => [7], 'poller_id' => 1],
        'no actor' => array_diff_key($add, ['actor' => true]),
        'actor zero' => ['actor' => 0] + $add,
        'negative template' => ['host_template' => -1] + $add,
        'extra field' => $add + ['notes' => 'x'],
    ] as $case => $command) {
        $this->command = $command;
        $worker = worker();
        expect($worker->run())->toBe(['status' => 'failed'], $case)
            ->and(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'add'))->toBe([], $case);
    }
    // As legacy did, a read that fails part way stops the run: results added before it stay added,
    // and the whole run reports failure, so the caller shows an uncertain outcome.
    $this->command = ['devices' => [7, 10, 8]] + $add;
    $worker = worker();
    expect($worker->run())->toBe(['status' => 'failed'])
        ->and(array_values(array_map(static fn(array $call): string => $call[1]['id'], array_filter($this->calls, static fn(array $call): bool => $call[0] === 'add'))))->toBe(['7']);
});

function worker(): LegacyDiscoveredDeviceAdd
{
    test()->calls = [];
    $record = function (string $call, mixed $arguments): void {
        test()->calls = [...test()->calls, [$call, $arguments]];
    };
    return new LegacyDiscoveredDeviceAdd(
        fn(): mixed => test()->command instanceof \Throwable ? throw test()->command : test()->command,
        static function () use ($record): void {
            $record('strict', null);
        },
        static function (array $ids) use ($record): array {
            $record('rows', $ids);
            return array_values(array_map(static fn(int $id): array => array_intersect_key(DEVICES[$id], ['sysName' => true, 'sysDescr' => true]), $ids));
        },
        function (string $descr, string $name) use ($record): mixed {
            $record('os', [$descr, $name]);
            return test()->matches[$descr] ?? false;
        },
        static function (int $actor) use ($record): void {
            $record('session', $actor);
        },
        // Result 10 cannot be read: KADUPUL_THROW_DATABASE_ERRORS makes that an exception.
        static fn(int $id): mixed => $id === 10 ? throw new \RuntimeException('database unavailable') : DEVICES[$id] ?? [],
        static fn(mixed $network): mixed => (string) $network === '2' ? ['ping_method' => '2', 'ping_port' => '23', 'ping_timeout' => '400', 'ping_retries' => '1'] : [],
        static function (array $device) use ($record): int {
            $record('add', $device);
            return $device['id'] === '7' ? 31 : 0;
        },
        'Added manually.',
    );
}
