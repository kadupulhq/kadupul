<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Graphing\RrdtoolProcess;

use Kadupul\Graphing\Application\Port\StorageRejected;
use Kadupul\Graphing\Infrastructure\Rrd\InvalidRrdConfiguration;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolProcess;
use Kadupul\Graphing\Infrastructure\Rrd\UnrepresentableArgument;
use Kadupul\Platform\Application\Locale\KnownLocales;
use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Tests\Graphing\TemporaryRrdRoot;

// Runs stand-in executables written to a temporary directory, so argument
// passing, exit status, output draining and the timeout are observed
// directly rather than through rrdtool's own behaviour.

beforeEach(function (): void {
    $this->root = TemporaryRrdRoot::create();
});

afterEach(function (): void {
    $this->root->remove();
});

test('arguments reach the program verbatim without a shell', function (): void {
    $marker = $this->root->path . '/pwned';
    $process = new RrdtoolProcess(script('args', "printf '%s\\n' \"\$@\"\n"));

    $result = $process->run(['info', '$(touch ' . $marker . ')', '; touch ' . $marker, 'a b']);

    expect($result->exitCode)->toBe(0)
        ->and($result->stdout)->toBe("info\n\$(touch {$marker})\n; touch {$marker}\na b\n")
        ->and($marker)->not->toBeFile();
});

test('shell syntax quotes and leading dashes reach the program as separate arguments', function (): void {
    $marker = $this->root->path . '/pwned';
    $arguments = ['--daemon', '-', "it's \"quoted\"", 'a;touch ' . $marker, '$(touch ' . $marker . ')', '`touch ' . $marker . '`', '$HOME', '*', '', "two\nlines", 'a|b&c>d'];
    $process = new RrdtoolProcess(script('args', "for a in \"\$@\"; do printf '[%s]' \"\$a\"; done\n"));

    $result = $process->run($arguments);

    expect($result->exitCode)->toBe(0)
        ->and($result->stdout)->toBe(implode('', array_map(static fn(string $a): string => '[' . $a . ']', $arguments)))
        ->and($marker)->not->toBeFile();
});

test('the program sees only the fixed environment', function (): void {
    putenv('KADUPUL_RRDTOOL_PROCESS_CANARY=inherited');
    $_ENV['KADUPUL_RRDTOOL_PROCESS_CANARY'] = 'inherited';
    try {
        $result = (new RrdtoolProcess(script('env', "printf '%s|%s|%s|%s' \"\$PATH\" \"\$LC_ALL\" \"\$TZ\" \"\${KADUPUL_RRDTOOL_PROCESS_CANARY-unset}\"\n")))->run([]);
    } finally {
        putenv('KADUPUL_RRDTOOL_PROCESS_CANARY');
        unset($_ENV['KADUPUL_RRDTOOL_PROCESS_CANARY']);
    }

    expect($result->stdout)->toBe('/usr/bin:/bin|C|UTC|unset');
});

test('time locale sets lc time pins lc numeric to c and clears lc all', function (): void {
    $saved = [
        'LC_ALL' => getenv('LC_ALL'),
        'LC_NUMERIC' => getenv('LC_NUMERIC'),
        'LC_TIME' => getenv('LC_TIME'),
        'LANG' => getenv('LANG'),
    ];
    putenv('LC_ALL=fr_FR.UTF-8');
    putenv('LC_NUMERIC=de_DE.UTF-8');
    putenv('LC_TIME=C');
    putenv('LANG=fr_FR.UTF-8');
    putenv('KADUPUL_RRDTOOL_PROCESS_CANARY=inherited');
    $_ENV['LC_ALL'] = 'fr_FR.UTF-8';
    $_ENV['LC_NUMERIC'] = 'de_DE.UTF-8';
    $_ENV['KADUPUL_RRDTOOL_PROCESS_CANARY'] = 'inherited';

    $probe = script(
        'locale-env',
        "printf '%s|%s|%s|%s|%s|%s|%s' \"\$PATH\" \"\${LC_ALL-unset}\" \"\$LC_NUMERIC\" \"\$LC_TIME\" \"\$LANG\" \"\$TZ\" \"\${KADUPUL_RRDTOOL_PROCESS_CANARY-unset}\"\n",
    );
    $known = array_keys(KnownLocales::ALL);

    try {
        $process = new RrdtoolProcess($probe);
        foreach (['en-US' => 'en_US.UTF-8', 'de-DE' => 'de_DE.UTF-8', 'ja-JP' => 'ja_JP.UTF-8', 'ar-MA' => 'ar_MA.UTF-8', 'fr-CA' => 'fr_CA.UTF-8', 'zh-CN' => 'zh_CN.UTF-8'] as $locale => $expected) {
            $result = $process->run([], $locale, $known);
            expect($result->stdout)->toBe('/usr/bin:/bin|unset|C|' . $expected . '|' . $expected . '|UTC|unset', $locale);
        }

        foreach (["de-DE\nLC_NUMERIC=de_DE", '../../etc/passwd', 'xx-ZZ', ''] as $invalid) {
            $result = $process->run([], $invalid, $known);
            expect($result->stdout)->toBe('/usr/bin:/bin|unset|C|C|C|UTC|unset', (string) json_encode($invalid));
        }
    } finally {
        foreach ($saved as $name => $value) {
            if ($value === false) {
                putenv($name);
                unset($_ENV[$name]);
            } else {
                putenv($name . '=' . $value);
                $_ENV[$name] = $value;
            }
        }
        putenv('KADUPUL_RRDTOOL_PROCESS_CANARY');
        unset($_ENV['KADUPUL_RRDTOOL_PROCESS_CANARY']);
    }
});

test('standard input is closed so a program reading it does not wait', function (): void {
    $result = (new RrdtoolProcess(script('reader', "exec /bin/cat\n"), 5.0))->run(['-']);

    expect($result->exitCode)->toBe(0)
        ->and($result->stdout)->toBe('');
});

test('each stream is capped at one mebibyte', function (): void {
    $script = "/usr/bin/head -c 1572864 /dev/zero\n/usr/bin/head -c 1572864 /dev/zero >&2\n";

    $result = (new RrdtoolProcess(script('flood', $script), 20.0))->run(['info']);

    expect($result->exitCode)->toBe(0)
        ->and(strlen($result->stdout))->toBe(1048576)
        ->and(strlen($result->stderr))->toBe(1048576);
});

test('a program killed by a signal reports the shell exit convention', function (): void {
    $result = (new RrdtoolProcess(script('crash', "kill -KILL \$\$\n")))->run(['update']);

    expect($result->exitCode)->toBe(137);
});

test('a binary removed after configuration is a storage failure not a shell error', function (): void {
    $binary = script('gone', "exit 0\n");
    $process = new RrdtoolProcess($binary);
    unlink($binary);

    $this->expectExceptionObject(new StorageRejected(RejectionReason::StorageFailure, 'rrdtool could not be started.'));

    $process->run(['info']);
});

test('a binary that stops being executable is a storage failure', function (): void {
    $binary = script('locked', "exit 0\n");
    $process = new RrdtoolProcess($binary);
    chmod($binary, 0600);

    expect(fn() => $process->run(['info']))->toThrow(function (StorageRejected $e): void {
        expect($e->reason)->toBe(RejectionReason::StorageFailure)
            ->and($e->getMessage())->toBe('rrdtool could not be started.');
    }, message: 'A non-executable binary was run.');
});

test('a timed out program is killed and reaped', function (): void {
    // Allow the shell to publish its PID even while other CI workers are starting.
    $pidFile = $this->root->path . '/pid';
    $process = new RrdtoolProcess(script('hang', "echo \$\$ > '{$pidFile}'\nexec /bin/sleep 30\n"), 2.5);

    expect(fn() => $process->run(['update']))->toThrow(function (StorageRejected $e): void {
        expect($e->reason)->toBe(RejectionReason::StorageFailure)
            ->and($e->getMessage())->toBe('rrdtool did not finish within 2.5 seconds and was stopped.');
    }, message: 'The hung program was not stopped.');

    $pid = (int) file_get_contents($pidFile);
    expect($pid)->toBeGreaterThan(1);
    // A zombie still answers signal 0, so this also proves the child was reaped.
    expect(posix_kill($pid, 0))->toBeFalse('The child process ' . $pid . ' is still present after the timeout.');
});

test('the exit status and standard error are reported', function (): void {
    $result = (new RrdtoolProcess(script('fail', "echo 'ERROR: boom' >&2\nexit 3\n")))->run(['update']);

    expect($result->exitCode)->toBe(3)
        ->and($result->stderr)->toBe("ERROR: boom\n");
});

test('large output on both streams is drained without deadlock', function (): void {
    // Far beyond a pipe buffer on each stream; a sequential reader would block forever.
    $script = "i=0\nwhile [ \$i -lt 4000 ]; do\n  echo 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx' >&2\n  echo 'yyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyy'\n  i=\$((i+1))\ndone\n";

    $result = (new RrdtoolProcess(script('chatty', $script), 20.0))->run(['info']);

    expect($result->exitCode)->toBe(0)
        ->and(strlen($result->stdout))->toBe(4000 * 80)
        ->and(strlen($result->stderr))->toBe(4000 * 80);
});

test('a program that outlives the timeout is stopped and reported as a storage failure', function (): void {
    $started = hrtime(true);
    expect(fn() => (new RrdtoolProcess(script('slow', "/bin/sleep 30\n"), 0.5))->run(['update']))->toThrow(function (StorageRejected $e): void {
        expect($e->reason)->toBe(RejectionReason::StorageFailure)
            ->and($e->getMessage())->toBe('rrdtool did not finish within 0.5 seconds and was stopped.');
    }, message: 'The slow program was not stopped.');
    expect(hrtime(true) - $started)->toBeLessThan(10 * 1000000000);
});

test('the binary must be an absolute executable file', function (): void {
    $plain = $this->root->write('not-executable', "#!/bin/sh\n");
    foreach (['rrdtool', '', $this->root->path . '/absent', $this->root->path, $plain, "/bin/sh\0"] as $binary) {
        expect(fn() => new RrdtoolProcess($binary))->toThrow(InvalidRrdConfiguration::class, message: 'Accepted ' . json_encode($binary));
    }
});

test('the timeout must be positive', function (): void {
    $this->expectException(InvalidRrdConfiguration::class);

    new RrdtoolProcess(script('ok', "exit 0\n"), 0.0);
});

test('a nul in an argument is refused before starting', function (): void {
    $this->expectException(UnrepresentableArgument::class);

    (new RrdtoolProcess(script('ok', "exit 0\n")))->run(["info\0"]);
});

function script(string $name, string $body): string
{
    $file = test()->root->write($name, "#!/bin/sh\n" . $body);
    chmod($file, 0700);

    return $file;
}
