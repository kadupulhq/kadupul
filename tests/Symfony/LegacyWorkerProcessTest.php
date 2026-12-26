<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyWorkerProcess;

use Kadupul\Platform\Infrastructure\Legacy\LegacyInstallationUpgrade;
use Kadupul\Platform\Infrastructure\Legacy\LegacyWorkerProcess;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/kadupul-worker-' . bin2hex(random_bytes(8));
    // A worker that echoes its command, so a run proves the name was accepted.
    (new Filesystem())->dumpFile($this->root . '/bin/legacy-probe.php', "<?php\n\$in = stream_get_contents(STDIN);\nprint \"before\\n\";\nprint 'PROBE=' . json_encode(['status' => 'ok', 'in' => \$in]) . \"\\n\";\n");
    (new Filesystem())->dumpFile($this->root . '/console.php', "<?php\nprint \"PROBE={\\\"status\\\":\\\"ok\\\"}\\n\";\n");
});

afterEach(function (): void {
    (new Filesystem())->remove($this->root);
});

test('a worker name runs', function (): void {
    $run = new LegacyWorkerProcess($this->root)->run('legacy-probe.php', 'PROBE', ['a' => 1], 10.0);

    expect($run)->toBe(['output' => "before\n", 'errors' => '', 'ok' => true, 'result' => ['status' => 'ok', 'in' => '{"a":1}']]);
});

test('an empty interpreter is looked up as under the module sapi', function (): void {
    $run = new LegacyWorkerProcess($this->root, '')->run('legacy-probe.php', 'PROBE', ['a' => 1], 10.0);

    expect($run['ok'])->toBeTrue()
        ->and($run['result']['in'])->toBe('{"a":1}');
});

test('marker payload is returned even when not ok', function (): void {
    worker('legacy-probe.php', 'print "PROBE={\\"status\\":\\"stale\\",\\"rows\\":0}\\n";');
    $run = new LegacyWorkerProcess($this->root)->run('legacy-probe.php', 'PROBE', [], 5.0);

    expect($run['ok'])->toBeFalse()
        ->and($run['result'])->toBe(['status' => 'stale', 'rows' => 0]);
});

test('missing or invalid marker gives empty result', function (): void {
    worker('legacy-probe.php', 'print "no marker\\n";');
    expect(new LegacyWorkerProcess($this->root)->run('legacy-probe.php', 'PROBE', [], 5.0)['result'])->toBe([]);

    worker('legacy-probe.php', 'print "PROBE=not json\\n";');
    expect(new LegacyWorkerProcess($this->root)->run('legacy-probe.php', 'PROBE', [], 5.0)['result'])->toBe([]);
});

test('progress arrives before worker exit and split marker never leaks', function (): void {
    worker('legacy-probe.php', <<<'PHP'
$command = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
fwrite(STDOUT, 'wait');
fwrite(STDERR, "warning\n");
fwrite(STDOUT, "ing\n");
$deadline = microtime(true) + 3;
while (!is_file($command['ack']) && microtime(true) < $deadline) {
    usleep(10000);
}
if (!is_file($command['ack'])) { exit(3); }
fwrite(STDOUT, 'PRO');
usleep(10000);
fwrite(STDOUT, 'BE={"status":"ok"}');
file_put_contents($command['exit'], 'finished');
PHP);
    $ack = $this->root . '/ack';
    $exit = $this->root . '/finished';
    $events = [];
    $run = new LegacyWorkerProcess($this->root)->run(
        'legacy-probe.php',
        'PROBE',
        ['ack' => $ack, 'exit' => $exit],
        5.0,
        static function (string $type, string $chunk) use (&$events, $ack, $exit): void {
            $events[$type] = ($events[$type] ?? '') . $chunk;
            if ($type === Process::OUT && $chunk === "waiting\n") {
                expect($exit)->not->toBeFile()
                    ->and(file_put_contents($ack, 'ack'))->toBe(3);
            }
        }
    );
    expect($exit)->toBeFile()
        ->and($run)->toBe(['output' => "waiting\n", 'errors' => "warning\n", 'ok' => true, 'result' => ['status' => 'ok']])
        ->and($events[Process::OUT])->toBe("waiting\n")
        ->and($events[Process::ERR])->toBe("warning\n")
        ->and(implode('', $events))->not->toContain('PROBE');
});

test('streamed progress does not turn failed exit or missing receipt into success', function (): void {
    foreach (['print "PROBE={\"status\":\"ok\"}\n"; exit(7);',
        'print "PROBE={\"status\":\"failed\"}\n";',
        'print "unfinished";'] as $body) {
        worker('legacy-probe.php', 'print "progress\n"; ' . $body);
        $events = '';
        $run = new LegacyWorkerProcess($this->root)->run(
            'legacy-probe.php',
            'PROBE',
            [],
            5.0,
            static function (string $type, string $chunk) use (&$events): void {
                $events .= $chunk;
            }
        );
        expect($run['ok'])->toBeFalse()
            ->and($events)->toStartWith("progress\n")
            ->not->toContain('PROBE');
    }
});

dataset('not workers', function (): iterable {
    yield 'another bin file' => ['console'];
    yield 'a parent path' => ['../console.php'];
    yield 'a nested path' => ['legacy-x/../../console.php'];
    yield 'an absolute path' => ['/tmp/legacy-probe.php'];
    yield 'upper case' => ['legacy-Probe.php'];
    yield 'a trailing newline' => ["legacy-probe.php\n"];
    yield 'no prefix' => ['probe.php'];
    yield 'empty' => [''];
});

test('a name that is not a worker is refused before anything runs', function (string $script): void {
    $this->expectException(\InvalidArgumentException::class);

    new LegacyWorkerProcess($this->root)->run($script, 'PROBE', [], 10.0);
})->with('not workers');

function worker(string $name, string $body): void
{
    (new Filesystem())->dumpFile(test()->root . '/bin/' . $name, "<?php\n" . $body);
}

function upgrade(): LegacyInstallationUpgrade
{
    return new LegacyInstallationUpgrade(new LegacyWorkerProcess(test()->root));
}

test('the upgrade output is passed through without the marker', function (): void {
    worker('legacy-audit-upgrade.php', 'print "01/02/2031 03:04:05 - UPGRADE NOTE: one\n---\n"; fwrite(STDERR, "warning\n"); print "KADUPUL_UPGRADE_RESULT={\"status\":\"ok\"}\n";');

    $output = upgrade()->run();

    expect([$output->stdout, $output->stderr, $output->completed])->toBe(["01/02/2031 03:04:05 - UPGRADE NOTE: one\n---\n", "warning\n", true]);
});

test('installation upgrade forwards progress and retains its final receipt', function (): void {
    worker('legacy-audit-upgrade.php', 'print "progress\n"; fwrite(STDERR, "diagnostic\n"); print "KADUPUL_UPGRADE_RESULT={\"status\":\"ok\"}\n";');
    $events = [];
    $output = upgrade()->run(static function (string $type, string $chunk) use (&$events): void {
        $events[$type] = ($events[$type] ?? '') . $chunk;
    });
    expect([$output->stdout, $output->stderr, $output->completed, $output->streamed])->toBe(["progress\n", "diagnostic\n", true, true])
        ->and($events[Process::OUT])->toBe("progress\n")
        ->and($events[Process::ERR])->toBe("diagnostic\n");
});

test('an upgrade without its marker or with a failed exit did not complete', function (): void {
    worker('legacy-audit-upgrade.php', 'print "half way\n";');
    $run = upgrade()->run();
    expect([$run->stdout, $run->completed])->toBe(["half way\n", false]);

    worker('legacy-audit-upgrade.php', 'print "KADUPUL_UPGRADE_RESULT={\"status\":\"ok\"}\n"; exit(1);');
    expect(upgrade()->run()->completed)->toBeFalse();

    worker('legacy-audit-upgrade.php', 'print "KADUPUL_UPGRADE_RESULT={\"status\":\"failed\"}\n";');
    expect(upgrade()->run()->completed)->toBeFalse();
});

/**
 * The real bin/legacy-audit-upgrade.php, copied into a stand-in install
 * whose include/cli_check.php replaces the legacy bootstrap with the few
 * functions the upgrade calls. Each stub appends what it was asked to
 * calls.log, so the test sees the queries and deletes the worker made.
 */
function install(string $plugins, int $coreExit): void
{
    $filesystem = new Filesystem();
    $filesystem->copy(dirname(__DIR__, 2) . '/bin/legacy-audit-upgrade.php', test()->root . '/bin/legacy-audit-upgrade.php');
    $filesystem->dumpFile(test()->root . '/include/cli_check.php', '<?php
require ' . var_export(dirname(__DIR__, 2) . '/include/vendor/autoload.php', true) . ';
$config = ["base_path" => dirname(__DIR__)];
$plugins = ' . $plugins . ';
function stub_call(string $line): void { file_put_contents(dirname(__DIR__) . "/calls.log", $line . "\n", FILE_APPEND); }
function cacti_log($message, $output = false, $environ = "CMDPHP") { if ($output) { print "01/02/2031 03:04:05 - " . $environ . " " . $message . PHP_EOL; } }
function cacti_sizeof($array) { return is_array($array) ? count($array) : 0; }
function db_fetch_cell_prepared($sql, $params = array()) {
    global $plugins;
    $plugin = $plugins[$params[0]] ?? null;
    return str_contains($sql, "COUNT(*)") ? ($plugin !== null && $plugin["status"] == 1 ? 1 : 0) : ($plugin["version"] ?? false);
}
function db_fetch_assoc($sql) {
    global $plugins;
    if (isset($plugins["!throw"])) { throw new RuntimeException("database gone"); }
    return array_map(static fn(string $name): array => ["directory" => $name], array_keys($plugins));
}
function db_execute_prepared($sql, $params = array()) { stub_call($sql . " " . json_encode($params)); return true; }
function api_plugin_uninstall($plugin, $tables = true) { stub_call("uninstall " . $plugin . " " . var_export($tables, true)); }
');
    $filesystem->dumpFile(test()->root . '/cli/upgrade_database.php', '<?php
file_put_contents(dirname(__DIR__) . "/core-argv.json", json_encode(array_slice($argv, 1)));
print "core line  \n\ncore last\n";
fwrite(STDERR, "core warning\n");
exit(' . $coreExit . ');
');
}

function plugin(string $name, string $version, string $setup): void
{
    $filesystem = new Filesystem();
    $filesystem->dumpFile(test()->root . '/plugins/' . $name . '/INFO', "[info]\nversion = " . $version . "\n");
    $filesystem->dumpFile(test()->root . '/plugins/' . $name . '/setup.php', "<?php\n" . $setup);
}

test('the real worker runs the core upgrade then each plugin with argument arrays', function (): void {
    // The recorded version reached the plugin's script through a shell
    // before; now it is one argument, so this one cannot run a command.
    $old = "1.0; touch pwned; '";
    install('["thold" => ["status" => 1, "version" => ' . var_export($old, true) . '], "syslog" => ["status" => 0, "version" => "1"],'
        . ' "alpha" => ["status" => 1, "version" => "3.0"], "gone" => ["status" => 1, "version" => "1"], "stale" => ["status" => 1, "version" => "1"]]', 0);
    plugin('thold', '2.0', 'function thold_upgrade_database($force) { print "thold upgraded\n"; }');
    (new Filesystem())->dumpFile($this->root . '/plugins/thold/database_upgrade.php', '<?php
file_put_contents(dirname(__DIR__, 2) . "/plugin-argv.json", json_encode(array_slice($argv, 1)));
print "plugin says hi\n";
');
    plugin('syslog', '2.0', '');
    plugin('alpha', '3.0', '');
    (new Filesystem())->dumpFile($this->root . '/plugins/stale/setup.php', "<?php\n");

    $run = upgrade()->run();

    expect($run->completed)->toBeTrue()
        ->and(json_decode((string) file_get_contents($this->root . '/core-argv.json'), true))->toBe(['--debug'])
        ->and(json_decode((string) file_get_contents($this->root . '/plugin-argv.json'), true))->toBe(['--type=large', '--force-ver=' . $old])
        ->and($this->root . '/pwned')->not->toBeFile()
        ->and($this->root . '/plugins/thold/pwned')->not->toBeFile();
    // The stub cacti_log() stamps a fixed time; only the durations vary.
    $stdout = (string) preg_replace('/ \d+\.\d{2} seconds/', ' N seconds', $run->stdout);
    $stamp = '01/02/2031 03:04:05 - UPGRADE ';
    $dashes = str_repeat('-', 93);
    expect(explode("\n", $stdout))->toBe([
        $stamp . 'NOTE: Upgrading Kadupul, this will take a few minutes.',
        $stamp . 'NOTE: Kadupul Upgrade succeeded in N seconds',
        $stamp . 'NOTE: Upgrading Plugin thold from ' . $old . ' to 2.0 using alternate upgrade path.',
        'thold upgraded',
        $stamp . 'NOTE: Upgrading Plugin thold from ' . $old . ' to 2.0 using upgrade script.',
        'plugin says hi',
        $stamp . 'NOTE: Kadupul Plugin thold Upgrade Succeeded.',
        $dashes,
        'plugin says hi',
        $dashes,
        $stamp . 'NOTE: Plugin syslog is not installed, skipping.',
        $stamp . 'NOTE: Plugin alpha Does not Require Upgrade',
        $stamp . 'WARNING: Plugin stale lacks an INFO file.  Can not upgrade!',
        $dashes,
        $stamp . 'NOTE: Pruning invalid and deprecated plugins while preserving tables',
        $stamp . 'NOTE: Uninstalling Plugin gone which is not supported and setup.php not found.  Preserving tables.',
        $stamp . 'NOTE: Uninstalling Plugin stale which is not supported.  Preserving tables.',
        $dashes,
        $stamp . 'NOTE: Kadupul Plugin Upgrades completed in N seconds',
        $stamp . 'NOTE: Audit Upgrade completed in N seconds.',
        '',
    ])
        ->and($run->stderr)->toBe("core warning\n")
        ->and(file_get_contents($this->root . '/calls.log'))->toBe(implode("\n", [
            'DELETE FROM plugin_config WHERE directory = ? ["gone"]',
            'DELETE FROM plugin_db_changes WHERE plugin = ? ["gone"]',
            'DELETE FROM plugin_hooks WHERE name = ? ["gone"]',
            'DELETE FROM plugin_realms WHERE plugin = ? ["gone"]',
            'uninstall stale false',
        ]) . "\n");
});

test('shared ordering preserves the plugin include context', function (): void {
    install('["thold" => ["status" => 1, "version" => "1"]]', 0);
    plugin('thold', '2', 'if (!isset($preorder, $p) || $plugins !== $preorder || $p !== $config["base_path"] . "/plugins/thold") { throw new RuntimeException("Legacy plugin include ordering context changed"); } function plugin_thold_upgrade() { print "ordering context retained\n"; }');

    $run = upgrade()->run();

    expect($run->completed)->toBeTrue()
        ->and($run->stdout)->toContain('ordering context retained')
        ->and($run->stderr)->toBe("core warning\n");
});

test('the real worker prints a failed core upgrade as exec returned it and fails', function (): void {
    install('[]', 3);

    $run = upgrade()->run();

    // A failed core upgrade stops before plugin work.
    expect($run->completed)->toBeFalse()
        ->and($run->stdout)->not->toContain('NOTE: Audit Upgrade completed in');
    $dashes = str_repeat('-', 93);
    // exec() kept the blank line and dropped the trailing spaces.
    expect($run->stdout)->toContain("UPGRADE WARNING: Kadupul Upgrade Encountered Errors.  Messages below.  Details are below, but also in Kadupul upgrade log.\n"
        . $dashes . "\ncore line\n\ncore last\n" . $dashes . "\n")
        ->and($run->stderr)->toBe("core warning\n");
});

dataset('upgrade failures', function (): iterable {
    yield 'standard callback' => ['function plugin_thold_upgrade() { return false; }', 0, 0];
    yield 'alternate callback' => ['function thold_upgrade_database($force) { return false; }', 0, 0];
    yield 'setup callback' => ['function thold_setup_table_new($force) { return false; } function thold_upgrade_database($force) {}', 0, 0];
    yield 'plugin process' => ['function thold_upgrade_database($force) {}', 0, 3];
    yield 'core process' => ['function plugin_thold_upgrade() { file_put_contents(dirname(__DIR__, 2) . "/plugin-reached", "yes"); }', 3, 0];
});

test('failed core or plugin upgrade cannot report completion', function (string $setup, int $coreExit, int $pluginExit): void {
    install('["thold" => ["status" => 1, "version" => "1"]]', $coreExit);
    plugin('thold', '2', $setup);
    (new Filesystem())->dumpFile($this->root . '/plugins/thold/database_upgrade.php', '<?php file_put_contents(dirname(__DIR__, 2) . "/plugin-script-reached", "yes"); print "plugin failure detail  \n\nplugin last\n"; fwrite(STDERR, "plugin warning\n"); exit(' . $pluginExit . ');');

    $run = upgrade()->run();

    expect($run->completed)->toBeFalse()
        ->and($run->stdout)->not->toContain('NOTE: Audit Upgrade completed in');
    if ($coreExit !== 0) {
        expect($this->root . '/plugin-reached')->not->toBeFile()
            ->and($this->root . '/plugin-script-reached')->not->toBeFile();
    } elseif ($pluginExit === 0) {
        expect($this->root . '/plugin-script-reached')->not->toBeFile();
    } else {
        $dashes = str_repeat('-', 93);
        expect($run->stdout)->toContain("UPGRADE WARNING: Kadupul Plugin thold Upgrade Encountered Errors.\n"
            . $dashes . "\nplugin failure detail\n\nplugin last\n" . $dashes . "\n")
            ->and($run->stderr)->toBe("core warning\nplugin warning\n")
            ->and($run->stdout)->not->toContain('NOTE: Pruning invalid and deprecated plugins')
            ->and($this->root . '/calls.log')->not->toBeFile();
    }
})->with('upgrade failures');

test('standard plugin upgrade callback is actually called', function (): void {
    install('["thold" => ["status" => 1, "version" => "1"]]', 0);
    plugin('thold', '2', 'function plugin_thold_upgrade() { file_put_contents(dirname(__DIR__, 2) . "/plugin-reached", "yes"); }');

    expect(upgrade()->run()->completed)->toBeTrue()
        ->and(file_get_contents($this->root . '/plugin-reached'))->toBe('yes');
});

test('the real worker reports an upgrade that threw as failed', function (): void {
    install('["!throw" => ["status" => 0, "version" => "1"]]', 0);

    $run = upgrade()->run();

    expect($run->completed)->toBeFalse()
        ->and($run->stdout . $run->stderr)->not->toContain('database gone')
        ->and($run->stdout)->not->toContain('KADUPUL_UPGRADE_RESULT');
});

test('the real worker answers a web server with not found', function (): void {
    $cgi = locateCgi();
    if ($cgi === null) {
        // Installing php-cgi on CI would mean a new package source there, so
        // the test skips; the skip count in the CI log shows whether it ran.
        $this->markTestSkipped('php-cgi was not found next to ' . PHP_BINARY . ' or on PATH');
    }
    install('[]', 0);

    $process = new Process([$cgi], $this->root, [
        'GATEWAY_INTERFACE' => 'CGI/1.1', 'REDIRECT_STATUS' => '200', 'REQUEST_METHOD' => 'GET',
        'SCRIPT_FILENAME' => $this->root . '/bin/legacy-audit-upgrade.php',
    ]);
    $process->run();
    [$headers, $body] = explode("\r\n\r\n", $process->getOutput(), 2) + [1 => null];

    expect($headers)->toStartWith("Status: 404 Not Found\r\n")
        ->and($body)->toBe('')
        ->and($this->root . '/core-argv.json')->not->toBeFile();
});

/**
 * setup-php's hosted-runner path installs PHP from a php-ubuntu release
 * that is not pinned by our workflow's setup-php SHA, so php-cgi next to
 * PHP_BINARY is not guaranteed there the way it is next to a mise install.
 * A distro package instead names it php<major>.<minor>-cgi and puts it on
 * PATH rather than beside the CLI binary, so both are checked before this
 * skips.
 */
function locateCgi(): ?string
{
    $dir = dirname(PHP_BINARY);
    $versioned = $dir . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-cgi';
    foreach ([$dir . '/php-cgi', $versioned] as $candidate) {
        if (is_executable($candidate)) {
            return $candidate;
        }
    }
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $entry) {
        $candidate = ($entry === '' ? '.' : $entry) . '/php-cgi';
        if (is_executable($candidate)) {
            return $candidate;
        }
    }

    return null;
}
