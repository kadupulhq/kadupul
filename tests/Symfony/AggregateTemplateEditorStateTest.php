<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\AggregateTemplateEditorState;
use Kadupul\Graphing\Domain\AggregateTemplateField;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The worker's snapshot as the page reads it, and the way a submitted form becomes an edit. */
final class AggregateTemplateEditorStateTest extends TestCase
{
    private const string REVISION = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    public function testTheFirstStepHasOnlyTheGraphTemplatesToChooseFrom(): void
    {
        $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(0, 0, ''));
        self::assertNull($state->template);
        self::assertNull($state->graphTemplate);
        self::assertSame([['id' => 5, 'name' => 'Traffic <b>'], ['id' => 6, 'name' => 'Traffic <b>']], $state->graphTemplates);
        self::assertSame([[], [], []], [$state->fields, $state->items, $state->colorTemplates]);
        // Nothing is chosen, so there is nothing to save.
        $this->expectException(AggregateTemplateRejected::class);
        $this->expectExceptionMessage('Choose a graph template.');
        $state->edit([]);
    }

    public function testANewTemplateStartsFromTheWorkersDefaults(): void
    {
        $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(0, 5, ''));
        $data = $state->formData();
        self::assertSame(['', '', false, '', ''], [$data['name'], $data['gprint_prefix'], $data['gprint_format'], $data['total_prefix'], $data['revision']]);
        self::assertSame(['8', '1', '1', '1'], [$data['graph_type'], $data['total'], $data['total_type'], $data['order_type']]);
        self::assertSame(['override' => false, 'value' => '150'], $data['parameters']['height']);
        self::assertSame(['color_template' => null, 'skip' => false, 'total' => true], $data['items'][11]);
        self::assertSame(8, $state->setting('graph_type'));
    }

    public function testAnExistingTemplateIsShownAsStored(): void
    {
        $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(3, 0, self::REVISION));
        $data = $state->formData();
        self::assertSame(['Edge <i>', 'pfx', true, 'Sum', self::REVISION, '4'], [$data['name'], $data['gprint_prefix'], $data['gprint_format'], $data['total_prefix'], $data['revision'], $data['graph_type']]);
        self::assertSame(['override' => true, 'value' => '99'], $data['parameters']['height']);
        self::assertSame(4, $state->setting('graph_type'));
        self::assertSame(2, $state->graphs);
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>}> */
    public static function malformedSnapshots(): iterable
    {
        yield 'no revision' => [static fn(array $s): array => array_diff_key($s, ['revision' => 1])];
        yield 'graphs not a number' => [static fn(array $s): array => ['graphs' => '2'] + $s];
        yield 'template not a list' => [static fn(array $s): array => ['template' => 'x'] + $s];
        yield 'template without a name' => [static fn(array $s): array => ['template' => ['id' => 3]] + $s];
        yield 'graph template not a list' => [static fn(array $s): array => ['graph_template' => 'x'] + $s];
        yield 'graph template without a name' => [static fn(array $s): array => ['graph_template' => ['id' => 5]] + $s];
        yield 'graph templates malformed' => [static fn(array $s): array => ['graph_templates' => [['id' => 'x']]] + $s];
        yield 'no choices' => [static fn(array $s): array => array_diff_key($s, ['choices' => 1])];
        yield 'choice malformed' => [static fn(array $s): array => ['choices' => ['graph_type' => [['value' => 0]]] + $s['choices']] + $s];
        yield 'default not a number' => [static fn(array $s): array => ['defaults' => ['total' => 'x'] + $s['defaults']] + $s];
        yield 'no fields' => [static fn(array $s): array => array_diff_key($s, ['fields' => 1])];
        yield 'field not a list' => [static fn(array $s): array => ['fields' => ['x']] + $s];
        yield 'field malformed' => [static fn(array $s): array => ['fields' => [['name' => 'height']]] + $s];
        yield 'items malformed' => [static fn(array $s): array => ['items' => [['id' => 11]]] + $s];
        yield 'item not a list' => [static fn(array $s): array => ['items' => ['x']] + $s];
        yield 'no helpers' => [static fn(array $s): array => ['helpers' => 1] + $s];
        yield 'color templates malformed' => [static fn(array $s): array => ['color_templates' => [['id' => 'x', 'name' => 'y']]] + $s];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $break */
    #[DataProvider('malformedSnapshots')]
    public function testAnythingButTheWorkersShapeIsRefused(callable $break): void
    {
        $this->expectException(\UnexpectedValueException::class);
        AggregateTemplateEditorState::fromArray($break(AggregateTemplateSnapshot::find(3, 0, self::REVISION)));
    }

    public function testASubmittedFormBecomesTheEditTheWorkerSaves(): void
    {
        $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(3, 0, self::REVISION));
        $data = $state->formData();
        $data['name'] = '  Edge  ';
        $data['parameters']['width'] = ['override' => true, 'value' => '640'];
        $data['parameters']['vertical_label'] = ['override' => false, 'value' => 'ignored'];
        $data['parameters']['slope_mode'] = ['override' => true, 'value' => false];
        $data['items'][11] = ['color_template' => '4', 'skip' => false, 'total' => true];
        $data['items'][13] = ['color_template' => null, 'skip' => true, 'total' => false];
        $edit = $state->edit($data);
        self::assertSame(['Edge', 5], [$edit->name, $edit->graphTemplateId]);
        self::assertSame(['override' => true, 'value' => '640'], $edit->parameters['width']);
        self::assertSame(['override' => false], $edit->parameters['vertical_label']);
        self::assertSame(['override' => true, 'value' => false], $edit->parameters['slope_mode']);
        // 12 is forced to Skip; 13 has no color select, so its stored color template stays.
        self::assertSame([11 => ['color_template' => 4, 'skip' => false, 'total' => true], 12 => ['color_template' => 0, 'skip' => true, 'total' => false], 13 => ['color_template' => 0, 'skip' => true, 'total' => false]], $edit->items);
    }

    /** @return iterable<string, array{array<string, mixed>, string, ?string}> */
    public static function refusedForms(): iterable
    {
        yield 'height beyond the column' => [['parameters' => ['height' => ['override' => true, 'value' => '8388608']]], 'Enter a whole number from %min% to %max%.', 'height'];
        yield 'width below the column' => [['parameters' => ['width' => ['override' => true, 'value' => '-8388609']]], 'Enter a whole number from %min% to %max%.', 'width'];
        yield 'a skipped item that is also totaled' => [['items' => [11 => ['color_template' => null, 'skip' => true, 'total' => true]]], 'An item cannot be both skipped and totaled.', 'items'];
        yield 'nothing totaled' => [['items' => [11 => ['color_template' => null, 'skip' => false, 'total' => false], 13 => ['color_template' => null, 'skip' => false, 'total' => false]]], 'Tick Total on at least one item.', 'items'];
        yield 'a setting that is not a number' => [['total' => 'x'], 'Choose one of the offered values.', 'total'];
        yield 'a setting with a sign' => [['graph_type' => '-1'], 'Choose one of the offered values.', 'graph_type'];
        yield 'a setting with leading zeros' => [['order_type' => '01'], 'Choose one of the offered values.', 'order_type'];
        yield 'a blank name' => [['name' => ' '], 'Enter a value.', 'name'];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('refusedForms')]
    public function testAFormTheWorkerWouldRefuseIsRefusedFirst(array $change, string $message, ?string $field): void
    {
        $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(3, 0, self::REVISION));
        $data = array_replace_recursive($state->formData(), $change);
        // The posted items replace the stored ones rather than merge with them.
        isset($change['items']) && $data['items'] = $change['items'] + $state->formData()['items'];
        try {
            $state->edit($data);
            self::fail('The form was accepted.');
        } catch (AggregateTemplateRejected $error) {
            self::assertSame([$message, $field], [$error->getMessage(), $error->field]);
        }
    }

    public function testNoneClearsAStoredColorTemplateAndAnItemWithoutAColorKeepsIt(): void
    {
        $snapshot = AggregateTemplateSnapshot::find(3, 0, self::REVISION);
        // Item 13 has no color select; give it a stored color template that only the worker may change.
        $snapshot['items'][2]['color_template'] = 9;
        $state = AggregateTemplateEditorState::fromArray($snapshot);
        $data = $state->formData();
        self::assertSame('4', $data['items'][11]['color_template']);
        self::assertSame(4, $state->edit($data)->items[11]['color_template']);
        foreach ([null, ''] as $none) {
            $data['items'][11]['color_template'] = $none;
            $items = $state->edit($data)->items;
            self::assertSame([0, 9], [$items[11]['color_template'], $items[13]['color_template']], json_encode($none));
        }
    }

    public function testATemplateWithNoItemToTotalCannotBeSaved(): void
    {
        $snapshot = AggregateTemplateSnapshot::find(3, 0, self::REVISION);
        $snapshot['items'] = [];
        $state = AggregateTemplateEditorState::fromArray($snapshot);
        $this->expectException(AggregateTemplateRejected::class);
        $this->expectExceptionMessage('Tick Total on at least one item.');
        $state->edit($state->formData());
    }

    public function testTheColumnBoundsThemselvesAreAccepted(): void
    {
        $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(3, 0, self::REVISION));
        foreach (['-8388608', '8388607', '0', '', 'tall'] as $value) {
            $data = $state->formData();
            $data['parameters']['height'] = ['override' => true, 'value' => $value];
            self::assertSame($value, $state->edit($data)->parameters['height']['value'] ?? null, $value);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function numbers(): iterable
    {
        yield 'maximum' => ['8388607', false];
        yield 'above' => ['8388608', true];
        yield 'minimum' => ['-8388608', false];
        yield 'below' => ['-8388609', true];
        yield 'leading zeros' => ['0000000000000000000000000000000007', false];
        yield 'leading zeros above' => ['0000000000000000000000000000009999999', true];
        yield 'negative zero' => ['-0', false];
        yield 'more digits than any column' => ['1234567890123456789', true];
        yield 'not a whole number' => ['1.5', false];
        yield 'text' => ['tall', false];
        yield 'empty' => ['', false];
        yield 'a sign alone' => ['-', false];
        yield 'trailing line break' => ["5\n", false];
    }

    #[DataProvider('numbers')]
    public function testAWholeNumberOutsideTheColumnIsRecognised(string $value, bool $outside): void
    {
        self::assertSame($outside, AggregateTemplateField::outOfRange($value, [-8388608, 8388607]));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedFields(): iterable
    {
        $good = ['name' => 'height', 'method' => 'textbox', 'label' => 'Height', 'description' => '', 'max_length' => 50, 'none' => null, 'options' => null, 'override' => false, 'value' => '1', 'range' => [0, 5]];
        yield 'name with an upper-case letter' => [['name' => 'Height'] + $good];
        yield 'name too long' => [['name' => str_repeat('a', 41)] + $good];
        yield 'method not text' => [['method' => 1] + $good];
        yield 'label not text' => [['label' => null] + $good];
        yield 'override not a bool' => [['override' => 'on'] + $good];
        yield 'value an array' => [['value' => ['1']] + $good];
        yield 'max length text' => [['max_length' => '50'] + $good];
        yield 'none not text' => [['none' => 0] + $good];
        yield 'options not a list' => [['options' => ['a' => ['value' => '1', 'label' => 'x']]] + $good];
        yield 'option without a label' => [['options' => [['value' => '1']]] + $good];
        yield 'range with one end' => [['range' => [1]] + $good];
        yield 'range reversed' => [['range' => [5, 1]] + $good];
        yield 'range not whole numbers' => [['range' => ['1', '5']] + $good];
        yield 'range not a list' => [['range' => 'x'] + $good];
        yield 'checkbox with text' => [['method' => 'checkbox'] + $good];
        yield 'text with a bool' => [['value' => true] + $good];
        yield 'options not an array' => [['options' => 'x'] + $good];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('malformedFields')]
    public function testAFieldTheWorkerDoesNotDefineIsRefused(array $data): void
    {
        $this->expectException(\UnexpectedValueException::class);
        AggregateTemplateField::fromArray($data);
    }

    public function testTheMessageOfARangeNamesBothEnds(): void
    {
        self::assertSame(['Enter a whole number from %min% to %max%.', ['%min%' => '-5', '%max%' => '9']], AggregateTemplateField::rangeMessage([-5, 9]));
    }
}
