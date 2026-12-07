<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Automation\Infrastructure\Legacy\LegacyDiscoveredDeviceAdd;
use PHPUnit\Framework\TestCase;

/** What bin/legacy-discovered-device-add.php suggests and adds, with the legacy calls recorded. */
final class LegacyDiscoveredDeviceAddTest extends TestCase
{
    /** automation_devices rows as db_fetch_row_prepared() returns them. */
    private const array DEVICES = [
        7 => ['id' => '7', 'network_id' => '2', 'hostname' => 'edge', 'ip' => '10.0.0.7', 'sysName' => 'edge.example', 'sysDescr' => 'Cisco IOS'],
        8 => ['id' => '8', 'network_id' => '9', 'hostname' => ' ', 'ip' => '10.0.0.8', 'sysName' => '', 'sysDescr' => 'Linux'],
    ];

    /** @var list<array{string, mixed}> */
    private array $calls = [];
    private mixed $command = null;
    /** @var array<string, mixed> */
    private array $matches = [];

    public function testTheSuggestionIsTheTemplateEverySelectedResultMatches(): void
    {
        $this->command = ['command' => 'suggest', 'devices' => [7, 8]];
        $this->matches = ['Cisco IOS' => ['host_template' => '5', 'availability_method' => '3'], 'Linux' => ['host_template' => '5', 'availability_method' => '2']];
        self::assertSame(['status' => 'ok', 'host_template' => 5, 'availability_method' => 2], $this->worker()->run());
        self::assertSame([['strict', null], ['rows', [7, 8]], ['os', ['Cisco IOS', 'edge.example']], ['os', ['Linux', '']]], $this->calls);

        foreach ([
            'different templates' => ['Cisco IOS' => ['host_template' => '5', 'availability_method' => '3'], 'Linux' => ['host_template' => '6', 'availability_method' => '3']],
            'one unmatched' => ['Cisco IOS' => ['host_template' => '5', 'availability_method' => '3'], 'Linux' => false],
            'no template' => ['Cisco IOS' => ['host_template' => '0', 'availability_method' => '3']],
        ] as $case => $matches) {
            $this->matches = $matches;
            self::assertSame(['status' => 'ok', 'host_template' => 0, 'availability_method' => 0], $this->worker()->run(), $case);
        }
    }

    public function testAddingUsesTheChosenSettingsAndTheFindingNetworksPingOptions(): void
    {
        $this->command = ['command' => 'add', 'actor' => 42, 'devices' => [7, 8, 9], 'poller_id' => 2, 'host_template' => 5, 'availability_method' => 3];
        self::assertSame(['status' => 'ok', 'devices' => [
            7 => ['outcome' => 'added', 'description' => 'edge'],
            // A refused save, named by address when the result has no host name.
            8 => ['outcome' => 'failed', 'description' => '10.0.0.8'],
            9 => ['outcome' => 'missing', 'description' => ''],
        ]], $this->worker()->run());
        $added = array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'add'));
        self::assertSame(['poller_id' => 2, 'host_template' => 5, 'availability_method' => 3, 'notes' => 'Added manually.', 'snmp_sysName' => 'edge.example',
            'ping_method' => '2', 'ping_port' => '23', 'ping_timeout' => '400', 'ping_retries' => '1'], array_diff_key($added[0][1], self::DEVICES[7]));
        // Network 9 is gone, so the device keeps its own ping settings.
        self::assertArrayNotHasKey('ping_method', $added[1][1]);
        // Each result starts from a clean session, so one refusal's messages do not mark the next.
        self::assertSame([['session', 42], ['session', 42], ['session', 42]], array_values(array_filter($this->calls, static fn(array $call): bool => $call[0] === 'session')));
    }

    public function testAMalformedCommandAddsNothingAndAFailedReadFailsTheRun(): void
    {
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
            $worker = $this->worker();
            self::assertSame(['status' => 'failed'], $worker->run(), $case);
            self::assertSame([], array_filter($this->calls, static fn(array $call): bool => $call[0] === 'add'), $case);
        }
        // As legacy did, a read that fails part way stops the run: results added before it stay added,
        // and the whole run reports failure, so the caller shows an uncertain outcome.
        $this->command = ['devices' => [7, 10, 8]] + $add;
        $worker = $this->worker();
        self::assertSame(['status' => 'failed'], $worker->run());
        self::assertSame(['7'], array_values(array_map(static fn(array $call): string => $call[1]['id'], array_filter($this->calls, static fn(array $call): bool => $call[0] === 'add'))));
    }

    private function worker(): LegacyDiscoveredDeviceAdd
    {
        $this->calls = [];
        $record = function (string $call, mixed $arguments): void {
            $this->calls[] = [$call, $arguments];
        };
        return new LegacyDiscoveredDeviceAdd(
            fn(): mixed => $this->command instanceof \Throwable ? throw $this->command : $this->command,
            static function () use ($record): void {
                $record('strict', null);
            },
            static function (array $ids) use ($record): array {
                $record('rows', $ids);
                return array_values(array_map(static fn(int $id): array => array_intersect_key(self::DEVICES[$id], ['sysName' => true, 'sysDescr' => true]), $ids));
            },
            function (string $descr, string $name) use ($record): mixed {
                $record('os', [$descr, $name]);
                return $this->matches[$descr] ?? false;
            },
            static function (int $actor) use ($record): void {
                $record('session', $actor);
            },
            // Result 10 cannot be read: KADUPUL_THROW_DATABASE_ERRORS makes that an exception.
            static fn(int $id): mixed => $id === 10 ? throw new \RuntimeException('database unavailable') : self::DEVICES[$id] ?? [],
            static fn(mixed $network): mixed => (string) $network === '2' ? ['ping_method' => '2', 'ping_port' => '23', 'ping_timeout' => '400', 'ping_retries' => '1'] : [],
            static function (array $device) use ($record): int {
                $record('add', $device);
                return $device['id'] === '7' ? 31 : 0;
            },
            'Added manually.',
        );
    }
}
