<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyDiscoveryStart;

use Kadupul\Automation\Infrastructure\Legacy\LegacyDiscoveryStart;

// The checks and starts bin/legacy-network-discover.php makes, with the legacy calls recorded.

/** Network rows as db_fetch_row_prepared() returns them: strings, or an empty array when absent. */
const NETWORKS = [
    3 => ['enabled' => 'on', 'poller_id' => '1'],
    4 => ['enabled' => '', 'poller_id' => '1'],
    5 => ['enabled' => 'on', 'poller_id' => '1'],
    6 => ['enabled' => 'on', 'poller_id' => '2'],
    7 => ['enabled' => 'on', 'poller_id' => '3'],
];

beforeEach(function (): void {
    $this->calls = [];
    $this->command = null;
});

test('each network gets the legacy check and start', function (): void {
    $this->command = ['actor' => 42, 'networks' => [3, 4, 5, 6, 7, 9], 'debug' => false];
    expect(start()->run())->toBe(['status' => 'ok', 'networks' => [3 => 'started', 4 => 'disabled', 5 => 'running', 6 => 'started', 7 => 'unreachable', 9 => 'missing']])
        ->and($this->calls)->toBe([
            ['begin', 42],
            ['background', ['/usr/bin/php', ['-q', '/var/www/html/poller_automation.php', '--network=3', '--force']]],
            // The other collectors' Remote Agent starts their discoveries; only a failed request is unreachable.
            ['remote', [2, '/cacti/remote_agent.php?action=discover&network=6']],
            ['remote', [3, '/cacti/remote_agent.php?action=discover&network=7']],
            ['pause', null],
        ]);
});

test('debug mode reaches the local and remote discovery', function (): void {
    $this->command = ['actor' => 42, 'networks' => [3, 6], 'debug' => true];
    expect(start()->run())->toBe(['status' => 'ok', 'networks' => [3 => 'started', 6 => 'started']])
        ->and($this->calls[1][1][1])->toBe(['-q', '/var/www/html/poller_automation.php', '--network=3', '--force', '--debug'])
        ->and($this->calls[2][1])->toBe([2, '/cacti/remote_agent.php?action=discover&network=6&debug=true']);
});

test('nothing started means no wait', function (): void {
    $this->command = ['actor' => 42, 'networks' => [4, 5, 7, 9], 'debug' => false];
    expect(start()->run())->toBe(['status' => 'ok', 'networks' => [4 => 'disabled', 5 => 'running', 7 => 'unreachable', 9 => 'missing']])
        ->and($this->calls)->not->toContain(['pause', null]);
});

test('a malformed command starts nothing', function (): void {
    foreach ([
        'not JSON' => new \JsonException('Syntax error'),
        'not an object' => 'networks',
        'extra field' => ['actor' => 42, 'networks' => [3], 'debug' => false, 'poller' => 1],
        'no actor' => ['networks' => [3], 'debug' => false],
        'actor zero' => ['actor' => 0, 'networks' => [3], 'debug' => false],
        'string debug' => ['actor' => 42, 'networks' => [3], 'debug' => 'on'],
        'no networks' => ['actor' => 42, 'networks' => [], 'debug' => false],
        'too many networks' => ['actor' => 42, 'networks' => range(1, 101), 'debug' => false],
        'keyed networks' => ['actor' => 42, 'networks' => ['a' => 3], 'debug' => false],
        'string network' => ['actor' => 42, 'networks' => ['3'], 'debug' => false],
        'network out of range' => ['actor' => 42, 'networks' => [4294967296], 'debug' => false],
    ] as $case => $command) {
        $this->calls = [];
        $this->command = $command;
        expect(start()->run())->toBe(['status' => 'failed'], $case)
            ->and($this->calls)->toBe([], $case);
    }
    expect(LegacyDiscoveryStart::command(['actor' => 42, 'networks' => [1, 100], 'debug' => true]))->toBe([42, [1, 100], true]);
});

test('a failed read is not reported as a missing or idle network', function (): void {
    $this->command = ['actor' => 42, 'networks' => [3, 8], 'debug' => false];
    // KADUPUL_THROW_DATABASE_ERRORS turns the failed read into an exception.
    expect(start()->run())->toBe(['status' => 'failed'])
        ->and($this->calls)->not->toContain(['pause', null]);
});

function start(): LegacyDiscoveryStart
{
    $record = function (string $call, mixed $arguments): void {
        test()->calls = [...test()->calls, [$call, $arguments]];
    };
    return new LegacyDiscoveryStart(
        1,
        '/cacti/',
        fn(): mixed => test()->command instanceof \Throwable ? throw test()->command : test()->command,
        static function (int $actor) use ($record): void {
            $record('begin', $actor);
        },
        static fn(int $id): mixed => $id === 8 ? throw new \RuntimeException('database unavailable') : NETWORKS[$id] ?? [],
        static fn(int $id): mixed => $id === 5 ? '2' : '0',
        static fn(string $name): mixed => ['path_webroot' => '/var/www/html', 'path_php_binary' => '/usr/bin/php'][$name],
        static function (string $binary, array $argv) use ($record): void {
            $record('background', [$binary, $argv]);
        },
        static function (int $poller, string $url) use ($record): string|false {
            $record('remote', [$poller, $url]);
            return $poller === 3 ? false : '';
        },
        static function () use ($record): void {
            $record('pause', null);
        },
    );
}
