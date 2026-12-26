<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RrdFileInventory;

use Doctrine\DBAL\Connection;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Kadupul\Platform\Domain\RrdCleaner\RrdFileRecord;
use Kadupul\Platform\Infrastructure\Legacy\LegacyRrdFileInventory;
use Kadupul\Platform\Infrastructure\Legacy\WebLegacyWorkerProcess;

// The RRD Cleaner's scan reads names, sizes and times from a temporary RRA tree; no real RRD file is touched.

beforeEach(function (): void {
    $this->root = '';
    $this->root = sys_get_temp_dir() . '/kadupul-rrd-inventory-' . bin2hex(random_bytes(6));
    expect(mkdir($this->root . '/rra/archive', 0700, true))->toBeTrue()
        ->and(mkdir($this->root . '/rra/host/7', 0700, true))->toBeTrue()
        ->and(mkdir($this->root . '/outside', 0700))->toBeTrue();
    foreach (['rra/a.rrd' => 'abc', 'rra/host/7/b.rrd' => 'abcdef', 'rra/archive/old.rrd' => 'x', 'rra/notes.txt' => 'x', 'outside/escape.rrd' => 'x',
        'rra/' . str_repeat('l', 126) . '.rrd' => 'x'] as $path => $bytes) {
        expect(file_put_contents($this->root . '/' . $path, $bytes))->not->toBeFalse();
    }
    touch($this->root . '/rra/a.rrd', 1700000000);
    expect(symlink($this->root . '/outside', $this->root . '/rra/linked'))->toBeTrue()
        ->and(symlink($this->root . '/outside/escape.rrd', $this->root . '/rra/file-link.rrd'))->toBeTrue();
});

afterEach(function (): void {
    if ($this->root === '' || !is_dir($this->root)) {
        return;
    }
    chmod($this->root . '/rra/host', 0700);
    $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        // Links are removed as entries; their targets are fixtures under the same root.
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($this->root);
});

test('local scan lists contained rrd files only', function (): void {
    $files = byName(LegacyRrdFileInventory::localFiles($this->root . '/rra', $this->root . '/rra/archive'));
    // Directory links are not followed; a link to a file is listed under its own name, as get_files() did.
    expect(array_keys($files))->toBe(['a.rrd', 'file-link.rrd', 'host/7/b.rrd'])
        ->and([$files['a.rrd']->bytes, $files['a.rrd']->modified])->toBe([3, 1700000000])
        ->and($files['host/7/b.rrd']->bytes)->toBe(6);
    // An archive outside the RRA directory does not hide a same-named folder inside it.
    \PHPUnit\Framework\Assert::assertArrayHasKey('archive/old.rrd', byName(LegacyRrdFileInventory::localFiles($this->root . '/rra', '/var/archive')));
});

test('unreadable directory stops the scan', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('root can read any directory.');
    }
    chmod($this->root . '/rra/host', 0000);
    $this->expectExceptionMessage('The RRA directory could not be read completely.');
    iterator_to_array(LegacyRrdFileInventory::localFiles($this->root . '/rra', ''), false);
});

test('missing directory stops the scan', function (): void {
    $this->expectException(\RuntimeException::class);
    iterator_to_array(LegacyRrdFileInventory::localFiles($this->root . '/missing', ''), false);
});

test('proxy listing is parsed strictly', function (): void {
    $listing = implode("\r\n", ['/srv/rra/a.rrd,10,1700000000', '/srv/rra/host/b.rrd,0,0', 'broken line', '/srv/rra/c.rrd,-1,5', '/srv/rra/d.rrd,1,2,3',
        '/srv/rra/' . str_repeat('x', 129) . ',1,1', '/srv/rra/,1,1', '']);
    $files = LegacyRrdFileInventory::proxyFiles($listing, '/srv/rra/');
    expect(array_map(static fn(RrdFileRecord $file): array => [$file->name, $file->bytes, $file->modified], $files))->toBe([['a.rrd', 10, 1700000000], ['host/b.rrd', 0, 0]]);
});

test('web worker runs under the configured interpreter', function (): void {
    expect(mkdir($this->root . '/bin'))->toBeTrue()
        ->and(file_put_contents(
            $this->root . '/bin/legacy-probe.php',
            "<?php echo 'noise', PHP_EOL, 'PROBE=', json_encode(['status' => 'ok', 'sapi' => PHP_SAPI, 'input' => stream_get_contents(STDIN)]), PHP_EOL;"
        ))->not->toBeFalse();
    $database = $this->createMock(Connection::class);
    $database->method('fetchOne')->willReturn(' ' . PHP_BINARY . ' ');
    $run = (new WebLegacyWorkerProcess($database, $this->root))->run('legacy-probe.php', 'PROBE', ['graph' => 5], 30.0);
    expect($run['ok'])->toBeTrue()
        ->and($run['result'])->toBe(['status' => 'ok', 'sapi' => 'cli', 'input' => '{"graph":5}'])
        ->and($run['output'])->toBe('noise' . PHP_EOL);
});

test('web worker refuses a missing interpreter', function (): void {
    $database = $this->createMock(Connection::class);
    $database->method('fetchOne')->willReturn($this->root . '/missing-php');
    // Distinct from an unknown outcome: nothing ran.
    $this->expectException(\Kadupul\Platform\Contract\LegacyWorkerNotStarted::class);
    (new WebLegacyWorkerProcess($database, $this->root))->run('legacy-probe.php', 'PROBE', [], 30.0);
});

test('web worker falls back to the cli beside this php', function (): void {
    if (!is_executable(PHP_BINDIR . '/php')) {
        $this->markTestSkipped('No php binary in PHP_BINDIR.');
    }
    expect(mkdir($this->root . '/bin'))->toBeTrue()
        ->and(file_put_contents($this->root . '/bin/legacy-probe.php', "<?php echo 'PROBE={\"status\":\"ok\"}', PHP_EOL;"))->not->toBeFalse();
    $database = $this->createMock(Connection::class);
    $database->method('fetchOne')->willReturn(false);
    expect((new WebLegacyWorkerProcess($database, $this->root))->run('legacy-probe.php', 'PROBE', [], 30.0)['ok'])->toBeTrue();
});

test('storage setting selects the proxy worker', function (): void {
    $database = $this->createMock(Connection::class);
    $database->method('fetchOne')->willReturnCallback(static fn(string $sql, array $parameters): string => $parameters[0] === 'storage_location' ? '1' : '');
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->once())->method('run')->with('legacy-rrd-file-list.php', LegacyRrdFileInventory::MARKER, [], 300.0)
        ->willReturn(['output' => '', 'errors' => '', 'ok' => true, 'result' => ['status' => 'ok', 'listing' => $this->root . "/rra/x.rrd,1,2\r\n"]]);
    $files = (new LegacyRrdFileInventory($database, $worker, $this->root))->files();
    expect(array_keys(byName($files)))->toBe(['x.rrd']);
});

test('proxy failure never falls back to a local listing', function (): void {
    $database = $this->createMock(Connection::class);
    $database->method('fetchOne')->willReturn('1');
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturnOnConsecutiveCalls(
        ['output' => '', 'errors' => '', 'ok' => false, 'result' => ['status' => 'failed']],
        ['output' => '', 'errors' => '', 'ok' => true, 'result' => ['status' => 'local']],
    );
    $inventory = new LegacyRrdFileInventory($database, $worker, $this->root);
    expect(fn() => $inventory->files())->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('The RRDtool proxy file listing is unavailable.');
    }, message: 'A failed proxy listing must not be replaced by a local one.');
    // config.php forcing local storage is the one case that reads the local directory.
    \PHPUnit\Framework\Assert::assertArrayHasKey('a.rrd', byName($inventory->files()));
});

/**
 * @param iterable<RrdFileRecord> $files
 * @return array<string, RrdFileRecord>
 */
function byName(iterable $files): array
{
    $named = [];
    foreach ($files as $file) {
        $named[$file->name] = $file;
    }
    ksort($named);
    return $named;
}
