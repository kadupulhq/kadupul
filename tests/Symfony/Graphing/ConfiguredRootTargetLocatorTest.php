<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Graphing\ConfiguredRootTargetLocator;

use Kadupul\Graphing\Application\Port\StorageRejected;
use Kadupul\Graphing\Infrastructure\Rrd\ConfiguredRootTargetLocator;
use Kadupul\Graphing\Infrastructure\Rrd\InvalidRrdConfiguration;
use Kadupul\Monitoring\Contract\StorageReference;
use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Tests\Graphing\TemporaryRrdRoot;

beforeEach(function (): void {
    $this->root = TemporaryRrdRoot::create();
    $this->outside = TemporaryRrdRoot::create();
});

afterEach(function (): void {
    $this->root->remove();
    $this->outside->remove();
});

test('a reference maps to the real path of its file inside the root', function (): void {
    $file = $this->root->write('42/traffic_7.rrd', 'rrd');

    $target = locator([7 => '42/traffic_7.rrd'])->locate(new StorageReference('local-data:7'));

    expect($target->path)->toBe($file);
});

test('a symlink that stays inside the root is followed', function (): void {
    $file = $this->root->write('real/traffic_7.rrd', 'rrd');
    $this->root->symlink($file, 'alias_7.rrd');

    expect(locator([7 => 'alias_7.rrd'])->locate(new StorageReference('local-data:7'))->path)->toBe($file);
});

dataset('references', function (): iterable {
    yield 'unknown id' => ['local-data:8'];
    yield 'other scheme' => ['graph:7'];
    yield 'non-numeric id' => ['local-data:abc'];
    yield 'zero id' => ['local-data:0'];
});

test('a reference without a configured file is target missing', function (string $reference): void {
    $this->root->write('traffic_7.rrd', 'rrd');

    assertRefused(RejectionReason::TargetMissing, [7 => 'traffic_7.rrd'], $reference);
})->with('references');

test('a configured but absent file is target missing', function (): void {
    assertRefused(RejectionReason::TargetMissing, [7 => 'gone_7.rrd']);
});

dataset('unsafe paths', function (): iterable {
    yield 'traversal' => ['../escape.rrd'];
    yield 'nested traversal' => ['42/../../escape.rrd'];
    yield 'absolute' => ['/etc/escape.rrd'];
    yield 'not rrd' => ['traffic_7.txt'];
    yield 'NUL' => ["traffic_7.rrd\0.rrd"];
    yield 'backslash' => ['42\\traffic_7.rrd'];
    yield 'empty segment' => ['42//traffic_7.rrd'];
    yield 'dot segment' => ['./traffic_7.rrd'];
    yield 'empty' => [''];
});

test('a configured path that is not a plain relative rrd path is refused', function (string $relative): void {
    $this->root->write('traffic_7.rrd', 'rrd');
    $this->root->write('traffic_7.txt', 'rrd');

    assertRefused(RejectionReason::StorageFailure, [7 => $relative]);
})->with('unsafe paths');

test('a symlinked file escaping the root is refused', function (): void {
    $this->root->symlink($this->outside->write('secret.rrd', 'rrd'), 'traffic_7.rrd');

    assertRefused(RejectionReason::StorageFailure, [7 => 'traffic_7.rrd']);
});

test('a symlinked directory escaping the root is refused', function (): void {
    $this->outside->write('data/traffic_7.rrd', 'rrd');
    $this->root->symlink($this->outside->path . '/data', 'devices');

    assertRefused(RejectionReason::StorageFailure, [7 => 'devices/traffic_7.rrd']);
});

test('a symlink inside the root to a non rrd file is refused', function (): void {
    $this->root->symlink($this->root->write('notes.txt', 'text'), 'traffic_7.rrd');

    assertRefused(RejectionReason::StorageFailure, [7 => 'traffic_7.rrd']);
});

test('a directory named like an rrd file is refused', function (): void {
    $this->root->directory('traffic_7.rrd');

    assertRefused(RejectionReason::StorageFailure, [7 => 'traffic_7.rrd']);
});

test('a dangling symlink is target missing', function (): void {
    $this->root->symlink($this->outside->path . '/never.rrd', 'traffic_7.rrd');

    assertRefused(RejectionReason::TargetMissing, [7 => 'traffic_7.rrd']);
});

dataset('bad roots', function (): iterable {
    yield 'relative' => ['rra'];
    yield 'empty' => [''];
    yield 'filesystem root' => ['/'];
    yield 'NUL' => ["/tmp\0"];
});

test('the root must be an absolute directory other than the filesystem root', function (string $root): void {
    $this->expectException(InvalidRrdConfiguration::class);

    new ConfiguredRootTargetLocator($root, []);
})->with('bad roots');

test('a missing root or a file as root is refused at construction', function (): void {
    $file = $this->root->write('plain.rrd', 'rrd');
    foreach ([$this->root->path . '/absent', $file] as $root) {
        expect(fn() => new ConfiguredRootTargetLocator($root, []))->toThrow(function (InvalidRrdConfiguration $e): void {
            expect($e->getMessage())->toContain('existing directory');
        }, message: 'A root that is not an existing directory was accepted.');
    }
});

/** @param array<int, string> $paths */
function locator(array $paths): ConfiguredRootTargetLocator
{
    return new ConfiguredRootTargetLocator(test()->root->path, $paths);
}

/** @param array<int, string> $paths */
function assertRefused(RejectionReason $reason, array $paths, string $reference = 'local-data:7'): void
{
    expect(fn() => locator($paths)->locate(new StorageReference($reference)))->toThrow(function (StorageRejected $e) use (&$reason): void {
        expect($e->reason)->toBe($reason, $e->getMessage())
            ->and($e->getMessage())->not->toContain('/');
    }, message: 'The reference was located.');
}
