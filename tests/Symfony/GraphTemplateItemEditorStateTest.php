<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\GraphTemplateItemEditorState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraphTemplateItemEditorStateTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function snapshot(): array
    {
        $choices = array_fill_keys(['data_templates', 'data_sources', 'colors', 'alphas', 'graph_types', 'cdefs', 'vdefs', 'textaligns'], ['' => 'None']);

        return ['template' => ['id' => 7, 'name' => 'Traffic'], 'data_template_id' => 4, 'default_task_item_id' => 70, 'items_revision' => 'r',
            'item' => ['id' => 11, 'graph_type_id' => 20, 'task_item_id' => 71, 'color_id' => 9, 'alpha' => '7F', 'consolidation_function_id' => 3, 'cdef_id' => 5, 'vdef_id' => 6, 'shift' => true, 'value' => '-3600', 'gprint_id' => 8,
                'textalign' => 'left', 'text_format' => 'In', 'hard_return' => true, 'line_width' => '2.50', 'dashes' => '5,3', 'dash_offset' => '4'],
            'choices' => $choices + ['gprints' => [2 => 'Normal', 3 => 'Exact'], 'consolidation_functions' => [1 => 'AVERAGE', 3 => 'MAX']]];
    }

    public function testAStoredItemIsShownAndPostedBackUnchanged(): void
    {
        $state = GraphTemplateItemEditorState::fromArray(self::snapshot());
        $data = $state->formData();
        self::assertSame(['4', '20', '71', '3', '8', 'r'], [$data['data_template_id'], $data['graph_type_id'], $data['task_item_id'], $data['consolidation_function_id'], $data['gprint_id'], $data['revision']]);
        self::assertSame(array_diff_key(self::snapshot()['item'], ['id' => 1]), $state->edit($data)->toArray());
    }

    public function testANewItemStartsFromTheDefaultsThatAreOffered(): void
    {
        $new = ['item' => null] + self::snapshot();
        self::assertSame(['data_template_id' => '4', 'graph_type_id' => '4', 'task_item_id' => '70', 'color_id' => '0', 'alpha' => 'FF', 'consolidation_function_id' => '1', 'cdef_id' => '0', 'vdef_id' => '0', 'shift' => false,
            'value' => '', 'gprint_id' => '2', 'textalign' => '', 'text_format' => '', 'hard_return' => false, 'line_width' => '1.00', 'dashes' => '', 'dash_offset' => '', 'revision' => 'r'], GraphTemplateItemEditorState::fromArray($new)->formData());
        foreach ([[[3 => 'Exact'], [4 => 'LAST'], '3', '4'], [[], [], '0', '0']] as [$gprints, $functions, $gprint, $function]) {
            $data = GraphTemplateItemEditorState::fromArray(['choices' => ['gprints' => $gprints, 'consolidation_functions' => $functions] + $new['choices']] + $new)->formData();
            self::assertSame([$gprint, $function], [$data['gprint_id'], $data['consolidation_function_id']]);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function malformedSnapshots(): iterable
    {
        $snapshot = self::snapshot();
        foreach (array_diff_key($snapshot, ['item' => 1]) as $field => $value) {
            yield "no $field" => [array_diff_key($snapshot, [$field => 1]), 'The graph template item snapshot is malformed.'];
        }
        yield 'a template without a name' => [['template' => ['id' => 7]] + $snapshot, 'The graph template item snapshot is malformed.'];
        yield 'an item without an id' => [['item' => ['alpha' => 'FF']] + $snapshot, 'The graph template item snapshot is malformed.'];
        yield 'an item that is a list' => [['item' => ['id' => 11, 0 => 'x']] + $snapshot, 'Invalid graph template item field.'];
        yield 'an item field of another type' => [['item' => ['id' => 11, 'alpha' => null]] + $snapshot, 'Invalid graph template item field.'];
        yield 'no alignments' => [['choices' => array_diff_key($snapshot['choices'], ['textaligns' => 1])] + $snapshot, 'Missing choice group textaligns.'];
        yield 'a choice without a label' => [['choices' => ['colors' => [1 => 5]] + $snapshot['choices']] + $snapshot, 'Invalid choice in colors.'];
    }

    /** @param array<string, mixed> $snapshot */
    #[DataProvider('malformedSnapshots')]
    public function testAnythingButTheWorkersShapeIsRefused(array $snapshot, string $message): void
    {
        $this->expectExceptionObject(new \UnexpectedValueException($message));
        GraphTemplateItemEditorState::fromArray($snapshot);
    }
}
