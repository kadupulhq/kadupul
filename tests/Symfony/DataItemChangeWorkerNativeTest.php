<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Adds and removes an item of a data source and of a data template through the
 * unchanged bin/legacy-data-source-editor.php and
 * bin/legacy-data-template-editor.php. A refused change stores nothing.
 */
final class DataItemChangeWorkerNativeTest extends TestCase
{
    use NativeWorkerCandidate;

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('data-item-change', 'bin/legacy-data-source-editor.php');
    }

    protected function setUp(): void
    {
        $this->createSchema('kadupul_graph_editor_');
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (9, 'operator', '', 0, 'Operator', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 3), (9, 11);
            INSERT INTO data_template (id, hash, name) VALUES (3, '33333333333333333333333333333333', 'Source');
            INSERT INTO data_template_data (id, local_data_id, data_template_id, name, name_cache, data_input_id) VALUES (3, 0, 3, 'Source', 'Source', 0);
            INSERT INTO data_template_rrd (id, hash, local_data_id, data_template_id, data_source_name) VALUES (601, '', 0, 3, 'ds');
            INSERT INTO data_local (id, host_id, data_template_id, snmp_query_id, snmp_index) VALUES (40, 0, 0, 0, ''), (41, 0, 3, 0, '');
            INSERT INTO data_template_data (id, local_data_id, data_template_id, name, name_cache, data_input_id) VALUES (40, 40, 0, 'Plain', 'Plain', 0), (41, 41, 3, 'Templated', 'Templated', 0);
            INSERT INTO data_template_rrd (id, hash, local_data_id, data_template_id, data_source_name) VALUES (640, '', 40, 0, 'first')");
    }

    /** @return iterable<string, array{string, string, int, string}> worker, marker, id, item column */
    public static function itemOwners(): iterable
    {
        yield 'data source' => ['bin/legacy-data-source-editor.php', 'KADUPUL_DATA_SOURCE_RESULT', 40, 'local_data_id = 40'];
        // The template is used by data source 41, so it is removed first.
        yield 'data template' => ['bin/legacy-data-template-editor.php', 'KADUPUL_DATA_TEMPLATE_RESULT', 3, 'data_template_id = 3 AND local_data_id = 0'];
    }

    #[DataProvider('itemOwners')]
    public function testAnItemIsAddedAndRemovedOnlyAtTheCurrentRevision(string $worker, string $marker, int $id, string $owned): void
    {
        $this->db->exec('DELETE FROM data_template_data WHERE local_data_id = 41; DELETE FROM data_local WHERE id = 41');
        $count = fn(): int => (int) $this->db->query("SELECT COUNT(*) FROM data_template_rrd WHERE $owned")->fetchColumn();
        $run = fn(string $action, array $payload, int $target): array => $this->runWorker($worker, $marker, 9, $action, $payload, $target);
        $remove = $id === 40 ? 'rrd_id' : 'item';

        foreach (['rrd_add', 'rrd_remove'] as $action) {
            [$status, $answer] = $run($action, ['revision' => str_repeat('0', 64), $remove => 601], $id);
            self::assertSame([1, 'conflict'], [$status, $answer['status']], $action . ' ' . json_encode($answer, JSON_THROW_ON_ERROR));
            [$status, $answer] = $run($action, ['revision' => str_repeat('0', 64), $remove => 601], 999);
            self::assertSame([1, 'not_found'], [$status, $answer['status']], $action . ' ' . json_encode($answer, JSON_THROW_ON_ERROR));
        }
        self::assertSame(1, $count());

        $revision = $run('find', [], $id)[1]['result']['revision'];
        [$status, $answer] = $run('rrd_add', ['revision' => $revision], $id);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(2, $count());
        $added = $answer['result']['rrd_id'];

        $revision = $run('find', [], $id)[1]['result']['revision'];
        [$status, $answer] = $run('rrd_remove', ['revision' => $revision, $remove => $added], $id);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(1, $count());
    }

    public function testATemplatedDataSourceAndATemplateInUseKeepTheirItems(): void
    {
        $before = $this->db->query('SELECT * FROM data_template_rrd ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        [, $answer] = $this->runWorker('bin/legacy-data-source-editor.php', 'KADUPUL_DATA_SOURCE_RESULT', 9, 'rrd_add', ['revision' => 'stale'], 41);
        self::assertSame(['rejected', 'Templated Data Sources inherit items from their Data Template.'], [$answer['status'], $answer['result']['message']]);

        $revision = $this->runWorker('bin/legacy-data-template-editor.php', 'KADUPUL_DATA_TEMPLATE_RESULT', 9, 'find', [], 3)[1]['result']['revision'];
        [, $answer] = $this->runWorker('bin/legacy-data-template-editor.php', 'KADUPUL_DATA_TEMPLATE_RESULT', 9, 'rrd_add', ['revision' => $revision], 3);
        self::assertSame(['invalid', 'Data Templates in use cannot add Data Source Items.'], [$answer['status'], $answer['result']['message']]);
        self::assertSame($before, $this->db->query('SELECT * FROM data_template_rrd ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC));
    }
}
