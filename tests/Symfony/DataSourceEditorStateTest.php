<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Domain\DataSourceEditorState;
use Kadupul\Graphing\Domain\DataSourceRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The worker's snapshot of a Data Source as the page reads it, and the way a submitted form becomes an edit. */
final class DataSourceEditorStateTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function snapshot(): array
    {
        $item = static fn(int $id, string $name): array => ['id' => $id, 'name' => $name,
            'editable' => ['data_source_name' => true, 'rrd_minimum' => true, 'rrd_maximum' => true, 'rrd_heartbeat' => true, 'data_source_type_id' => true, 'data_input_field_id' => false],
            'values' => ['data_source_name' => $name, 'rrd_minimum' => '0', 'rrd_maximum' => 'U', 'rrd_heartbeat' => '600', 'data_source_type_id' => '2']];
        $field = static fn(int $id, array $more): array => $more + ['id' => $id, 'name' => 'Field ' . $id, 'editable' => true, 'value' => 'stored'];

        return ['id' => 7, 'title' => 'Core - Traffic', 'data_template_id' => 0, 'host_id' => 3, 'host_label' => 'Core', 'view_rrd' => 71, 'revision' => 'r',
            'editable_source_fields' => ['name' => true, 'active' => true, 'rrd_step' => true, 'data_input_id' => true, 'data_source_profile_id' => false],
            'source_values' => ['name' => 'Traffic', 'active' => 'on', 'rrd_step' => '300', 'data_input_id' => '5'], 'rrd_items' => [$item(70, 'traffic_in'), $item(71, 'traffic_out')],
            'custom_fields' => [$field(1, []), $field(2, ['secret' => true, 'has_stored_value' => true]), $field(3, ['editable' => false]), $field(4, ['secret' => true])]];
    }

    public function testASnapshotIsShownWithItsSecretsLeftOut(): void
    {
        $state = DataSourceEditorState::fromArray(self::snapshot());
        self::assertSame(['stored', '', 'stored', ''], array_column($state->customFields, 'value'));
        self::assertSame([
            'data_template_id' => 0, 'host_id' => 3, 'revision' => 'r', 'ds_name' => 'Traffic', 'ds_active' => true, 'ds_rrd_step' => '300', 'ds_data_input_id' => 5,
            'rrd_71_data_source_name' => 'traffic_out', 'rrd_71_rrd_minimum' => '0', 'rrd_71_rrd_maximum' => 'U', 'rrd_71_rrd_heartbeat' => '600', 'rrd_71_data_source_type_id' => 2,
            'custom_1' => 'stored', 'custom_2' => '', 'custom_4' => '',
        ], $state->formData());
    }

    public function testRowsAndCellsThatAreNoneAreLeftOut(): void
    {
        $state = DataSourceEditorState::fromArray([
            'devices' => [3 => 'Core', '-1' => 'Any', 'x' => 'dropped', 4 => ['dropped']], 'templates' => 'x', 'editable_source_fields' => ['name' => 1, 0 => true], 'source_values' => ['name' => 5, 'active' => ['x'], 0 => 'y'],
            'rrd_items' => ['x', ['editable' => [0 => true], 'values' => ['rrd_minimum' => null]]], 'custom_fields' => ['x', ['id' => 'x'], ['id' => '4']],
            'related_graphs' => ['x', ['title' => 'no id'], ['id' => '9', 'title' => 'Traffic'], ['id' => 10]], 'debug_output' => 5, 'info_output' => 'info', 'revision' => null,
        ]);
        self::assertSame([[3 => 'Core', -1 => 'Any'], []], [$state->devices, $state->templates]);
        self::assertSame([['name' => true], ['name' => '5']], [$state->editableSourceFields, $state->sourceValues]);
        self::assertSame([['id' => 0, 'name' => 'ds', 'editable' => [], 'values' => []]], $state->rrdItems);
        self::assertSame([['id' => 4, 'name' => '', 'editable' => false, 'host_derived' => false, 'host_label' => '', 'secret' => false, 'has_stored_value' => false, 'allow_nulls' => true, 'value' => '']], $state->customFields);
        self::assertSame([['id' => 9, 'title' => 'Traffic'], ['id' => 10, 'title' => '']], $state->relatedGraphs);
        self::assertSame([0, '', true, null, 'info', ''], [$state->id, $state->title, $state->active, $state->debugOutput, $state->infoOutput, $state->revision]);
    }

    public function testATemplatedDataSourceShowsEveryItemAndOneOfItsOwnShowsOne(): void
    {
        $shown = static fn(array $change): array => array_column(DataSourceEditorState::fromArray($change + self::snapshot())->visibleRrdItems(), 'id');
        self::assertSame([70, 71], $shown(['data_template_id' => 4]));
        self::assertSame([71], $shown([]));
        // An item that was removed since falls back to the first one.
        self::assertSame([70], $shown(['view_rrd' => 99]));
        self::assertSame([], $shown(['rrd_items' => []]));
    }

    public function testASubmittedFormBecomesTheEditTheWorkerSaves(): void
    {
        $state = DataSourceEditorState::fromArray(self::snapshot());
        $edit = $state->edit(['data_template_id' => 9, 'host_id' => 8, 'ds_name' => 'Uplink', 'ds_active' => false, 'ds_rrd_step' => '8388607', 'ds_data_input_id' => 6, 'ds_data_source_profile_id' => 'forged',
            'rrd_71_rrd_heartbeat' => '8388607', 'rrd_71_data_source_type_id' => 1, 'rrd_71_data_input_field_id' => 'forged', 'custom_1' => null, 'custom_3' => 'forged', 'custom_4' => ''] + $state->formData());
        self::assertSame([9, 8, 71, false], [$edit->dataTemplateId, $edit->hostId, $edit->viewRrd, $edit->untemplated]);
        self::assertSame(['name' => 'Uplink', 'active' => '', 'rrd_step' => '8388607', 'data_input_id' => '6'], $edit->sourceFields);
        self::assertSame([71 => ['data_source_name' => 'traffic_out', 'rrd_minimum' => '0', 'rrd_maximum' => 'U', 'rrd_heartbeat' => '8388607', 'data_source_type_id' => '1']], $edit->rrdFields);
        // An empty box keeps a stored secret; where none is stored it is the submitted value.
        self::assertSame([1 => ['submitted' => true, 'value' => ''], 2 => ['submitted' => false, 'value' => ''], 4 => ['submitted' => true, 'value' => '']], $edit->customValues);

        $kept = $state->edit(['data_template_id' => 'x', 'host_id' => null] + $state->formData());
        self::assertSame([0, 3, 'on'], [$kept->dataTemplateId, $kept->hostId, $kept->sourceFields['active']]);
        self::assertSame(['submitted' => true, 'value' => 'new'], $state->edit(['custom_2' => 'new'] + $state->formData())->customValues[2]);
        self::assertSame([], DataSourceEditorState::fromArray(['rrd_items' => [['id' => 70]]] + self::snapshot())->edit($state->formData())->rrdFields);
    }

    /** @return iterable<string, array{array<string, mixed>, string, 2?: array<string, int>}> */
    public static function refusedForms(): iterable
    {
        yield 'a name of another type' => [['ds_name' => ['x']], 'Enter single-line text.'];
        yield 'a name with a line break' => [['ds_name' => "a\nb"], 'Enter single-line text.'];
        yield 'a name that is not UTF-8' => [['ds_name' => "a\xffb"], 'Enter single-line text.'];
        yield 'a blank name' => [['ds_name' => ' '], 'Enter a Data Source Name.'];
        yield 'a name beyond the column' => [['ds_name' => str_repeat('é', 251)], 'Enter at most %count% characters.', ['%count%' => 250]];
        yield 'no step' => [['ds_rrd_step' => '0'], 'Enter a valid positive integer.'];
        yield 'a step beyond the column' => [['ds_rrd_step' => '8388608'], 'Enter a valid positive integer.'];
        yield 'an internal name RRDtool refuses' => [['rrd_71_data_source_name' => 'traffic-out'], 'Enter a valid Internal Data Source Name (1-19 alphanumeric or underscore characters).'];
        yield 'an internal name beyond the column' => [['rrd_71_data_source_name' => str_repeat('a', 20)], 'Enter at most %count% characters.', ['%count%' => 19]];
        yield 'no minimum' => [['rrd_71_rrd_minimum' => ''], 'Enter a valid RRD limit or U.'];
        yield 'a blank maximum' => [['rrd_71_rrd_maximum' => ' '], 'Enter a valid RRD limit or U.'];
        yield 'a maximum beyond the column' => [['rrd_71_rrd_maximum' => str_repeat('9', 21)], 'Enter at most %count% characters.', ['%count%' => 20]];
        yield 'a heartbeat that is no number' => [['rrd_71_rrd_heartbeat' => '10m'], 'Enter a valid positive integer.'];
        yield 'a heartbeat beyond the column' => [['rrd_71_rrd_heartbeat' => '8388608'], 'Enter a valid positive integer.'];
        yield 'a type beyond any id' => [['rrd_71_data_source_type_id' => '12345678901'], 'Enter at most %count% characters.', ['%count%' => 10]];
        yield 'a custom value with a line break' => [['custom_1' => "a\r"], 'Enter single-line text.'];
        yield 'a custom value beyond the column' => [['custom_4' => str_repeat('a', 65536)], 'Enter at most %count% characters.', ['%count%' => 65535]];
    }

    /**
     * @param array<string, mixed> $change
     * @param array<string, int> $parameters
     */
    #[DataProvider('refusedForms')]
    public function testAFormTheWorkerWouldRefuseIsRefusedAtItsField(array $change, string $message, array $parameters = []): void
    {
        $state = DataSourceEditorState::fromArray(self::snapshot());
        try {
            $state->edit($change + $state->formData());
            self::fail('The form was accepted.');
        } catch (DataSourceRejected $error) {
            self::assertSame([$message, array_key_first($change), $parameters], [$error->getMessage(), $error->field, $error->parameters]);
        }
    }

    public function testARevisionChangesWithTheSnapshot(): void
    {
        $revision = DataSourceEdit::revision(['id' => 7, 'name' => 'Traffic']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/D', $revision);
        self::assertSame($revision, DataSourceEdit::revision(['id' => 7, 'name' => 'Traffic']));
        self::assertNotSame($revision, DataSourceEdit::revision(['id' => 7, 'name' => 'Uplink']));
    }
}
