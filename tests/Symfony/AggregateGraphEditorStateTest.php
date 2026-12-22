<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\AggregateGraphEdit;
use Kadupul\Graphing\Domain\AggregateGraphEditorState;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The worker's snapshot of an Aggregate Graph as the page reads it, and the way a submitted form becomes an edit. */
final class AggregateGraphEditorStateTest extends TestCase
{
    /**
     * An Aggregate Graph made from an Aggregate Template, with the fields, items and choices the template editor has too.
     *
     * @return array<string, mixed>
     */
    private static function snapshot(): array
    {
        $shared = array_intersect_key(AggregateTemplateSnapshot::find(3, 0, str_repeat('c', 64)), array_flip(['graph_template', 'revision', 'fields', 'items', 'color_templates', 'choices', 'helpers']));

        return $shared + ['local_graph_id' => 7, 'aggregate_graph_id' => 2, 'title' => 'Core - Total', 'title_format' => 'Total', 'aggregate_template_id' => 3, 'aggregate_template_name' => 'Edge', 'template_propagation' => false,
            'gprint_prefix' => 'pfx', 'gprint_format' => true, 'total_prefix' => 'Sum', 'settings' => ['graph_type' => 4, 'total' => 2, 'total_type' => 1, 'order_type' => 4], 'default_rra_id' => 1,
            'debug_command' => 'rrdtool graph', 'debug_output' => 'OK', 'member_rows' => [['id' => 21, 'title' => 'Port 1', 'size' => '150x600', 'included' => true]], 'member_has_next' => true, 'total_members' => 40];
    }

    public function testASnapshotIsShownAsStored(): void
    {
        $state = AggregateGraphEditorState::fromArray(self::snapshot());
        self::assertSame([7, 2, 3, 'Edge', 40, true], [$state->localGraphId, $state->aggregateGraphId, $state->aggregateTemplateId, $state->aggregateTemplateName, $state->totalMembers, $state->memberHasNext]);
        self::assertSame(['rrdtool graph', 'OK'], [$state->debugCommand, $state->debugOutput]);
        self::assertSame(self::snapshot()['member_rows'], $state->memberRows);
        self::assertSame(4, $state->setting('order_type'));
        $data = $state->formData();
        self::assertSame(['Total', false, 'pfx', true, 'Sum', '4', '2'], [$data['title_format'], $data['template_propagation'], $data['gprint_prefix'], $data['gprint_format'], $data['total_prefix'], $data['graph_type'], $data['total']]);
        self::assertSame(['override' => true, 'value' => '99'], $data['parameters']['height']);
        self::assertSame(['color_template' => '4', 'skip' => false, 'total' => true], $data['items'][11]);
        self::assertNull($data['items'][13]['color_template']);

        // A graph whose Graph Template is gone, opened without debugging.
        $bare = AggregateGraphEditorState::fromArray(['graph_template' => null, 'debug_command' => null, 'debug_output' => null] + self::snapshot());
        self::assertSame([null, null, null], [$bare->graphTemplate, $bare->debugCommand, $bare->debugOutput]);
        self::assertSame(0, $bare->edit($bare->formData())->graphTemplateId);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedSnapshots(): iterable
    {
        $snapshot = self::snapshot();
        foreach (array_diff_key($snapshot, ['graph_template' => 1, 'debug_command' => 1, 'debug_output' => 1]) as $field => $value) {
            yield "no $field" => [array_diff_key($snapshot, [$field => 1])];
        }
        foreach (['fields', 'items', 'color_templates', 'member_rows'] as $list) {
            yield "$list with a row that is none" => [[$list => ['x']] + $snapshot];
            yield "$list with an unnamed row" => [[$list => [['id' => 1]]] + $snapshot];
        }
        yield 'choices for no setting' => [['choices' => []] + $snapshot];
        yield 'a choice without a label' => [['choices' => ['total' => [['value' => '1']]] + $snapshot['choices']] + $snapshot];
        yield 'a setting as text' => [['settings' => ['total' => '2'] + $snapshot['settings']] + $snapshot];
    }

    /** @param array<string, mixed> $snapshot */
    #[DataProvider('malformedSnapshots')]
    public function testAnythingButTheWorkersShapeIsRefused(array $snapshot): void
    {
        $this->expectException(\UnexpectedValueException::class);
        AggregateGraphEditorState::fromArray($snapshot);
    }

    public function testASubmittedFormBecomesTheEditTheWorkerSaves(): void
    {
        $state = AggregateGraphEditorState::fromArray(self::snapshot());
        $edit = $state->edit(['title_format' => '  All ports ', 'gprint_prefix' => '', 'gprint_format' => false, 'total_prefix' => 'All', 'graph_type' => '8', 'total' => '1', 'total_type' => '2', 'order_type' => '1',
            'parameters' => ['width' => ['override' => true, 'value' => '640']], 'items' => [11 => ['color_template' => null, 'skip' => true, 'total' => false], 13 => ['color_template' => '4', 'skip' => false, 'total' => true]]]);
        self::assertSame(['All ports', false, 5, 0, '', false, 8, 1, 2, 'All', 1], [$edit->titleFormat, $edit->templatePropagation, $edit->graphTemplateId, $edit->aggregateTemplateId, $edit->gprintPrefix, $edit->gprintFormat,
            $edit->graphType, $edit->total, $edit->totalType, $edit->totalPrefix, $edit->orderType]);
        self::assertSame(['override' => true, 'value' => '640'], $edit->parameters['width']);
        self::assertSame(['override' => false], $edit->parameters['height']);
        // Item 12 is forced to Skip, and item 13 has no color, so it cannot be given a color template.
        self::assertSame([11 => ['color_template' => 0, 'skip' => true, 'total' => false], 12 => ['color_template' => 0, 'skip' => true, 'total' => false], 13 => ['color_template' => 0, 'skip' => false, 'total' => true]], $edit->items);
    }

    public function testAPropagatedGraphKeepsWhatItsTemplateDecides(): void
    {
        $posted = ['title_format' => 'All ports', 'template_propagation' => true, 'gprint_prefix' => 'forged', 'gprint_format' => false, 'total_prefix' => 'forged', 'graph_type' => '8', 'total' => 'x', 'total_type' => '2', 'order_type' => '1',
            'parameters' => ['width' => ['override' => true, 'value' => '640']], 'items' => [11 => ['color_template' => null, 'skip' => true, 'total' => true]]];
        $edit = AggregateGraphEditorState::fromArray(self::snapshot())->edit($posted);
        self::assertSame(['All ports', true, 3, 'pfx', true, 4, 2, 1, 'Sum', 4], [$edit->titleFormat, $edit->templatePropagation, $edit->aggregateTemplateId, $edit->gprintPrefix, $edit->gprintFormat,
            $edit->graphType, $edit->total, $edit->totalType, $edit->totalPrefix, $edit->orderType]);
        self::assertSame([['override' => false]], array_values(array_unique($edit->parameters, SORT_REGULAR)));
        self::assertSame(['color_template' => 4, 'skip' => false, 'total' => true], $edit->items[11]);

        // Without an Aggregate Template there is nothing to propagate, whatever the form says.
        $own = AggregateGraphEditorState::fromArray(['aggregate_template_id' => 0] + self::snapshot())->edit(['total' => '1', 'items' => [11 => ['total' => true]]] + $posted);
        self::assertSame([false, 0, 'forged', 8], [$own->templatePropagation, $own->aggregateTemplateId, $own->gprintPrefix, $own->graphType]);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function refusedForms(): iterable
    {
        yield 'a skipped item that is also totaled' => [['items' => [11 => ['skip' => true, 'total' => true]]], 'An item cannot be both skipped and totaled.', 'items'];
        yield 'nothing totaled' => [['items' => []], 'Tick Total on at least one item.', 'items'];
        yield 'items that are no list' => [['items' => 'x'], 'Tick Total on at least one item.', 'items'];
        yield 'no title' => [['title_format' => null], 'Enter a value.', 'title_format'];
        yield 'a setting with a leading zero' => [['total' => '01'], 'Choose one of the offered values.', 'total'];
        yield 'a setting that is missing' => [['order_type' => null], 'Choose one of the offered values.', 'order_type'];
        yield 'a height beyond the column' => [['parameters' => ['height' => ['override' => true, 'value' => '8388608']]], 'Enter a whole number from %min% to %max%.', 'height'];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('refusedForms')]
    public function testAFormTheWorkerWouldRefuseIsRefusedFirst(array $change, string $message, string $field): void
    {
        $state = AggregateGraphEditorState::fromArray(self::snapshot());
        self::assertInstanceOf(AggregateGraphEdit::class, $state->edit($state->formData()));
        try {
            $state->edit($change + $state->formData());
            self::fail('The form was accepted.');
        } catch (AggregateTemplateRejected $error) {
            self::assertSame([$message, $field], [$error->getMessage(), $error->field]);
        }
    }

    public function testAGraphOfForcedItemsNeedsNoTotal(): void
    {
        $snapshot = self::snapshot();
        $state = AggregateGraphEditorState::fromArray(['items' => [$snapshot['items'][1]]] + $snapshot);
        self::assertSame([12 => ['color_template' => 0, 'skip' => true, 'total' => false]], $state->edit($state->formData())->items);
    }
}
