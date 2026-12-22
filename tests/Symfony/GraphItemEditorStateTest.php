<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\GraphItemEditorState;
use Kadupul\Graphing\Domain\GraphRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraphItemEditorStateTest extends TestCase
{
    public function testANewItemStartsFromTheLegacyDefaults(): void
    {
        $state = GraphItemEditorState::fromArray(['graph_id' => '7', 'devices' => [3 => 'Core', '-1' => 'Any', 'x' => 'dropped', 4 => ['dropped']], 'colors' => 'x', 'values' => ['alpha' => null, 0 => 'dropped']]);
        self::assertSame([7, 0, '', ''], [$state->graphId, $state->itemId, $state->graphTitle, $state->revision]);
        self::assertSame([[3 => 'Core', -1 => 'Any'], [], []], [$state->devices, $state->colors, $state->values]);
        self::assertSame(['host_id' => -1, 'data_template_id' => -1, 'task_item_id' => 0, 'graph_type_id' => 4, 'color_id' => 0, 'alpha' => 'FF', 'consolidation_function_id' => 1, 'cdef_id' => 0, 'vdef_id' => 0, 'shift' => false,
            'value' => '', 'gprint_id' => 2, 'textalign' => '', 'text_format' => '', 'hard_return' => false, 'line_width' => '1.00', 'dashes' => '', 'dash_offset' => '', 'revision' => ''], $state->formData());
    }

    public function testAStoredItemIsShownAndPostedBackUnchanged(): void
    {
        $values = ['task_item_id' => 70, 'graph_type_id' => 20, 'color_id' => 9, 'alpha' => '7f', 'consolidation_function_id' => 3, 'cdef_id' => 4, 'vdef_id' => 5, 'shift' => 'on', 'value' => '-3600', 'gprint_id' => 6,
            'textalign' => 'left', 'text_format' => 'In', 'hard_return' => 'on', 'line_width' => '2.50', 'dashes' => '5,3.5', 'dash_offset' => '4'];
        $state = GraphItemEditorState::fromArray(['graph_id' => 7, 'item_id' => 11, 'host_filter' => 3, 'data_template_filter' => 0, 'values' => $values, 'revision' => 'r']);
        self::assertSame([3, 0], [$state->hostFilter, $state->dataTemplateFilter]);
        self::assertSame(array_replace($values, ['alpha' => '7F']), $state->payload($state->formData()));
    }

    public function testMissingChoicesFallBackAndADecimalCommaIsAPoint(): void
    {
        $state = GraphItemEditorState::fromArray([]);
        self::assertSame(['task_item_id' => 0, 'graph_type_id' => 4, 'color_id' => 0, 'alpha' => 'FF', 'consolidation_function_id' => 1, 'cdef_id' => 0, 'vdef_id' => 0, 'shift' => '', 'value' => '', 'gprint_id' => 0,
            'textalign' => '', 'text_format' => '', 'hard_return' => '', 'line_width' => '1.00', 'dashes' => '', 'dash_offset' => ''], $state->payload(['task_item_id' => '70', 'line_width' => '']));
        self::assertSame('99.99', $state->payload(['graph_type_id' => 20, 'line_width' => '99,99'])['line_width']);
    }

    /** @return iterable<string, array{array<string, mixed>, string, 2?: array<string, int>}> */
    public static function refusedItems(): iterable
    {
        yield 'an opacity that is no byte' => [['alpha' => 'G0'], 'Enter a valid value.'];
        yield 'a longer opacity' => [['alpha' => 'FFF'], 'Enter at most %count% characters.', ['%count%' => 2]];
        yield 'a value with a line break' => [['value' => "1\n"], 'Enter single-line text.'];
        yield 'an alignment that is not offered' => [['textalign' => 'middle'], 'Choose one of the offered values.'];
        yield 'a legend beyond the column' => [['text_format' => str_repeat('é', 256)], 'Enter at most %count% characters.', ['%count%' => 255]];
        yield 'a width that is no number' => [['line_width' => '1px'], 'Enter a valid value.'];
        yield 'a stacked line without a width' => [['line_width' => '0', 'graph_type_id' => 20], 'Enter a valid value.'];
        yield 'a stacked line with two points' => [['line_width' => '1.2.3', 'graph_type_id' => 20], 'Enter a valid value.'];
        yield 'dashes that are no list' => [['dashes' => '5,,3'], 'Enter a valid value.'];
        yield 'a dash offset that is no number' => [['dash_offset' => '-1'], 'Enter a valid value.'];
    }

    /**
     * @param array<string, mixed> $change
     * @param array<string, int> $parameters
     */
    #[DataProvider('refusedItems')]
    public function testAnItemRrdtoolOrItsColumnsCannotTakeIsRefusedAtItsField(array $change, string $message, array $parameters = []): void
    {
        $state = GraphItemEditorState::fromArray([]);
        try {
            $state->payload($change + $state->formData());
            self::fail('The item was accepted.');
        } catch (GraphRejected $error) {
            self::assertSame([$message, array_key_first($change), $parameters], [$error->getMessage(), $error->field, $error->parameters]);
        }
    }
}
