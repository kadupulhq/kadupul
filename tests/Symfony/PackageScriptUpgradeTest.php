<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\PackageScriptUpgrade;

use PDO;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned native database.');
    }
    $this->db = new PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
    $root = dirname(__DIR__, 2);
    require $root . '/include/global_constants.php';
    require __DIR__ . '/Fixtures/forward_schema_repair_bridge.php';
    require $root . '/install/upgrades/1_2_36.php';
    $GLOBALS['forward_schema_pdo'] = $this->db;
    $GLOBALS['forward_schema_status'] = [];

    // The columns and collation cacti.sql gives these tables.
    execute("CREATE TABLE data_input (id mediumint unsigned NOT NULL AUTO_INCREMENT, hash varchar(32) NOT NULL DEFAULT '', name varchar(200) NOT NULL DEFAULT '', input_string varchar(512) DEFAULT NULL, type_id tinyint unsigned NOT NULL DEFAULT 0, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    execute("CREATE TABLE settings (name varchar(75) NOT NULL DEFAULT '', value varchar(4096) NOT NULL DEFAULT '', PRIMARY KEY (name)) ENGINE=InnoDB");
});

afterEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    if (isset($this->db)) {
        $this->db->exec('DROP TABLE IF EXISTS data_input, settings');
    }
});

function execute(string $sql, array $params = []): void
{
    $statement = test()->db->prepare($sql);
    expect($statement)->not->toBeFalse()
        ->and($statement->execute($params))->toBeTrue('Actual native fixture SQL failed.');
}

/** @return array<string, string> */
function inputStrings(): array
{
    return test()->db->query('SELECT hash, input_string FROM data_input ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
}

test('only shipped input strings move to the php ports', function (): void {
    isolated(function (): void {
        $inputs = upgrade_package_script_inputs();
        foreach ($inputs as $hash => [$shipped]) {
            execute('INSERT INTO data_input (hash, name, input_string, type_id) VALUES (?, ?, ?, 1)', [$hash, $hash, $shipped]);
        }
        $customized = [
            '95ed0993eb3095f9920d431ac80f4231' => 'perl /opt/site/loadavg_multi.pl',
            // Equal under the case- and trailing-space-insensitive collation, but not what Kadupul shipped.
            '79a284e136bb6b061c6f96ec219ac448' => 'PERL <path_cacti>/scripts/unix_users.pl <username> ',
        ];
        foreach ($customized as $hash => $input) {
            execute('UPDATE data_input SET input_string = ? WHERE hash = ?', [$input, $hash]);
        }
        execute("INSERT INTO data_input (hash, name, input_string, type_id) VALUES ('cc948e4de13f32b6aea45abaadd287a3', 'Unix - Get Web Hits', 'perl <path_cacti>/scripts/webhits.pl <log_path>', 1)");
        execute("INSERT INTO settings VALUES ('poller_replicate_data_input_crc', 'before')");

        upgrade_to_1_2_36();
        $first = inputStrings();
        $marker = replicationMarker();
        upgrade_to_1_2_36();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(inputStrings())->toBe($first, 'Running the step twice must change nothing more.')
            ->and($marker)->toBe('f8ff375791fe710aeef58e9099d00ef90ffb00f18b0d3081fed7e7fc081727ec')
            ->and(replicationMarker())->toBe($marker, 'A second run must not trigger another collector copy.');
        foreach ($inputs as $hash => [, $port]) {
            expect($first[$hash])->toBe($customized[$hash] ?? $port);
        }
        expect($first['cc948e4de13f32b6aea45abaadd287a3'])->toBe('perl <path_cacti>/scripts/webhits.pl <log_path>');
    });
});

function replicationMarker(): string|false
{
    return test()->db->query("SELECT value FROM settings WHERE name = 'poller_replicate_data_input_crc'")->fetchColumn();
}

test('shipped strings match the fresh install schema', function (): void {
    isolated(function (): void {
        $sql = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        expect($sql)->toBeString();
        foreach (upgrade_package_script_inputs() as $hash => [, $port]) {
            if (str_contains($sql, "'" . $hash . "'")) {
                expect($sql)->toContain("'" . $hash . "'")
                    ->toMatch('/\'' . $hash . '\',\'[^\']*\',\'' . preg_quote($port, '/') . '\'/', 'A fresh install must ship the same port the upgrade applies.');
            }
        }
    });
});
