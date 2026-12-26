<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\DataInputHandoff;

use Kadupul\DataInput\Infrastructure\Legacy\DataInputHandoff;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/data-input-handoff-' . bin2hex(random_bytes(8));
    mkdir($this->directory . '/bin', 0700, true);
    mkdir($this->directory . '/cli', 0700);
    file_put_contents($this->directory . '/bin/legacy-data-input-handoff.php', <<<'PROGRAM'
<?php
$command = json_decode(stream_get_contents(STDIN), true);
$mode = file_get_contents('mode');
file_put_contents('started-' . $command['id'], 'started');
if ($mode === 'slow') { usleep(800000); file_put_contents('late-' . $command['id'], 'late'); }
$response = ['actor' => $command['actor'], 'id' => $command['id'], 'nonce' => $command['nonce'], 'phase' => 'propagate', 'status' => 'ok'];
if (in_array($mode, ['actor', 'id', 'nonce', 'phase'], true)) $response[$mode] = 'foreign';
if ($mode === 'partial') $response['status'] = 'partial';
if ($mode === 'missing') { echo 'UNVERIFIED'; exit; }
if ($mode === 'malformed') { echo 'KADUPUL_DATA_INPUT_HANDOFF_RESULT={broken}', PHP_EOL; exit; }
echo 'KADUPUL_DATA_INPUT_HANDOFF_RESULT=', json_encode($response), PHP_EOL;
PROGRAM);
    file_put_contents($this->directory . '/cli/input_whitelist.php', <<<'PROGRAM'
<?php
file_put_contents('whitelist-arguments', json_encode(array_slice($argv, 1)));
if (file_get_contents('mode') === 'slow') { usleep(800000); file_put_contents('whitelist-late', 'late'); }
PROGRAM);
});

afterEach(function (): void {
    foreach (glob($this->directory . '/*/*') as $file) {
        unlink($file);
    }
    foreach (glob($this->directory . '/*') as $file) {
        is_dir($file) ? rmdir($file) : unlink($file);
    }
    rmdir($this->directory);
});

test('collector confirmation must match its actor target nonce and phase', function (string $mode, bool $expected): void {
    file_put_contents($this->directory . '/mode', $mode);
    $handoff = new DataInputHandoff(PHP_BINARY, $this->directory, 9, hrtime(true) / 1e9 + 2);
    expect($handoff->propagate(3))->toBe($expected);
})->with('responses');

dataset('responses', function (): iterable {
    yield ['ok', true];
    foreach (['actor', 'id', 'nonce', 'phase', 'partial', 'missing', 'malformed'] as $mode) {
        yield [$mode, false];
    }
});

test('whitelist uses only update and the target without push', function (): void {
    file_put_contents($this->directory . '/mode', 'ok');
    $handoff = new DataInputHandoff(PHP_BINARY, $this->directory, 9, hrtime(true) / 1e9 + 2);
    expect($handoff->whitelist(3))->toBeTrue()
        ->and(json_decode(file_get_contents($this->directory . '/whitelist-arguments'), true))->toBe(['--update', '--id=3']);
});

test('configured whitelist binary receives argv without changing collector runtime', function (string $name): void {
    file_put_contents($this->directory . '/mode', 'ok');
    $wrapper = $this->directory . '/' . $name;
    file_put_contents($wrapper, "#!/bin/sh\nprintf '%s\\n' \"\$@\" >> configured-arguments\nexec " . escapeshellarg(PHP_BINARY) . " \"\$@\"\n");
    chmod($wrapper, 0700);
    $handoff = new DataInputHandoff(PHP_BINARY, $this->directory, 9, hrtime(true) / 1e9 + 2, whitelistBinary: $wrapper);

    expect($handoff->whitelist(3))->toBeTrue()
        ->and($handoff->propagate(3))->toBeTrue()
        ->and(file($this->directory . '/configured-arguments', FILE_IGNORE_NEW_LINES))->toBe([$this->directory . '/cli/input_whitelist.php', '--update', '--id=3'])
        ->and(json_decode(file_get_contents($this->directory . '/whitelist-arguments'), true))->toBe(['--update', '--id=3']);
})->with('configured binary names');

dataset('configured binary names', function (): iterable {
    yield 'interior space' => ['configured php'];
    yield 'pathname ending with a space' => [' configured php '];
});

test('empty configured whitelist binary falls back to the worker runtime', function (string $binary): void {
    file_put_contents($this->directory . '/mode', 'ok');
    $handoff = new DataInputHandoff(PHP_BINARY, $this->directory, 9, hrtime(true) / 1e9 + 2, whitelistBinary: $binary);
    expect($handoff->whitelist(3))->toBeTrue()
        ->and(json_decode(file_get_contents($this->directory . '/whitelist-arguments'), true))->toBe(['--update', '--id=3']);
})->with('empty configured binaries');

dataset('empty configured binaries', function (): iterable {
    yield 'empty setting' => [''];
    yield 'blank setting' => ['   '];
});

test('unavailable configured whitelist binary fails without changing collector runtime', function (): void {
    file_put_contents($this->directory . '/mode', 'ok');
    $handoff = new DataInputHandoff(PHP_BINARY, $this->directory, 9, hrtime(true) / 1e9 + 2, whitelistBinary: $this->directory . '/missing php');

    expect($handoff->whitelist(3))->toBeFalse()
        ->and($this->directory . '/whitelist-arguments')->not->toBeFile()
        ->and($handoff->propagate(3))->toBeTrue();
});

test('timed out leaf cannot write after its phase returns', function (string $phase, string $artifact): void {
    file_put_contents($this->directory . '/mode', 'slow');
    $handoff = new DataInputHandoff(PHP_BINARY, $this->directory, 9, hrtime(true) / 1e9 + 2, 0.1);
    $start = hrtime(true);
    expect($handoff->$phase(3))->toBeFalse()
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(0.6);
    usleep(850000);
    expect($this->directory . '/' . $artifact)->not->toBeFile();
})->with('slow phases');

dataset('slow phases', function (): iterable {
    yield ['whitelist', 'whitelist-late'];
    yield ['propagate', 'late-3'];
});

test('bulk targets share the deadline and exhaustion never spawns the next child', function (): void {
    file_put_contents($this->directory . '/mode', 'slow');
    $handoff = new DataInputHandoff(PHP_BINARY, $this->directory, 9, hrtime(true) / 1e9 + 0.5);
    expect($handoff->propagate(3))->toBeFalse()
        ->and($this->directory . '/started-3')->toBeFile()
        ->and($handoff->propagate(5))->toBeFalse()
        ->and($this->directory . '/started-5')->not->toBeFile();
    usleep(850000);
    expect($this->directory . '/late-3')->not->toBeFile()
        ->and($this->directory . '/late-5')->not->toBeFile();
});

test('an already exhausted deadline does not spawn either phase', function (): void {
    file_put_contents($this->directory . '/mode', 'ok');
    $handoff = new DataInputHandoff(PHP_BINARY, $this->directory, 9, hrtime(true) / 1e9 - 1);
    expect($handoff->whitelist(3))->toBeFalse()
        ->and($handoff->propagate(3))->toBeFalse()
        ->and($this->directory . '/started-3')->not->toBeFile()
        ->and($this->directory . '/whitelist-arguments')->not->toBeFile();
});
