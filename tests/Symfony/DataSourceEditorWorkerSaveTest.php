<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/SqliteWorkerCandidate.php';

use Kadupul\Graphing\Domain\DataSourceEdit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the unchanged bin/legacy-data-source-editor.php for what a save may
 * store: limits, RRD paths, the data source's own rows, and its device. The
 * limits end up unquoted in the RRDtool create command.
 */
final class DataSourceEditorWorkerSaveTest extends TestCase
{
    use SqliteWorkerCandidate;

    private const string STAND_INS = <<<'PHP'

        function update_data_source_title_cache(int $id): void {}
        function push_out_host(int $host, int $source): void {}
        function update_poller_cache(int $source, bool $commit): void {}
        PHP;

    // User 9 may use the console and Data Sources, and device 7 but not device 8. Data source 5 has items 71 and 72; data source 6, item 81.
    private const string SCHEMA = <<<'SQL'
        CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT);
        INSERT INTO settings VALUES ('auth_method', '1');
        CREATE TABLE user_auth (id INTEGER, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT, password_change TEXT);
        INSERT INTO user_auth VALUES (9, 'operator', 'on', '', '', '');
        CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER);
        INSERT INTO user_auth_realm VALUES (9, 8), (9, 3);
        CREATE TABLE refused (kind TEXT, id INTEGER);
        INSERT INTO refused VALUES ('device', 8);
        CREATE TABLE host (id INTEGER PRIMARY KEY);
        INSERT INTO host VALUES (7), (8);
        CREATE TABLE data_source_profiles (id INTEGER PRIMARY KEY);
        INSERT INTO data_source_profiles VALUES (1);
        CREATE TABLE data_local (id INTEGER PRIMARY KEY, host_id INTEGER, data_template_id INTEGER, snmp_query_id INTEGER DEFAULT 0, snmp_index TEXT DEFAULT '', orphan INTEGER DEFAULT 0);
        INSERT INTO data_local (id, host_id, data_template_id) VALUES (5, 0, 0), (6, 0, 0);
        CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, local_data_template_data_id INTEGER, local_data_id INTEGER, data_template_id INTEGER, data_input_id INTEGER,
            name TEXT, data_source_path TEXT, active TEXT, data_source_profile_id INTEGER, rrd_step INTEGER);
        INSERT INTO data_template_data VALUES (50, 0, 5, 0, 1, 'Before', '<path_rra>/traffic_5.rrd', 'on', 1, 300), (60, 0, 6, 0, 1, 'Other', '<path_rra>/traffic_6.rrd', 'on', 1, 300);
        CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_template_rrd_id INTEGER, local_data_id INTEGER, data_template_id INTEGER, data_source_name TEXT,
            rrd_minimum TEXT, rrd_maximum TEXT, rrd_heartbeat INTEGER, data_source_type_id INTEGER, data_input_field_id INTEGER);
        INSERT INTO data_template_rrd VALUES (71, 0, 5, 0, 'in', '0', '100', 600, 1, 0), (72, 0, 5, 0, 'out', '0', '100', 600, 1, 0), (81, 0, 6, 0, 'value', '0', '100', 600, 1, 0);
        CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, data_input_id INTEGER, input_output TEXT, regexp_match TEXT, allow_nulls TEXT);
        INSERT INTO data_input_fields VALUES (31, 1, 'in', '', 'on'), (32, 1, 'out', '', 'on'), (33, 2, 'in', '', 'on');
        CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT, PRIMARY KEY (data_input_field_id, data_template_data_id));
        INSERT INTO data_input_data VALUES (31, 50, '', 'before'), (31, 60, '', 'other');
        SQL;

    public static function setUpBeforeClass(): void
    {
        self::prepareSqliteCandidate(
            'legacy-data-source-editor.php',
            [
                'api_data_source' => ['data_source_device_id_is_allowed', 'data_source_path_is_allowed'],
                'rrd' => ['rrdtool_uses_proxy', 'rrd_resolve_missing_path', 'rrd_path_is_contained', 'rrd_additional_roots', 'rrd_path_in_additional_root'],
            ] + array_fill_keys(['api_device', 'api_graph', 'graph_data_removal', 'data_query', 'poller', 'template', 'utility'], []),
            ['lib/functions.php' => ['data_source_limit_pattern']],
            self::STAND_INS,
        );
        // The configured RRA folder is a link, and the folder it names holds a link that leaves it.
        rmdir(self::$candidate . '/rra');
        mkdir(self::$candidate . '/actual', 0700);
        symlink(self::$candidate . '/actual', self::$candidate . '/rra');
        symlink(self::$candidate, self::$candidate . '/actual/escape');
    }

    protected function setUp(): void
    {
        $this->createSqliteDatabase(self::SCHEMA);
    }

    /** @return iterable<string, array{string, string}> minimum, maximum */
    public static function limits(): iterable
    {
        yield 'numbers' => ['-2.5', '1e9'];
        yield 'an interface speed' => ['-2.5', '|query_ifHighSpeed|'];
        yield 'unknown' => ['U', 'U'];
    }

    #[DataProvider('limits')]
    public function testValidLimitsAreStoredAsTyped(string $minimum, string $maximum): void
    {
        [$status, $answer] = $this->save(5, ['rrd_fields' => [71 => ['rrd_minimum' => $minimum, 'rrd_maximum' => $maximum]]]);

        self::assertSame([0, 'ok', true], [$status, $answer['status'], $answer['result']['changed'] ?? null], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(
            [['id' => '71', 'rrd_minimum' => $minimum, 'rrd_maximum' => $maximum], ['id' => '72', 'rrd_minimum' => '0', 'rrd_maximum' => '100']],
            $this->rows('SELECT id, rrd_minimum, rrd_maximum FROM data_template_rrd WHERE local_data_id = 5 ORDER BY id'),
        );
    }

    /** @return iterable<string, array{string, string}> field, value */
    public static function refusedLimits(): iterable
    {
        yield 'text after the minimum' => ['rrd_minimum', '5 x'];
        yield 'a separator in the minimum' => ['rrd_minimum', '0;x'];
        yield 'an interface speed as the minimum' => ['rrd_minimum', '|query_ifSpeed|'];
        yield 'a line end after the minimum' => ['rrd_minimum', "5\n"];
        yield 'text after the maximum' => ['rrd_maximum', '100 x'];
        yield 'another query field as the maximum' => ['rrd_maximum', '|query_ifName|'];
    }

    #[DataProvider('refusedLimits')]
    public function testARefusedLimitStoresNothingOfTheSave(string $field, string $value): void
    {
        // Item 71 is valid and comes first: the save is taken whole or not at all.
        $this->assertRefused(5, ['rrd_fields' => [71 => ['rrd_maximum' => '200'], 72 => [$field => $value]]], 'rejected', 'rrd_72_' . $field);
        $new = ['untemplated' => true, 'source_fields' => ['name' => 'New', 'data_source_profile_id' => 1], 'rrd_fields' => [0 => [$field => $value]]];
        $this->assertRefused(0, $new, 'rejected', 'rrd_0_' . $field);
    }

    public function testAnItemOfAnotherDataSourceIsNotSaved(): void
    {
        $this->assertRefused(5, ['rrd_fields' => [71 => ['rrd_maximum' => '200'], 81 => ['rrd_maximum' => '200']]], 'rejected', null);
    }

    public function testACustomValueIsStoredOnlyForAnInputFieldOfTheDataSource(): void
    {
        $value = ['submitted' => true, 'value' => "it's"];
        [$status, $answer] = $this->save(5, ['custom_values' => [31 => $value, 32 => $value, 33 => $value, 99 => $value]]);

        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(
            [
                ['data_input_field_id' => '31', 'data_template_data_id' => '50', 't_value' => '', 'value' => "it's"],
                ['data_input_field_id' => '31', 'data_template_data_id' => '60', 't_value' => '', 'value' => 'other'],
            ],
            $this->rows('SELECT * FROM data_input_data ORDER BY data_template_data_id'),
        );
    }

    /** @return iterable<string, array{int, int, bool}> stored device, chosen device, allowed */
    public static function devices(): iterable
    {
        yield 'none, though device 8 is refused' => [0, 0, true];
        yield 'a device the user may use' => [0, 7, true];
        yield 'a refused device' => [0, 8, false];
        yield 'a missing device' => [0, 99, false];
        yield 'a negative device' => [0, -1, false];
        yield 'away from a refused device' => [8, 0, false];
        yield 'staying on a refused device' => [8, 8, false];
    }

    #[DataProvider('devices')]
    public function testBothTheStoredAndTheChosenDeviceMustBeAllowed(int $stored, int $chosen, bool $allowed): void
    {
        $this->db->exec("UPDATE data_local SET host_id = $stored WHERE id = 5");
        if (!$allowed) {
            $this->assertRefused(5, ['host_id' => $chosen], 'denied', null);

            return;
        }
        [$status, $answer] = $this->save(5, ['host_id' => $chosen]);

        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([['host_id' => (string) $chosen, 'name' => 'After']], $this->rows('SELECT host_id, name FROM data_local INNER JOIN data_template_data ON local_data_id = data_local.id WHERE data_local.id = 5'));
    }

    public function testANewDataSourceNeedsNeitherADeviceNorATemplate(): void
    {
        [$status, $answer] = $this->save(0, ['untemplated' => true, 'source_fields' => ['name' => 'New', 'data_source_path' => 'new.rrd', 'data_source_profile_id' => 1]]);

        self::assertSame([0, 'ok', 7], [$status, $answer['status'], $answer['result']['id'] ?? null], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(
            [['host_id' => '0', 'name' => 'New', 'data_source_path' => 'new.rrd', 'data_source_name' => 'ds', 'rrd_minimum' => '0', 'rrd_maximum' => '100']],
            $this->rows('SELECT dl.host_id, dtd.name, dtd.data_source_path, dtr.data_source_name, dtr.rrd_minimum, dtr.rrd_maximum FROM data_local dl
                INNER JOIN data_template_data dtd ON dtd.local_data_id = dl.id INNER JOIN data_template_rrd dtr ON dtr.local_data_id = dl.id WHERE dl.id = 7'),
        );
    }

    /** @return iterable<string, array{string, bool}> path, with {root} for the configured RRA folder, {real} for the folder it links to and {outside} for the one above */
    public static function paths(): iterable
    {
        yield 'configured root' => ['{root}/new.rrd', true];
        yield 'canonical root' => ['{real}/new.rrd', true];
        yield 'placeholder' => ['<path_rra>/new.rrd', true];
        yield 'nested missing folder' => ['<path_rra>/missing/sub/new.rrd', true];
        yield 'bare filename' => ['new.rrd', true];
        yield 'outside absolute' => ['{outside}/new.rrd', false];
        yield 'another folder' => ['/fixture/new.rrd', false];
        yield 'NUL byte' => ["<path_rra>/new\0.rrd", false];
        yield 'backslash' => ['<path_rra>/new\\.rrd', false];
        yield 'embedded placeholder' => ['prefix<path_rra>/new.rrd', false];
        yield 'bare placeholder' => ['<path_rra>', false];
        yield 'repeated placeholder' => ['<path_rra>/<path_rra>/new.rrd', false];
        yield 'parent traversal' => ['<path_rra>/../new.rrd', false];
        yield 'escaping symlink' => ['<path_rra>/escape/new.rrd', false];
    }

    #[DataProvider('paths')]
    public function testAnRrdPathStaysInsideTheConfiguredFolder(string $path, bool $allowed): void
    {
        $path = strtr($path, ['{root}' => self::$candidate . '/rra', '{real}' => self::$candidate . '/actual', '{outside}' => self::$candidate]);
        if (!$allowed) {
            $this->assertRefused(5, ['source_fields' => ['data_source_path' => $path]], 'rejected', 'ds_data_source_path');

            return;
        }
        [$status, $answer] = $this->save(5, ['source_fields' => ['data_source_path' => $path]]);

        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([['data_source_path' => $path]], $this->rows('SELECT data_source_path FROM data_template_data WHERE id = 50'));
    }

    /** @param array<string, mixed> $settings */
    private function assertRefused(int $source, array $settings, string $refusal, ?string $field): void
    {
        $before = $this->state();
        [$status, $answer] = $this->save($source, $settings);

        self::assertSame([1, $refusal, $field], [$status, $answer['status'], $answer['result']['field'] ?? null], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->state());
    }

    /**
     * A save that names the data source "After" and changes what $settings says.
     *
     * @param array<string, mixed> $settings
     * @return array{int, array<string, mixed>}
     */
    private function save(int $source, array $settings): array
    {
        $settings += ['host_id' => 0, 'data_template_id' => 0];
        $settings['source_fields'] = ($settings['source_fields'] ?? []) + ['name' => 'After'];

        return $this->runWorker('bin/legacy-data-source-editor.php', 'KADUPUL_DATA_SOURCE_RESULT', 9, 'save', ['settings' => $settings, 'revision' => $source === 0 ? '' : $this->revision($source)], $source);
    }

    /** What the editor was given for the data source, computed as the worker does. */
    private function revision(int $source): string
    {
        $data = array_map(strval(...), $this->rows("SELECT * FROM data_template_data WHERE local_data_id = $source")[0]);

        return DataSourceEdit::revision([
            'local' => array_map(strval(...), $this->rows("SELECT id, host_id, data_template_id, snmp_query_id, snmp_index, orphan FROM data_local WHERE id = $source")[0]),
            'data' => $data,
            'rrds' => array_map(static fn(array $row): array => array_map(strval(...), $row), $this->rows("SELECT * FROM data_template_rrd WHERE local_data_id = $source ORDER BY data_source_name, id")),
            'custom' => array_column($this->rows("SELECT data_input_field_id, value FROM data_input_data WHERE data_template_data_id = {$data['id']} ORDER BY data_input_field_id"), 'value', 'data_input_field_id'),
        ]);
    }

    /** @return array<string, list<array<string, ?string>>> */
    private function state(): array
    {
        $state = [];
        foreach (['data_local', 'data_template_data', 'data_template_rrd', 'data_input_data'] as $table) {
            $state[$table] = $this->rows("SELECT * FROM $table ORDER BY 1, 2");
        }

        return $state;
    }
}
