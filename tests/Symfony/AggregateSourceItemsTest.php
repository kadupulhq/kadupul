<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\TestCase;

use function Kadupul\LegacyWorker\aggregate_source_items;

require_once __DIR__ . '/../../bin/worker-graph-parameters.php';

/** The graph template items both aggregate editors list: what each is called and which are always skipped. */
final class AggregateSourceItemsTest extends TestCase
{
    public function testEachItemIsNamedByItsTypeAndTheOverriddenTypeIsShown(): void
    {
        $db = new \PDO('sqlite::memory:', options: [\PDO::ATTR_STRINGIFY_FETCHES => true]);
        $db->exec("CREATE TABLE colors (id INTEGER, hex TEXT); INSERT INTO colors VALUES (1, 'FF0000');
            CREATE TABLE graph_templates_item (id INTEGER, local_graph_id INTEGER, graph_template_id INTEGER, sequence INTEGER, text_format TEXT, value TEXT, hard_return TEXT, graph_type_id INTEGER, consolidation_function_id INTEGER, color_id INTEGER);
            INSERT INTO graph_templates_item VALUES
                (1, 0, 5, 1, 'In', '', 'on', 4, 1, 1),
                (2, 0, 5, 2, '', '42', '', 2, 0, 0),
                (3, 0, 5, 3, '', '|sum:bits:current|', '', 2, 0, 0),
                (4, 0, 5, 4, '', '7', '', 3, 0, 0),
                (5, 0, 5, 5, '', '', '', 1, 0, 0),
                (6, 0, 5, 6, 'Note', '', '', 1, 0, 0),
                (7, 0, 5, 7, 'left', '', '', 40, 0, 0),
                (8, 0, 5, 8, 'spike', '', '', 30, 0, 0),
                (9, 9, 5, 9, 'a graph copy', '', '', 4, 1, 1),
                (10, 0, 6, 10, 'another template', '', '', 4, 1, 1)");
        $types = [1 => 'COMMENT', 2 => 'HRULE', 3 => 'VRULE', 4 => 'LINE1', 5 => 'AREA', 30 => 'TICK', 40 => 'TEXTALIGN'];
        $stored = [1 => ['t_graph_type_id' => 'on', 'graph_type_id' => '5', 'color_template' => '3'],
            2 => ['t_graph_type_id' => '', 'graph_type_id' => '5', 'color_template' => '0']];

        $items = aggregate_source_items($db, 5, $stored, $types, [1 => 'AVERAGE']);

        self::assertSame(['id' => 1, 'title' => 'In', 'type' => 'AREA', 'consolidation' => 'AVERAGE', 'color' => 'FF0000', 'hard_return' => true, 'forced' => false, 'color_template' => 3], $items[0]);
        self::assertSame(
            [['HRULE: 42', 'HRULE', true], ['HRULE: |sum:bits:current|', 'HRULE', false], ['VRULE: 7', 'VRULE', true], ['COMMENT: ', 'COMMENT', true],
                ['COMMENT: Note', 'COMMENT', false], ['TEXTALIGN: ', 'TEXTALIGN', false], ['(): spike', 'TICK', false]],
            array_map(static fn(array $item): array => [$item['title'], $item['type'], $item['forced']], array_slice($items, 1)),
        );
        self::assertSame([], aggregate_source_items($db, 7, [], $types, []));
    }
}
