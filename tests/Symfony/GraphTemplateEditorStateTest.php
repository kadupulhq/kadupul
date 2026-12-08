<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\GraphTemplateEditorState;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The worker's snapshot as the graph template page reads it, and the way a submitted form becomes an edit.
 * The field definitions themselves (GraphParameterField) are characterized with the aggregate editor, which shares them.
 */
final class GraphTemplateEditorStateTest extends TestCase
{
    private const string REVISION = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    public function testANewTemplateStartsFromTheWorkersDefaults(): void
    {
        $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(0, ''));
        self::assertNull($state->template);
        $data = $state->formData();
        self::assertSame(['', false, false, '0', ''], [$data['name'], $data['multiple'], $data['test_source'], $data['graph_template_graph_id'], $data['revision']]);
        self::assertSame(['override' => false, 'value' => '150'], $data['parameters']['height']);
        self::assertSame(['override' => false, 'value' => true], $data['parameters']['slope_mode']);
        self::assertSame([[], [], 0, ''], [$state->items, $state->inputs, $state->graphs, $state->itemsRevision]);
    }

    public function testAnExistingTemplateIsShownAsStored(): void
    {
        $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(3, self::REVISION));
        $data = $state->formData();
        self::assertSame(['Edge <i>', true, false, '31', self::REVISION], [$data['name'], $data['multiple'], $data['test_source'], $data['graph_template_graph_id'], $data['revision']]);
        self::assertSame(['override' => true, 'value' => '99'], $data['parameters']['height']);
        self::assertSame(['override' => false, 'value' => '600'], $data['parameters']['width']);
        self::assertSame(['Edge <t>', true], [$data['parameters']['title']['value'], $data['parameters']['auto_scale_opts']['override']]);
        self::assertSame([2, 2, 1], [count($state->items), $state->graphs, count($state->inputs)]);
        self::assertSame(GraphTemplateSnapshot::ITEMS_REVISION, $state->itemsRevision);
        self::assertSame(['id' => 3, 'name' => 'Edge <i>', 'multiple' => true, 'test_source' => false], $state->template);
        self::assertSame(['id' => 7, 'name' => 'Input <one>'], $state->inputs[0]);
        self::assertSame(['Traffic <b> (traffic_in)', '00FF00', true, false], [$state->items[1]['data_source'], $state->items[1]['color'], $state->items[1]['hard_return'], $state->items[0]['hard_return']]);
        $snapshot = GraphTemplateSnapshot::find(3, self::REVISION);
        $snapshot['items'][0]['data_source'] = null;
        $snapshot['items'][0]['color'] = null;
        self::assertSame([null, null], [GraphTemplateEditorState::fromArray($snapshot)->items[0]['data_source'], GraphTemplateEditorState::fromArray($snapshot)->items[0]['color']]);
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>}> */
    public static function malformedSnapshots(): iterable
    {
        yield 'no revision' => [static fn(array $s): array => array_diff_key($s, ['revision' => 1])];
        yield 'revision not text' => [static fn(array $s): array => ['revision' => 5] + $s];
        yield 'no items revision' => [static fn(array $s): array => array_diff_key($s, ['items_revision' => 1])];
        yield 'items revision not text' => [static fn(array $s): array => ['items_revision' => 5] + $s];
        yield 'no row id' => [static fn(array $s): array => array_diff_key($s, ['graph_template_graph_id' => 1])];
        yield 'graphs not a number' => [static fn(array $s): array => ['graphs' => '2'] + $s];
        yield 'template not a list' => [static fn(array $s): array => ['template' => 'x'] + $s];
        yield 'template without a name' => [static fn(array $s): array => ['template' => ['id' => 3]] + $s];
        yield 'template flag not a bool' => [static fn(array $s): array => ['template' => ['multiple' => 'on'] + $s['template']] + $s];
        yield 'no fields' => [static fn(array $s): array => array_diff_key($s, ['fields' => 1])];
        yield 'field not a list' => [static fn(array $s): array => ['fields' => ['x']] + $s];
        yield 'field malformed' => [static fn(array $s): array => ['fields' => [['name' => 'height']]] + $s];
        yield 'no items' => [static fn(array $s): array => array_diff_key($s, ['items' => 1])];
        yield 'item malformed' => [static fn(array $s): array => ['items' => [['id' => 11]]] + $s];
        yield 'item not a list' => [static fn(array $s): array => ['items' => ['x']] + $s];
        yield 'hard return not a bool' => [static fn(array $s): array => ['items' => [['hard_return' => 1] + $s['items'][0]]] + $s];
        yield 'inputs malformed' => [static fn(array $s): array => ['inputs' => [['id' => 'x', 'name' => 'y']]] + $s];
        yield 'input not a list' => [static fn(array $s): array => ['inputs' => ['x']] + $s];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $break */
    #[DataProvider('malformedSnapshots')]
    public function testAnythingButTheWorkersShapeIsRefused(callable $break): void
    {
        $this->expectException(\UnexpectedValueException::class);
        GraphTemplateEditorState::fromArray($break(GraphTemplateSnapshot::find(3, self::REVISION)));
    }

    public function testASubmittedFormBecomesTheEditTheWorkerSaves(): void
    {
        $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(3, self::REVISION));
        $data = $state->formData();
        $data['name'] = '  Edge  ';
        $data['multiple'] = false;
        $data['test_source'] = true;
        $data['parameters']['width'] = ['override' => true, 'value' => '640'];
        $data['parameters']['slope_mode'] = ['override' => true, 'value' => false];
        $edit = $state->edit($data);
        self::assertSame(['Edge', false, true, 31], [$edit->name, $edit->multiple, $edit->testSource, $edit->graphTemplateGraphId]);
        // Unlike an aggregate template, every field is sent with its value: a graph template owns them all.
        self::assertCount(6, $edit->parameters);
        self::assertSame(['override' => true, 'value' => '640'], $edit->parameters['width']);
        self::assertSame(['override' => true, 'value' => false], $edit->parameters['slope_mode']);
        self::assertSame(['override' => false, 'value' => '1'], $edit->parameters['image_format_id']);
        self::assertSame(['override' => false, 'value' => 'Edge <t>'], $edit->parameters['title']);
    }

    public function testAFieldThePostLacksIsSentEmptyAndNeverAsWhateverTheWorkerStored(): void
    {
        $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(3, self::REVISION));
        // A field missing from the data, or a value that is not text, is an empty value that is not overridden.
        $edit = $state->edit(['name' => 'Edge', 'graph_template_graph_id' => '31', 'parameters' => ['width' => ['override' => true, 'value' => ['x']], 'height' => 'x']]);
        self::assertSame(['override' => true, 'value' => ''], $edit->parameters['width']);
        self::assertSame(['override' => false, 'value' => ''], $edit->parameters['height']);
        self::assertSame(['override' => false, 'value' => false], $edit->parameters['slope_mode']);
        self::assertSame([false, false], [$edit->multiple, $edit->testSource]);
    }

    /** @return iterable<string, array{array<string, mixed>, string, ?string}> */
    public static function refusedForms(): iterable
    {
        $range = 'Enter a whole number from %min% to %max%.';
        yield 'height beyond the column' => [['parameters' => ['height' => ['override' => true, 'value' => '8388608']]], $range, 'height'];
        yield 'width below the column' => [['parameters' => ['width' => ['override' => false, 'value' => '-8388609']]], $range, 'width'];
        yield 'a number with more digits than any column' => [['parameters' => ['width' => ['override' => true, 'value' => '99999999999999999999']]], $range, 'width'];
        yield 'a blank name' => [['name' => ' '], 'Enter a value.', 'name'];
        yield 'a row id the form lost' => [['graph_template_graph_id' => ''], 'Invalid command.', 'graph_template_graph_id'];
        yield 'a row id with a sign' => [['graph_template_graph_id' => '-1'], 'Invalid command.', 'graph_template_graph_id'];
        yield 'a row id with leading zeros' => [['graph_template_graph_id' => '031'], 'Invalid command.', 'graph_template_graph_id'];
        yield 'a row id beyond the column' => [['graph_template_graph_id' => '4294967296'], 'Invalid command.', 'graph_template_graph_id'];
        yield 'a row id that is not text' => [['graph_template_graph_id' => 31], 'Invalid command.', 'graph_template_graph_id'];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('refusedForms')]
    public function testAFormTheWorkerWouldRefuseIsRefusedFirst(array $change, string $message, ?string $field): void
    {
        $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(3, self::REVISION));
        try {
            $state->edit(array_replace_recursive($state->formData(), $change));
            self::fail('The form was accepted.');
        } catch (GraphTemplateRejected $error) {
            self::assertSame([$message, $field], [$error->getMessage(), $error->field]);
        }
    }

    public function testTheColumnBoundsThemselvesAndWhatIsNotAWholeNumberAreLeftToTheWorker(): void
    {
        $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(3, self::REVISION));
        foreach (['-8388608', '8388607', '0', '', 'tall', '1.5'] as $value) {
            $data = $state->formData();
            $data['parameters']['height'] = ['override' => true, 'value' => $value];
            self::assertSame($value, $state->edit($data)->parameters['height']['value'], $value);
        }
    }

    public function testANewTemplateKeepsRowZeroForTheWorkerToCreate(): void
    {
        $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(0, ''));
        self::assertSame(0, $state->edit(['name' => 'Fresh'] + $state->formData())->graphTemplateGraphId);
    }
}
