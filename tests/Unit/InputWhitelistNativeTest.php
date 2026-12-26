<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\InputWhitelistNative;

use FilesystemIterator;
use NativeChildCoverageEvidence;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';
require_once __DIR__ . '/../Helpers/PestCodeCoverageCompatibility.php';

beforeEach(function (): void {
    $this->running = [];
    $this->first = '11111111111111111111111111111111';
    $this->second = '22222222222222222222222222222222';
    $this->root = dirname(__DIR__, 2);
    $this->directory = sys_get_temp_dir() . '/whitelist-native-' . bin2hex(random_bytes(8));
    foreach (['', '/cli', '/include', '/lib'] as $folder) {
        mkdir($this->directory . $folder, 0700);
    }
    copy($this->root . '/cli/input_whitelist.php', $this->directory . '/cli/input_whitelist.php');
    copy($this->root . '/tests/Fixtures/input-whitelist-native.php', $this->directory . '/include/cli_check.php');
    foreach (['utility.php', 'poller.php', 'template.php'] as $file) {
        file_put_contents($this->directory . '/lib/' . $file, '<?php');
    }
    file_put_contents($this->directory . '/lib/input_whitelist.php', '<?php require ' . var_export($this->root . '/lib/input_whitelist.php', true) . ';');
    file_put_contents($this->directory . '/scenario.json', '{}');
    file_put_contents($this->directory . '/whitelist.json', json_encode([$this->first => 'old first', $this->second => 'old second'], JSON_THROW_ON_ERROR));
    $db = new PDO('sqlite:' . $this->directory . '/database.sqlite');
    $db->exec('CREATE TABLE data_input(id INTEGER PRIMARY KEY, name VARCHAR(200), hash VARCHAR(32), input_string VARCHAR(512))');
    $insert = $db->prepare('INSERT INTO data_input VALUES (?, ?, ?, ?)');
    $insert->execute([1, 'First', $this->first, 'new first']);
    $insert->execute([2, 'Second', $this->second, 'new second']);
});

afterEach(function (): void {
    foreach ($this->running as $running) {
        if (is_resource($running[0])) {
            proc_terminate($running[0]);
            finish($running);
        }
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($this->directory);
});

function start(array $options, array $scenario = []): array
{
    file_put_contents(test()->directory . '/scenario.json', json_encode($scenario, JSON_THROW_ON_ERROR));
    $command = [PHP_BINARY, '-d', 'auto_prepend_file='];
    if ($scenario['disableRename'] ?? false) {
        array_push($command, '-d', 'disable_functions=rename');
    }
    array_push($command, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~');
    array_push($command, test()->directory . '/cli/input_whitelist.php', ...$options);
    // RLIMIT_FSIZE deliberately prevents report files too; that real OS fault
    // has no coverage claim. Other completed leaves require full evidence.
    $coverage = ($scenario['limit'] ?? false) ? null : test()->getTestResultObject()->getCodeCoverage();
    $environment = getenv();
    $environment['KADUPUL_NATIVE_WHITELIST_ROOT'] = test()->root;
    if ($coverage !== null) {
        $reportDirectory = test()->directory . '/coverage-' . bin2hex(random_bytes(8));
        mkdir($reportDirectory, 0700);
        if (isset($scenario['runAs'])) {
            chown($reportDirectory, $scenario['runAs']);
            chgrp($reportDirectory, $scenario['runAs']);
        }
        $environment['KADUPUL_NATIVE_WHITELIST_COVERAGE'] = $reportDirectory;
        $environment['KADUPUL_NATIVE_WHITELIST_ROOT'] = test()->root;
    }
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    expect($process)->toBeResource();
    test()->running = [...test()->running, [$process, $pipes, $coverage === null ? null : $reportDirectory, json_encode([$options, $scenario], JSON_THROW_ON_ERROR)]];
    return [$process, $pipes, $coverage === null ? null : $reportDirectory, json_encode([$options, $scenario], JSON_THROW_ON_ERROR)];
}

function finish(array $running): array
{
    [$process, $pipes] = $running;
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    // Deliberately terminated leaves have no completed report and make no
    // coverage claim. Normal success/failure leaves must prove real execution.
    if (($running[2] ?? null) !== null && in_array($status, [0, 1], true)) {
        $reports = glob($running[2] . '/*.coverage');
        expect($reports)->toHaveCount(1, $out . $err);
        $sources = array('composer.lock', 'tests/composer.lock', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php', 'tests/Unit/InputWhitelistNativeTest.php', 'lib/input_whitelist.php', 'cli/input_whitelist.php');
        $markers = ['actual-cli-terminated'];
        $hits = ['cli/input_whitelist.php', 'lib/input_whitelist.php'];
        $arguments = json_decode($running[3], true, flags: JSON_THROW_ON_ERROR)[0];
        if (in_array('--audit', $arguments, true)) {
            array_push($sources, 'lib/template.php', 'lib/graph_template_input.php', 'src/Graphing/Domain/GraphTemplateInputColumn.php');
            $hits = ['cli/input_whitelist.php', 'lib/template.php'];
        }
        if (in_array('--id=0', $arguments, true)) {
            $hits = ['cli/input_whitelist.php'];
        }
        $child = NativeChildCoverageEvidence::load($reports[0], test()->root, 'tests/Fixtures/input-whitelist-native.php', $running[3], $sources, $markers, $hits);
        static $omissionsVerified = false;
        if (!$omissionsVerified && $status === 0) {
            expect(NativeChildCoverageEvidence::verifyRejections($reports[0], test()->root, 'tests/Fixtures/input-whitelist-native.php', $running[3], $sources, $markers, $hits, 'lib/boost.php'))->toBe(27);
            $omissionsVerified = true;
        }
        test()->getTestResultObject()->getCodeCoverage()->merge($child);
    }
    return [$status, $out, $err];
}

function state(): array
{
    return json_decode(file_get_contents(test()->directory . '/whitelist.json'), true, flags: JSON_THROW_ON_ERROR);
}

test('concurrent actual cli updates retain both successful commands', function (): void {
    $first = start(['--update', '--id=1'], ['hold' => true]);
    $deadline = hrtime(true) / 1e9 + 5;
    while (!file_exists($this->directory . '/held')) {
        expect(hrtime(true) / 1e9)->toBeLessThan($deadline);
        usleep(10000);
    }
    $second = start(['--update', '--id=2']);
    $deadline = hrtime(true) / 1e9 + 1;
    while (proc_get_status($second[0])['running'] && hrtime(true) / 1e9 < $deadline) {
        usleep(10000);
    }
    touch($this->directory . '/release');
    expect(finish($first)[0])->toBe(0)
        ->and(finish($second)[0])->toBe(0)
        ->and(state())->toBe([$this->first => 'new first', $this->second => 'new second']);
});

test('full update publishes actual commands', function (): void {
    [$status, $output, $errors] = finish(start(['--update']));
    expect($status)->toBe(0, $errors)
        ->and($errors)->toBe('')
        ->and($output)->toContain('SUCCESS:')
        ->and(state())->toBe([$this->first => 'new first', $this->second => 'new second']);
});

test('scoped update preserves other entries and pushes after unlock', function (): void {
    [$status, $output, $errors] = finish(start(['--update', '--id=1', '--push']));
    expect($status)->toBe(0, $errors)
        ->and($errors)->toBe('')
        ->and(state())->toBe([$this->first => 'new first', $this->second => 'old second'])
        ->and(file_get_contents($this->directory . '/pushes'))->toBe("1\n");
});

test('actual short write preserves prior file and reports failure', function (): void {
    $db = new PDO('sqlite:' . $this->directory . '/database.sqlite');
    $db->prepare('UPDATE data_input SET input_string=? WHERE id=1')->execute([str_repeat('x', 512)]);
    $before = file_get_contents($this->directory . '/whitelist.json');
    [$status, $output] = finish(start(['--update'], ['limit' => true]));
    expect($status)->toBe(1)
        ->and($output)->not->toContain('SUCCESS:')
        ->and(file_get_contents($this->directory . '/whitelist.json'))->toBe($before);
});

test('invalid existing file states preserve bytes and reject success', function (string $case): void {
    $path = $this->directory . '/whitelist.json';
    $before = file_get_contents($path);
    if ($case === 'malformed') {
        $before = '{broken';
        file_put_contents($path, $before);
    } elseif ($case === 'readonly') {
        chmod($path, 0444);
    } elseif ($case === 'hardlink') {
        link($path, $this->directory . '/other.json');
    } elseif ($case === 'lock-symlink') {
        symlink($path, $path . '.lock');
    } elseif ($case === 'dangling-symlink') {
        unlink($path);
        symlink($this->directory . '/missing.json', $path);
    }
    [$status, $output] = finish(start(['--update']));
    expect($status)->toBe(1)
        ->and($output)->not->toContain('SUCCESS:');
    if ($case === 'dangling-symlink') {
        expect(is_link($path))->toBeTrue()
            ->and($this->directory . '/missing.json')->not->toBeFile();
    } else {
        expect(file_get_contents($path))->toBe($before);
    }
    expect(glob($this->directory . '/.whitelist-*'))->toBe([]);
})->with('rejected paths');

dataset('rejected paths', function (): array {
    return array_map(static fn($case) => [$case], ['malformed', 'readonly', 'hardlink', 'lock-symlink', 'dangling-symlink']);
});

test('existing symlink keeps its destination and metadata', function (): void {
    $target = $this->directory . '/real.json';
    rename($this->directory . '/whitelist.json', $target);
    chmod($target, 0640);
    symlink($target, $this->directory . '/whitelist.json');
    [$status, $output, $errors] = finish(start(['--update']));
    expect($status)->toBe(0, $errors)
        ->and($errors)->toBe('')
        ->and(is_link($this->directory . '/whitelist.json'))->toBeTrue()
        ->and(fileperms($target) & 0777)->toBe(0640)
        ->and(state())->toBe([$this->first => 'new first', $this->second => 'new second']);
});

test('absent file backfills all records and scoped update prunes unknown hashes', function (): void {
    unlink($this->directory . '/whitelist.json');
    expect(finish(start(['--update', '--id=1']))[0])->toBe(0)
        ->and(state())->toBe([$this->first => 'new first', $this->second => 'new second']);
    file_put_contents($this->directory . '/whitelist.json', json_encode([$this->first => 'old first', $this->second => 'kept second', 'unknown' => 'removed']));
    expect(finish(start(['--update', '--id=1']))[0])->toBe(0)
        ->and(state())->toBe([$this->first => 'new first', $this->second => 'kept second']);
});

test('command bytes and changed scientific looking values remain exact', function (): void {
    $db = new PDO('sqlite:' . $this->directory . '/database.sqlite');
    $command = "  <path_php_binary> script.php 'α & \"quoted\"'  ";
    $db->prepare('UPDATE data_input SET input_string=? WHERE id=1')->execute([$command]);
    $db->exec("UPDATE data_input SET input_string='0e2' WHERE id=2");
    file_put_contents($this->directory . '/whitelist.json', json_encode([$this->first => 'old first', $this->second => '0e1']));
    expect(finish(start(['--update', '--push']))[0])->toBe(0)
        ->and(state())->toBe([$this->first => $command, $this->second => '0e2'])
        ->and(file_get_contents($this->directory . '/pushes'))->toBe("1\n2\n");
});

test('killed owning cli releases its lock without publishing partial file', function (): void {
    $first = start(['--update', '--id=1'], ['hold' => true]);
    $deadline = hrtime(true) / 1e9 + 5;
    while (!file_exists($this->directory . '/held')) {
        expect(hrtime(true) / 1e9)->toBeLessThan($deadline);
        usleep(10000);
    }
    proc_terminate($first[0]);
    finish($first);
    expect(finish(start(['--update', '--id=2']))[0])->toBe(0)
        ->and(state())->toBe([$this->first => 'old first', $this->second => 'new second'])
        ->and(glob($this->directory . '/.whitelist-*'))->toBe([]);
});

test('actual worker deadline kills waiting leaf without changing whitelist', function (): void {
    require_once $this->root . '/src/Platform/Infrastructure/Legacy/LegacyComponentAutoloader.php';
    \Kadupul\Platform\Infrastructure\Legacy\LegacyComponentAutoloader::register($this->root);
    require_once $this->root . '/src/DataInput/Infrastructure/Legacy/DataInputHandoff.php';
    $first = start(['--update', '--id=1'], ['hold' => true]);
    $deadline = hrtime(true) / 1e9 + 5;
    while (!file_exists($this->directory . '/held')) {
        expect(hrtime(true) / 1e9)->toBeLessThan($deadline);
        usleep(10000);
    }
    file_put_contents($this->directory . '/scenario.json', '{}');
    $before = file_get_contents($this->directory . '/whitelist.json');
    $start = hrtime(true) / 1e9;
    $handoff = new \Kadupul\DataInput\Infrastructure\Legacy\DataInputHandoff(PHP_BINARY, $this->directory, 1, $start + 1, 0.25);
    expect($handoff->whitelist(2))->toBeFalse()
        ->and(hrtime(true) / 1e9 - $start)->toBeLessThan(0.8)
        ->and(file_get_contents($this->directory . '/whitelist.json'))->toBe($before);
    touch($this->directory . '/release');
    expect(finish($first)[0])->toBe(0)
        ->and(finish(start(['--update', '--id=2']))[0])->toBe(0)
        ->and(state())->toBe([$this->first => 'new first', $this->second => 'new second']);
});

test('disabled native rename preserves existing file and cleans owned temporary', function (): void {
    $before = file_get_contents($this->directory . '/whitelist.json');
    [$status, $output] = finish(start(['--update'], ['disableRename' => true]));
    expect($status)->toBe(1)
        ->and($output)->not->toContain('SUCCESS:')
        ->and(file_get_contents($this->directory . '/whitelist.json'))->toBe($before)
        ->and(glob($this->directory . '/.whitelist-*'))->toBe([]);
});

test('numeric looking hash identity updates only the requested id', function (): void {
    $first = '0e' . str_repeat('1', 30);
    $second = '0e' . str_repeat('2', 30);
    $db = new PDO('sqlite:' . $this->directory . '/database.sqlite');
    $db->prepare('UPDATE data_input SET hash=? WHERE id=1')->execute([$first]);
    $db->prepare('UPDATE data_input SET hash=? WHERE id=2')->execute([$second]);
    file_put_contents($this->directory . '/whitelist.json', json_encode([$first => 'old first', $second => 'kept second']));
    expect(finish(start(['--update', '--id=1']))[0])->toBe(0)
        ->and(state())->toBe([$first => 'new first', $second => 'kept second']);
});

test('symlink retarget during local snapshot does not publish to the old target', function (): void {
    $link = $this->directory . '/configured.json';
    symlink($this->directory . '/whitelist.json', $link);
    $before = file_get_contents($this->directory . '/whitelist.json');
    $running = start(['--update'], ['path' => $link, 'hold' => true]);
    $deadline = hrtime(true) / 1e9 + 5;
    while (!file_exists($this->directory . '/held')) {
        expect(hrtime(true) / 1e9)->toBeLessThan($deadline);
        usleep(10000);
    }
    file_put_contents($this->directory . '/other.json', $before);
    unlink($link);
    symlink($this->directory . '/other.json', $link);
    touch($this->directory . '/release');
    [$status, $output] = finish($running);
    expect($status)->toBe(1)
        ->and($output)->not->toContain('SUCCESS:')
        ->and(file_get_contents($this->directory . '/whitelist.json'))->toBe($before)
        ->and(file_get_contents($this->directory . '/other.json'))->toBe($before);
});

test('root created lock preserves existing web worker ownership', function (): void {
    if (PHP_OS_FAMILY !== 'Linux' || posix_geteuid() !== 0) {
        $this->markTestSkipped('Native root-to-worker ownership requires the Linux container.');
    }
    foreach (['', '/include', '/lib', '/cli'] as $folder) {
        chmod($this->directory . $folder, 0755);
    }
    chown($this->directory, 33);
    chgrp($this->directory, 33);
    $path = $this->directory . '/whitelist.json';
    chown($path, 33);
    chgrp($path, 33);
    chmod($path, 0600);
    expect(finish(start(['--update', '--id=1']))[0])->toBe(0);
    clearstatcache(true, $path . '.lock');
    expect(fileowner($path . '.lock'))->toBe(33)
        ->and(filegroup($path . '.lock'))->toBe(33);
    [$status, $output, $errors] = finish(start(['--update', '--id=2'], ['runAs' => 33]));
    expect($status)->toBe(0, $errors . $output)
        ->and($errors)->toBe('')
        ->and(state())->toBe([$this->first => 'new first', $this->second => 'new second']);
});

test('waiting cli queries the latest database snapshot after lock ownership', function (): void {
    $lock = fopen($this->directory . '/whitelist.json.lock', 'c+b');
    expect(flock($lock, LOCK_EX))->toBeTrue();
    $running = start(['--update', '--id=1']);
    usleep(150000);
    expect(proc_get_status($running[0])['running'])->toBeTrue()
        ->and($this->directory . '/queried')->not->toBeFile();
    $db = new PDO('sqlite:' . $this->directory . '/database.sqlite');
    $db->exec("UPDATE data_input SET input_string='latest first' WHERE id=1");
    flock($lock, LOCK_UN);
    fclose($lock);
    [$status, $output, $errors] = finish($running);
    expect($status)->toBe(0, $errors . $output)
        ->and(state())->toBe([$this->first => 'latest first', $this->second => 'old second']);
});

test('unavailable and empty database snapshots preserve existing whitelist', function (string $case): void {
    $db = new PDO('sqlite:' . $this->directory . '/database.sqlite');
    if ($case === 'query-failed') {
        $db->exec('DROP TABLE data_input');
    } elseif ($case === 'no-rows') {
        $db->exec('DELETE FROM data_input');
    } else {
        $db->exec("UPDATE data_input SET input_string=''");
    }
    $before = file_get_contents($this->directory . '/whitelist.json');
    [$status, $output] = finish(start($case === 'scoped-empty' ? ['--update', '--id=1'] : ['--update']));
    expect($status)->toBe(1)
        ->and($output)->not->toContain('SUCCESS:');
    if ($case !== 'query-failed') {
        expect($output)->toBe("ERROR: No Data Input records found.\n");
    }
    expect(file_get_contents($this->directory . '/whitelist.json'))->toBe($before)
        ->and(glob($this->directory . '/.whitelist-*'))->toBe([]);
})->with('failed database snapshots');

dataset('failed database snapshots', function (): array {
    return [['query-failed'], ['no-rows'], ['scoped-empty']];
});

test('actual audit preserves the legacy read only outcome and exit contract', function (): void {
    $before = file_get_contents($this->directory . '/whitelist.json');
    [$status, $output, $errors] = finish(start(['--audit']));
    expect($status)->toBe(0, $errors)
        ->and($errors)->toBe('')
        ->and($output)->toContain('ERROR: 2 audits failed')
        ->and(file_get_contents($this->directory . '/whitelist.json'))->toBe($before);
    file_put_contents($this->directory . '/whitelist.json', json_encode([$this->first => 'new first', $this->second => 'new second']));
    [$status, $output, $errors] = finish(start(['--audit', '--id=1']));
    expect($status)->toBe(0, $errors)
        ->and($output)->toContain('SUCCESS: Audits successful for total of 2');
});

test('invalid and missing ids return the original failure outcome', function (): void {
    $before = file_get_contents($this->directory . '/whitelist.json');
    foreach (['--id=0', '--id=999'] as $option) {
        [$status, $output] = finish(start(['--update', $option]));
        expect($status)->toBe(1);
        if ($option === '--id=999') {
            expect($output)->toBe("ERROR: Data Input id '999' was not found or has an empty hash.\n");
        }
        expect($output)->not->toContain('SUCCESS:')
            ->and(file_get_contents($this->directory . '/whitelist.json'))->toBe($before);
    }
});
