<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Graphing\GraphZoomTest;

use Kadupul\Graphing\Domain\GraphZoom;

test('a stored archive replaces its advertised timespan with its actual capacity', function (string $requested, int $expected): void {
    $row = GraphZoom::resolve(
        [['id' => 3], ['id' => 7]],
        $requested,
        static fn(int $id): array => ['id' => $id, 'steps' => '2', 'step' => '300', 'rows' => '100', 'timespan' => 1],
        static fn() => throw new \LogicException('A stored archive was rejected.'),
    );

    expect($row['id'])->toBe($expected)->and($row['timespan'])->toBe(60000);
})->with(['all archives' => ['all', 3], 'explicit archive' => ['7', 7]]);

test('a missing or incomplete archive reports the problem exactly once', function (mixed $stored): void {
    $reports = 0;
    $result = GraphZoom::resolve(
        [['id' => 3]],
        null,
        static fn(): mixed => $stored,
        static function () use (&$reports): void {
            ++$reports;
        },
    );

    expect($reports)->toBe(1)->and($result)->toBe([]);
})->with([
    'deleted' => [false],
    'empty' => [[]],
    'missing row count' => [['step' => 300, 'steps' => 1]],
    'bad step' => [['steps' => 1, 'step' => 'invalid', 'rows' => 10]],
    'bad multiplier' => [['steps' => 'invalid', 'step' => 300, 'rows' => 10]],
    'missing step' => [['steps' => 1, 'rows' => 1]],
    'bad row count' => [['steps' => 1, 'step' => 300, 'rows' => 'unknown']],
]);

test('no archive skips the database lookup', function (): void {
    $result = GraphZoom::resolve(
        [],
        'all',
        static fn() => throw new \LogicException('No identifier is available.'),
        static function (): void {},
    );

    expect($result)->toBe([]);
});

test('zoom uses the last complete interval and stored range', function (?int $start, ?int $end, array $expected): void {
    expect(GraphZoom::window(10000, 300, 3600, 7200, $start, $end))->toBe($expected);
})->with([
    'no requested range' => [null, null, [6400, 9700]],
    'past interval' => [5100, 9400, [5100, 9400]],
    'future end' => [8300, 12000, [8300, 9700]],
    'maximum range' => [2400, 9600, [2400, 9600]],
    'beyond maximum' => [2399, 9600, [2800, 9600]],
    'zoom out from one instant' => [9100, 9100, [9099, 9100]],
]);
