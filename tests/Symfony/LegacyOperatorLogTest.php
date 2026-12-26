<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyOperatorLog;

use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/kadupul-oplog-' . bin2hex(random_bytes(8));
    mkdir($this->root . '/log', 0700, true);
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->db->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
});

afterEach(function (): void {
    (new Filesystem())->remove($this->root);
});

function log(?\Closure $syslog = null, string $os = 'Linux'): LegacyOperatorLog
{
    return new LegacyOperatorLog(test()->root, new Filesystem(), new MockClock('2026-03-04 05:06:07'), $os, $syslog);
}

function set(string $name, string $value): void
{
    test()->db->executeStatement('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
}

test('missing date rows write one line in the legacy format', function (): void {
    log()->record($this->db, 'SYSTEM', "ANALYSIS STATS: done.\n  Total 1");
    $line = file_get_contents($this->root . '/log/cacti.log');
    expect($line)->toBe("03/04/2026 05:06:07 - SYSTEM ANALYSIS STATS: done. Total 1\n");
});

test('control text is neutralized in the file and syslog', function (string $raw, string $visible, string $fileVisible): void {
    set('log_destination', '2');
    $sent = [];
    log(static function (int $facility, int $priority, string $line) use (&$sent): void {
        $sent[] = [$facility, $priority, $line];
    })->record($this->db, 'ENV' . $raw . 'END', 'ERROR: a' . $raw . 'b');

    expect(file_get_contents($this->root . '/log/cacti.log'))->toBe('03/04/2026 05:06:07 - ENV' . $visible . 'END ERROR: a' . $fileVisible . "b\n")
        ->and($sent)->toBe([[LOG_SYSLOG, LOG_CRIT, 'ENV' . $visible . 'END: ERROR: a' . $visible . 'b']]);
})->with('control text');

dataset('control text', function (): iterable {
    yield 'CR' => ["\r", ' ', ' '];
    yield 'LF' => ["\n", ' ', ' '];
    yield 'CRLF' => ["\r\n", '  ', ' '];
    foreach (["\x00", "\x07", "\x0b", "\x0c", "\x1b", "\x1f", "\x7f"] as $raw) {
        $visible = sprintf('\\x%02x', ord($raw));
        yield $visible => [$raw, $visible, $visible];
    }
    foreach ([0x80, 0x85, 0x9b, 0x9f, 0x61c, 0x200e, 0x200f, 0x2028, 0x2029, 0x202a, 0x202e, 0x2066, 0x2069] as $codepoint) {
        $visible = sprintf('\\u%04x', $codepoint);
        yield $visible => [mb_chr($codepoint, 'UTF-8'), $visible, $visible];
    }
    yield 'tab' => ["\t", "\t", "\t"];
    yield 'UTF-8 text' => ['東京🙂مرحبا', '東京🙂مرحبا', '東京🙂مرحبا'];
    yield 'invalid UTF-8' => ["\xff\xfe\xc2 \xe2\x80", "\xff\xfe\xc2 \xe2\x80", "\xff\xfe\xc2 \xe2\x80"];
});

test('shared rule loads before composer without autoloading', function (): void {
    $program = <<<'PHP'
spl_autoload_register(static function (string $class): void { throw new RuntimeException('Unexpected autoload: ' . $class); });
require 'lib/functions.php';
echo \Kadupul\Platform\Infrastructure\Legacy\LegacyLogText::neutralize("ENV\x1b\n");
PHP;
    $process = new Process([PHP_BINARY, '-n', '-r', $program], dirname(__DIR__, 2));
    $process->setTimeout(10);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getErrorOutput())->toBe('')
        ->and($process->getOutput())->toBe('ENV\\x1b ');
});

test('shared rule neutralizes controls when pcre fails', function (string $raw, string $visible, string $fileVisible): void {
    $program = 'if (preg_match("/./", "x") !== false) { exit(2); }'
        . 'require "src/Platform/Infrastructure/Legacy/LegacyLogText.php";'
        . 'echo \\Kadupul\\Platform\\Infrastructure\\Legacy\\LegacyLogText::neutralize('
        . var_export('ENV' . $raw . 'END', true) . ');';
    $process = new Process([PHP_BINARY, '-n', '-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=1', '-r', $program], dirname(__DIR__, 2));
    $process->setTimeout(10);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getErrorOutput())->toBe('')
        ->and($process->getOutput())->toBe('ENV' . $visible . 'END');
})->with('control text');

// Each expectation is what include/global.php:528 defined as
// CACTI_DATE_TIME_FORMAT for these rows in the behavior stack. It runs
// before global_settings.php, so a missing row reads as null, not as the
// declared default, and date_time_format() compares loosely.
test('date settings follow the legacy bootstrap', function (?string $format, ?string $separator, string $date): void {
    if ($format !== null) {
        set('default_date_format', $format);
    }
    if ($separator !== null) {
        set('default_datechar', $separator);
    }
    log()->record($this->db, 'SYSTEM', 'x');
    expect(file_get_contents($this->root . '/log/cacti.log'))->toBe($date . " 05:06:07 - SYSTEM x\n");
})->with('date settings');

dataset('date settings', function (): iterable {
    yield 'no rows' => [null, null, '03/04/2026'];
    yield 'declared defaults' => ['4', '0', '2026-03-04'];
    yield 'day first with dots' => ['2', '2', '04.03.2026'];
    yield 'unknown values' => ['abc', 'x', '2026/03/04'];
    yield 'empty values' => ['', '', '2026/03/04'];
    yield 'leading spaces' => [' 1', ' 1', 'Mar/04/2026'];
    yield 'numeric prefix and padded separator' => ['4abc', '01', '2026/03/04'];
    yield 'format row only' => ['5', null, '2026/Mar/04'];
    yield 'separator row only' => [null, '2', '03.04.2026'];
});

test('date format settings are honoured', function (): void {
    set('default_date_format', '0');
    set('default_datechar', '1');
    log()->record($this->db, 'SYSTEM', 'x');
    expect(file_get_contents($this->root . '/log/cacti.log'))->toBe("03/04/2026 05:06:07 - SYSTEM x\n");
});

test('verbosity none writes nothing', function (): void {
    set('log_verbosity', '1');
    expect(log()->record($this->db, 'SYSTEM', 'x'))->toBeTrue('a line the settings suppress is handled')
        ->and($this->root . '/log/cacti.log')->not->toBeFile();
});

test('blank and quieter lines are handled without writing', function (): void {
    expect(log()->record($this->db, 'SYSTEM', " \n "))->toBeTrue()
        ->and(log()->record($this->db, 'SYSTEM', 'DEBUG: x', 5))->toBeTrue('Low verbosity skips a debug line')
        ->and($this->root . '/log/cacti.log')->not->toBeFile();
});

test('an unreachable settings database still writes with the legacy defaults', function (): void {
    // read_config_option() returns the declared defaults when the database is
    // down, so cacti_log() still writes; a failed connection must not lose the line.
    $down = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'nobody', 'password' => 'not-a-real-secret', 'dbname' => 'cacti']);
    expect(log()->record($down, 'ALERTING', 'ERROR: Alert evaluation failed: ConnectionException'))->toBeTrue()
        ->and(file_get_contents($this->root . '/log/cacti.log'))->toBe("03/04/2026 05:06:07 - ALERTING ERROR: Alert evaluation failed: ConnectionException\n");
});

test('unwritable log file is ignored', function (): void {
    set('path_cactilog', $this->root . '/missing/dir/cacti.log');
    expect(log()->record($this->db, 'SYSTEM', 'x'))->toBeFalse('the caller is told the line was not kept')
        ->and($this->root . '/missing/dir/cacti.log')->not->toBeFile();
});

test('a failed write is ignored', function (): void {
    // A directory in place of the file makes the append itself fail, which
    // the missing-directory case above never reaches.
    set('path_cactilog', $this->root . '/log');
    expect(log()->record($this->db, 'SYSTEM', 'x'))->toBeFalse('the caller is told the line was not kept')
        ->and($this->root . '/log')->toBeDirectory();
});

test('syslog receives stats when enabled', function (): void {
    set('log_destination', '3');
    set('log_pstats', 'on');
    $sent = [];
    log(static function (int $facility, int $priority, string $line) use (&$sent): void {
        $sent[] = [$priority, $line];
    })->record($this->db, 'SYSTEM', 'ANALYSIS STATS: done');
    expect($sent)->toBe([[LOG_INFO, 'SYSTEM: ANALYSIS STATS: done']])
        ->and($this->root . '/log/cacti.log')->not->toBeFile();
});

/** @return list<array{int, string}> */
function syslogged(string $message): array
{
    $sent = [];
    log(static function (int $facility, int $priority, string $line) use (&$sent): void {
        $sent[] = [$priority, $line];
    })->record(test()->db, 'SYSTEM', $message);

    return $sent;
}

test('gates follow php truthiness', function (string $value): void {
    set('log_destination', '3');
    foreach (['log_perror', 'log_pwarn', 'log_pstats'] as $gate) {
        set($gate, $value);
    }
    expect(syslogged('ERROR: a'))->toBe([])
        ->and(syslogged('WARNING: a'))->toBe([])
        ->and(syslogged('STATS: a'))->toBe([]);
})->with('off gate values');

dataset('off gate values', function (): iterable {
    yield 'zero' => ['0'];
    yield 'empty' => [''];
});

test('absent error gate defaults to on', function (): void {
    // include/global_settings.php declares log_perror 'on' and the others ''.
    set('log_destination', '3');
    expect(syslogged('ERROR: a'))->toBe([[LOG_CRIT, 'SYSTEM: ERROR: a']])
        ->and(syslogged('WARNING: a'))->toBe([])
        ->and(syslogged('STATS: a'))->toBe([]);
});

test('an off gate on the highest precedence marker sends nothing', function (): void {
    set('log_destination', '3');
    set('log_perror', '');
    set('log_pstats', 'on');
    $sent = [];
    log(static function (int $facility, int $priority, string $line) use (&$sent): void {
        $sent[] = [$priority, $line];
    })->record($this->db, 'SYSTEM', 'ERROR: boom STATS: also');
    expect($sent)->toBe([]);
});

test('a lower precedence gate still fires when its own marker leads', function (): void {
    set('log_destination', '3');
    set('log_pwarn', 'on');
    $sent = [];
    log(static function (int $facility, int $priority, string $line) use (&$sent): void {
        $sent[] = [$priority, $line];
    })->record($this->db, 'SYSTEM', 'WARNING: x STATS: y');
    expect($sent)->toBe([[LOG_WARNING, 'SYSTEM: WARNING: x STATS: y']]);
});

test('syslog facility follows the server os', function (string $os, int $facility): void {
    set('log_destination', '3');
    $sent = [];
    log(static function (int $facility, int $priority, string $line) use (&$sent): void {
        $sent[] = [$facility, $priority, $line];
    }, $os)->record($this->db, 'SYSTEM', 'ERROR: a');
    expect($sent)->toBe([[$facility, LOG_CRIT, 'SYSTEM: ERROR: a']]);
})->with('facilities');

dataset('facilities', function (): iterable {
    yield 'windows' => ['WINNT', LOG_USER];
    yield 'linux' => ['Linux', LOG_SYSLOG];
    // global.php matches "WIN" case-sensitively, so Darwin is not Windows.
    yield 'darwin' => ['Darwin', LOG_SYSLOG];
});
