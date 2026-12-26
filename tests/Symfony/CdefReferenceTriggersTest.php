<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CdefReferenceTriggers;

use Kadupul\Platform\Infrastructure\Legacy\CdefReferenceTriggers;

test('every primary owner target and cache write has both guards', function (): void {
    $definitions = CdefReferenceTriggers::definitions();
    expect($definitions)->toHaveCount(10);
    foreach (['graph_templates_item', 'aggregate_graph_templates_item', 'aggregate_graphs_graph_item', 'cdef_items'] as $table) {
        foreach (['INSERT', 'UPDATE'] as $event) {
            $definition = $definitions['kadupul_cdef_' . $table . '_' . strtolower($event)];
            expect($definition['table'])->toBe($table)
                ->and($definition['event'])->toBe($event)
                ->and($definition['body'])->toContain('LOCK IN SHARE MODE')
                ->toContain("SIGNAL SQLSTATE '45000'");
        }
    }
});

test('target and owner locks have canonical sorted identities', function (): void {
    $body = CdefReferenceTriggers::definitions()['kadupul_cdef_cdef_items_insert']['body'];
    expect($body)->toContain('LEAST(NEW.cdef_id')
        ->toContain('GREATEST(NEW.cdef_id')
        ->toContain('BINARY NEW.value <> BINARY CAST')
        ->toContain('16777215')
        ->and(strpos($body, 'WHERE id = first_id'))->toBeLessThan(strpos($body, 'WHERE id = second_id'));
});

test('delete checks every incoming reference using current reads', function (): void {
    $body = CdefReferenceTriggers::definitions()['kadupul_cdef_cdef_delete']['body'];
    foreach (['cdef_items', 'graph_templates_item', 'aggregate_graph_templates_item', 'aggregate_graphs_graph_item'] as $table) {
        expect($body)->toContain("FROM `$table`");
    }
    expect(substr_count($body, 'LOCK IN SHARE MODE'))->toBe(4)
        ->and($body)->toContain('type = 5 AND BINARY value = BINARY CAST(OLD.id AS CHAR)');
});

test('plans are bound to before row events and do not change privileges', function (): void {
    foreach (CdefReferenceTriggers::createStatements() as $name => $sql) {
        expect(strlen($name))->toBeLessThanOrEqual(64)
            ->and($sql)->toStartWith("CREATE TRIGGER `$name` BEFORE ")
            ->toContain(' FOR EACH ROW')
            ->not->toContain('DEFINER')
            ->not->toContain('SET GLOBAL')
            ->not->toContain('GRANT ');
    }
});
