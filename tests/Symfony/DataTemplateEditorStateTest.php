<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\DataTemplateEditorState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The worker's snapshot of a Data Template as the page reads it, and the way a submitted form becomes an edit. */
final class DataTemplateEditorStateTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function snapshot(): array
    {
        $field = static fn(int $id, string $name, array $more = []): array => $more + ['id' => $id, 'data_name' => $name, 'name' => ucfirst($name), 'help' => '', 'secret' => false, 'has_stored_secret' => false,
            'disabled' => false, 'override' => false, 'value' => 'stored', 'derived_hint' => false];

        return ['template' => ['id' => 7, 'name' => 'Traffic'], 'data_template_data_id' => 30, 'data_template_rrd_id' => 70, 'view_rrd' => 70, 'in_use' => false, 'data_sources' => 0, 'is_snmp_get' => false,
            'nonsystem_data_input_id' => 5, 'data_input_name' => 'Script', 'has_output_field_selector' => true, 'revision' => 'r', 'rrd_tabs' => [['id' => 70, 'name' => 'traffic_in']],
            'values' => ['data_input_id' => 5, 'name' => '|host_description| - Traffic', 't_name' => true, 'active' => false, 'data_source_profile_id' => 2, 'rrd_maximum' => '100', 'rrd_minimum' => '-1',
                'data_source_type_id' => 2, 't_data_source_type_id' => true, 'data_source_name' => 'traffic_in', 't_data_source_name' => true, 'data_input_field_id' => 9],
            'custom_fields' => [$field(1, 'path'), $field(2, 'password', ['secret' => true, 'has_stored_secret' => true]), $field(3, 'hostname', ['disabled' => true, 'override' => true])],
            'choices' => ['data_inputs' => [5 => 'Script', 6 => 'SNMP'], 'profiles' => [1 => '5 Minutes', 2 => '1 Minute'], 'source_types' => [1 => 'GAUGE', 2 => 'COUNTER'], 'output_fields' => [9 => 'in', 10 => 'out']],
            'missing_output_warnings' => ['traffic_out has no output field']];
    }

    public function testAStoredTemplateIsShownWithItsSecretsLeftOut(): void
    {
        $state = DataTemplateEditorState::fromArray(self::snapshot());
        self::assertSame(['stored', '', 'stored'], array_column($state->customFields, 'value'));
        self::assertSame(self::snapshot()['rrd_tabs'], $state->rrdTabs);
        self::assertSame(self::snapshot()['missing_output_warnings'], $state->missingOutputWarnings);
        self::assertSame([
            'template_name' => 'Traffic', 'data_template_data_id' => '30', 'data_template_rrd_id' => '70', 'data_input_id' => '5', 't_name' => true, 'name' => '|host_description| - Traffic', 't_active' => false, 'active' => false,
            't_data_source_profile_id' => false, 'data_source_profile_id' => '2', 't_rrd_maximum' => false, 'rrd_maximum' => '100', 't_rrd_minimum' => false, 'rrd_minimum' => '-1',
            't_data_source_type_id' => true, 'data_source_type_id' => '2', 't_data_source_name' => true, 'data_source_name' => 'traffic_in', 't_data_input_field_id' => false, 'data_input_field_id' => '9', 'revision' => 'r',
            't_custom_path' => false, 'custom_path' => 'stored', 't_custom_password' => false, 'custom_password' => '', 'clear_custom_password' => false, 't_custom_hostname' => true, 'custom_hostname' => 'stored',
        ], $state->formData());
    }

    public function testANewTemplateStartsFromTheFirstOfferedChoices(): void
    {
        $new = ['template' => null, 'values' => [], 'custom_fields' => []] + self::snapshot();
        $chosen = static fn(array $snapshot): array => array_values(array_intersect_key(DataTemplateEditorState::fromArray($snapshot)->formData(), array_flip([
            'template_name', 'data_input_id', 'active', 'data_source_profile_id', 'rrd_maximum', 'rrd_minimum', 'data_source_type_id', 'data_source_name', 'data_input_field_id'])));
        self::assertSame(['', '5', true, '1', 'U', '0', '1', 'ds', '9'], $chosen($new));
        $none = array_fill_keys(['data_inputs', 'profiles', 'source_types', 'output_fields'], []);
        self::assertSame(['', '0', true, '1', 'U', '0', '1', 'ds', '0'], $chosen(['choices' => $none] + $new));
        // A stored 0 names no profile and no output field either.
        self::assertSame(['', '5', true, '1', 'U', '0', '1', 'ds', '9'], $chosen(['values' => ['data_source_profile_id' => 0, 'data_input_field_id' => 0]] + $new));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function malformedSnapshots(): iterable
    {
        $snapshot = self::snapshot();
        foreach (array_diff_key($snapshot, ['template' => 1]) as $field => $value) {
            yield "no $field" => [array_diff_key($snapshot, [$field => 1]), 'The Data Template snapshot is malformed.'];
        }
        yield 'a template without a name' => [['template' => ['id' => 7]] + $snapshot, 'The Data Template snapshot is malformed.'];
        yield 'a tab without a name' => [['rrd_tabs' => [['id' => 70]]] + $snapshot, 'Invalid RRD tab in Data Template snapshot.'];
        yield 'a value that is a list' => [['values' => ['name' => ['x']]] + $snapshot, 'Invalid value in Data Template snapshot.'];
        yield 'a value without a name' => [['values' => ['x']] + $snapshot, 'Invalid value in Data Template snapshot.'];
        foreach ($snapshot['custom_fields'][0] as $cell => $value) {
            yield "a custom field without $cell" => [['custom_fields' => [array_diff_key($snapshot['custom_fields'][0], [$cell => 1])]] + $snapshot, 'Invalid custom field in Data Template snapshot.'];
        }
        yield 'no profiles' => [['choices' => array_diff_key($snapshot['choices'], ['profiles' => 1])] + $snapshot, 'Missing choice group profiles.'];
        yield 'a choice without a label' => [['choices' => ['output_fields' => [9 => null]] + $snapshot['choices']] + $snapshot, 'Invalid choice in output_fields.'];
        yield 'a warning that is no text' => [['missing_output_warnings' => [1]] + $snapshot, 'Invalid warning in Data Template snapshot.'];
    }

    /** @param array<string, mixed> $snapshot */
    #[DataProvider('malformedSnapshots')]
    public function testAnythingButTheWorkersShapeIsRefused(array $snapshot, string $message): void
    {
        $this->expectExceptionObject(new \UnexpectedValueException($message));
        DataTemplateEditorState::fromArray($snapshot);
    }

    /** What a form posts when each box it shows was changed. */
    private const array CHANGED = ['template_name' => 'Uplink', 'data_input_id' => '6', 'data_source_name' => 'uplink', 't_data_source_name' => false, 'data_source_type_id' => '1', 't_data_source_type_id' => false,
        'data_input_field_id' => '10', 't_data_input_field_id' => true, 't_custom_path' => true, 'custom_path' => 'new', 'custom_password' => 'secret', 'clear_custom_password' => true, 't_custom_hostname' => false, 'custom_hostname' => 'forged'];

    public function testASubmittedFormBecomesTheEditTheWorkerSaves(): void
    {
        $state = DataTemplateEditorState::fromArray(self::snapshot());
        $edit = $state->edit(self::CHANGED + $state->formData());
        self::assertSame(['Uplink', 6, 'uplink', false, 1, false, 10, true], [$edit->templateName, $edit->dataInputId, $edit->dataSourceName, $edit->tDataSourceName, $edit->dataSourceTypeId, $edit->tDataSourceTypeId, $edit->dataInputFieldId, $edit->tDataInputFieldId]);
        self::assertSame([
            'path' => ['override' => true, 'value' => 'new', 'clear' => false],
            'password' => ['override' => false, 'value' => 'secret', 'clear' => true],
            // The device decides this one; the form only shows it.
            'hostname' => ['override' => true, 'value' => 'stored', 'clear' => false],
        ], $edit->customData);
        self::assertSame(['override' => false, 'value' => '', 'clear' => false], $state->edit(['custom_path' => ['x']] + $state->formData())->customData['path']);
    }

    public function testATemplateInUseKeepsWhatItsDataSourcesWereMadeWith(): void
    {
        $state = DataTemplateEditorState::fromArray(['in_use' => true, 'has_output_field_selector' => false] + self::snapshot());
        $edit = $state->edit(self::CHANGED + $state->formData());
        self::assertSame(['Uplink', 5, 'traffic_in', true, 2, true, 0, false], [$edit->templateName, $edit->dataInputId, $edit->dataSourceName, $edit->tDataSourceName, $edit->dataSourceTypeId, $edit->tDataSourceTypeId, $edit->dataInputFieldId, $edit->tDataInputFieldId]);
    }
}
