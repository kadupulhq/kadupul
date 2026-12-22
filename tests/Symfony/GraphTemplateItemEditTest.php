<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\GraphTemplateItemEdit;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraphTemplateItemEditTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function data(): array
    {
        return ['graph_type_id' => '20', 'task_item_id' => '4294967295', 'color_id' => '', 'alpha' => '7f', 'consolidation_function_id' => 1, 'cdef_id' => 0, 'vdef_id' => 0, 'shift' => true, 'value' => '-1.5e3',
            'gprint_id' => 2, 'textalign' => 'left', 'text_format' => 'In', 'hard_return' => true, 'line_width' => '1,5', 'dashes' => '5,3.5', 'dash_offset' => '4'];
    }

    public function testAnItemIsNormalizedAndRoundTripsThroughThePayload(): void
    {
        $edit = GraphTemplateItemEdit::fromArray(self::data());
        // A select that was left empty is no record, and a decimal comma is a decimal point.
        self::assertSame(array_replace(self::data(), ['graph_type_id' => 20, 'task_item_id' => 4294967295, 'color_id' => 0, 'alpha' => '7F', 'line_width' => '1.5']), $edit->toArray());
        self::assertEquals($edit, GraphTemplateItemEdit::fromArray($edit->toArray()));
    }

    /** @return iterable<string, array{int, string, string}> graph type, posted width, stored width */
    public static function widths(): iterable
    {
        yield 'LINE1' => [4, '9', '1.00'];
        yield 'LINE2' => [5, '9', '2.00'];
        yield 'LINE3' => [6, '9', '3.00'];
        yield 'LINE:STACK' => [20, '99.99', '99.99'];
        yield 'LINE:STACK without a width' => [20, '', '1.00'];
        yield 'AREA' => [7, '9', '0.00'];
    }

    #[DataProvider('widths')]
    public function testTheTypeOfALineDecidesItsWidth(int $type, string $posted, string $stored): void
    {
        self::assertSame($stored, GraphTemplateItemEdit::fromArray(['graph_type_id' => $type, 'line_width' => $posted])->lineWidth);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, 3?: array<string, string>}> */
    public static function refusedItems(): iterable
    {
        yield 'no graph type' => [['graph_type_id' => null], 'Choose one of the offered values.', 'graph_type_id'];
        yield 'a graph type of another type' => [['graph_type_id' => 4.0], 'Choose one of the offered values.', 'graph_type_id'];
        yield 'a graph type beyond the column' => [['graph_type_id' => 256], 'Choose one of the offered values.', 'graph_type_id'];
        yield 'an empty graph type' => [['graph_type_id' => ''], 'Choose one of the offered values.', 'graph_type_id'];
        yield 'a signed id' => [['color_id' => '-1'], 'Choose one of the offered values.', 'color_id'];
        yield 'an id beyond the column' => [['cdef_id' => '16777216'], 'Choose one of the offered values.', 'cdef_id'];
        yield 'an opacity that is no byte' => [['alpha' => 'F'], 'Enter a valid value.', 'alpha'];
        yield 'a shift that is no number' => [['value' => 'an hour'], 'Enter a valid value.', 'value'];
        yield 'a tick that is no number' => [['graph_type_id' => 30, 'shift' => false, 'value' => 'x'], 'Enter a valid value.', 'value'];
        yield 'an alignment that is no word' => [['textalign' => 'left;'], 'Choose one of the offered values.', 'textalign'];
        yield 'a width that is no number' => [['line_width' => '1px'], 'Enter a valid value.', 'line_width'];
        yield 'a width of nothing' => [['line_width' => '0'], 'Enter a valid value.', 'line_width'];
        yield 'a width with two points' => [['line_width' => '1.2.3'], 'Enter a valid value.', 'line_width'];
        yield 'dashes that are no list' => [['dashes' => '5,'], 'Enter a valid value.', 'dashes'];
        yield 'a dash offset that is no number' => [['dash_offset' => '-1'], 'Enter a valid value.', 'dash_offset'];
        yield 'a legend of another type' => [['text_format' => ['In']], 'Enter single-line text.', 'text_format'];
        yield 'a legend with a line break' => [['text_format' => "In\n"], 'Enter single-line text.', 'text_format'];
        yield 'a legend that is not UTF-8' => [['text_format' => "In\xff"], 'Enter single-line text.', 'text_format'];
        yield 'a legend beyond the column' => [['text_format' => str_repeat('é', 256)], 'Enter at most %count% characters.', 'text_format', ['%count%' => '255']];
    }

    /**
     * @param array<string, mixed> $change
     * @param array<string, string> $parameters
     */
    #[DataProvider('refusedItems')]
    public function testAnItemRrdtoolOrItsColumnsCannotTakeIsRefusedAtItsField(array $change, string $message, string $field, array $parameters = []): void
    {
        try {
            GraphTemplateItemEdit::fromArray($change + self::data());
            self::fail('The item was accepted.');
        } catch (GraphTemplateRejected $error) {
            self::assertSame([$message, $field, $parameters], [$error->getMessage(), $error->field, $error->parameters]);
        }
    }

    public function testTextIsOnlyANumberWhereItIsDrawnAsOne(): void
    {
        self::assertSame('|host_description|', GraphTemplateItemEdit::fromArray(['graph_type_id' => 1, 'value' => '|host_description|'])->value);
        self::assertSame('5e', GraphTemplateItemEdit::fromArray(['graph_type_id' => 4, 'value' => '5e'])->value);
        self::assertSame(str_repeat('é', 255), GraphTemplateItemEdit::fromArray(['graph_type_id' => 1, 'text_format' => str_repeat('é', 255)])->textFormat);
    }
}
