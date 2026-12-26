<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Integration\BoostConnectionLossDatabase;

use FilesystemIterator;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

// A database restart in the middle of a Boost child drops its session. The
// durable work list survives, but the child must still fail and the scheduled
// path must leave every owned archive row for the parent recovery decision.

const ARCHIVE = 'poller_output_boost_arch_1700000000';

beforeEach(function (): void {
    $this->admin = null;
    $this->schema = '';
    $this->tree = '';
    if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
    parse_str(str_replace(';', '&', substr((string) getenv('KADUPUL_TEST_MYSQL_DSN'), strlen('mysql:'))), $dsn);
    $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
    $this->admin = new PDO('mysql:host=' . $dsn['host'] . ';port=' . ($dsn['port'] ?? '3306'), getenv($prefix . 'USER') ?: 'root', getenv($prefix . 'PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->schema = 'kboost_loss_' . bin2hex(random_bytes(5));
    $this->admin->exec("CREATE DATABASE `{$this->schema}`");
    $this->admin->exec("USE `{$this->schema}`");
    seed();

    $this->tree = sys_get_temp_dir() . '/kadupul-boost-loss-' . bin2hex(random_bytes(8));
    mkdir($this->tree . '/include', 0700, true);
    mkdir($this->tree . '/lib', 0700);
    mkdir($this->tree . '/rra', 0700);

    foreach ([42, 43, 44] as $id) {
        touch($this->tree . "/rra/$id.rrd");
        $this->admin->exec("INSERT INTO data_local (id, data_template_id) VALUES ($id, 1)");
        $this->admin->exec("INSERT INTO data_template_rrd (id, local_data_id, data_template_id, data_source_name) VALUES ($id, $id, 1, 'value')");
        $this->admin->exec("INSERT INTO graph_templates_item (local_graph_id, task_item_id) VALUES ($id, $id)");
        $this->admin->prepare("INSERT INTO poller_item (local_data_id, rrd_name, rrd_path) VALUES (?, 'value', ?)")
            ->execute([$id, $this->tree . "/rra/$id.rrd"]);
        foreach ([1699999800, 1699999860] as $time) {
            $this->admin->exec('INSERT INTO ' . ARCHIVE . " (local_data_id, rrd_name, time, output) VALUES ($id, 'value', FROM_UNIXTIME($time), '$id')");
        }
        $this->admin->exec("INSERT INTO poller_output_boost_local_data_ids (local_data_id, process_handler) VALUES ($id, 1)");
    }
});

afterEach(function (): void {
    $this->admin?->exec("DROP DATABASE IF EXISTS `{$this->schema}`");
    $this->admin = null;
    if ($this->tree !== '' && is_dir($this->tree)) {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->tree, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->tree);
    }
});

test('a session lost mid run fails the child and keeps unwritten samples', function (): void {
    $run = runChild();

    expect($run['result'])->toBe(-1, 'a child that lost its session must not report success');

    $written = [];
    foreach ($run['updates'] as $command) {
        expect($command)->toMatch('~/rra/(\d+)\.rrd~');
        preg_match('~/rra/(\d+)\.rrd~', $command, $match);
        $written[(int) $match[1]] = true;
    }
    $left = array_map('intval', $this->admin->query('SELECT local_data_id FROM ' . ARCHIVE . ' ORDER BY local_data_id, time')->fetchAll(PDO::FETCH_COLUMN));
    foreach ([42, 43, 44] as $id) {
        expect(count(array_keys($left, $id, true)))->toBe(2, "scheduled Boost must not delete source $id from its archive");
    }
    \PHPUnit\Framework\Assert::assertArrayHasKey(42, $written);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(44, $written);
});

/** @return array{result: int, updates: list<string>, logged: list<string>} */
function runChild(): array
{
    $root = dirname(__DIR__, 2);
    $options = json_encode(['schema' => test()->schema, 'archive' => ARCHIVE, 'tree' => test()->tree], JSON_THROW_ON_ERROR);
    $process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', $root . '/tests/Fixtures/boost-connection-loss-native.php', $options], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, test()->tree);
    expect($process)->toBeResource();
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $stderr . $stdout)
        ->and($stderr)->toBe('');

    return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
}

/** Load cacti.sql exactly as the installer reads it. */
function seed(): void
{
    $delimiter = ';';
    $buffer = '';
    foreach (file(dirname(__DIR__, 2) . '/cacti.sql') ?: [] as $line) {
        if (preg_match('/^DELIMITER (\S+)\s*$/', trim($line), $matches)) {
            $delimiter = $matches[1];
            continue;
        }
        if (str_starts_with(ltrim($line), '--') || trim($line) === '') {
            continue;
        }
        $buffer .= $line;
        if (str_ends_with(rtrim($buffer), $delimiter)) {
            test()->admin->exec(substr(rtrim($buffer), 0, -strlen($delimiter)));
            $buffer = '';
        }
    }
    expect(test()->admin->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = SCHEMA() AND TABLE_NAME = 'poller_output_boost_local_data_ids'")->fetchColumn())->toBe('InnoDB');
    test()->admin->exec('CREATE TABLE ' . ARCHIVE . ' LIKE poller_output_boost');
}
