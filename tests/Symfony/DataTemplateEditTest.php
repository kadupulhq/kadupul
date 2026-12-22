<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the Data Template form and its worker both refuse, and what they keep. */
final class DataTemplateEditTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function data(): array
    {
        return ['template_name' => ' Traffic ', 'data_template_data_id' => '30', 'data_template_rrd_id' => 70, 'data_input_id' => '', 't_name' => false, 'name' => ' |host_description| - Traffic ',
            't_active' => true, 'active' => true, 't_data_source_profile_id' => false, 'data_source_profile_id' => '1', 't_rrd_maximum' => false, 'rrd_maximum' => '|query_ifSpeed|',
            't_rrd_minimum' => false, 'rrd_minimum' => '0', 't_data_source_type_id' => false, 'data_source_type_id' => '2', 't_data_source_name' => false, 'data_source_name' => 'traffic_in',
            't_data_input_field_id' => true, 'data_input_field_id' => '5', 'custom_data' => ['snmp_oid' => ['override' => true, 'value' => '.1.3', 'clear' => false]]];
    }

    public function testAnEditTrimsItsNamesTypesItsNumbersAndRoundTripsThroughThePayload(): void
    {
        $edit = DataTemplateEdit::fromArray(self::data());
        self::assertSame(['Traffic', '|host_description| - Traffic'], [$edit->templateName, $edit->name]);
        // A select that was left empty posts no text, which is no record.
        self::assertSame([30, 70, 0, 1, 2, 5], [$edit->dataTemplateDataId, $edit->dataTemplateRrdId, $edit->dataInputId, $edit->dataSourceProfileId, $edit->dataSourceTypeId, $edit->dataInputFieldId]);
        $payload = $edit->toArray();
        self::assertSame(array_keys(self::data()), array_keys($payload));
        self::assertSame(self::data()['custom_data'], $payload['custom_data']);
        self::assertEquals($edit, DataTemplateEdit::fromArray($payload));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function acceptedEdits(): iterable
    {
        yield 'names as long as their columns' => [['template_name' => str_repeat('é', 150), 'name' => str_repeat('é', 250), 'data_source_name' => str_repeat('a', 19)]];
        yield 'the highest identifiers' => [['data_template_data_id' => 4294967295, 'data_input_id' => 16777215, 'data_source_profile_id' => 16777215, 'data_source_type_id' => 255]];
        yield 'values left to each Data Source' => [['t_name' => true, 'name' => '', 't_rrd_maximum' => true, 'rrd_maximum' => '', 't_rrd_minimum' => true, 'rrd_minimum' => '', 't_data_source_name' => true, 'data_source_name' => '']];
        yield 'no limits' => [['rrd_minimum' => 'U', 'rrd_maximum' => 'U']];
        yield 'limits as numbers' => [['rrd_minimum' => '-1.5e3', 'rrd_maximum' => '.5']];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('acceptedEdits')]
    public function testValuesUpToTheirLimitsAreKeptAsPosted(array $change): void
    {
        $stored = DataTemplateEdit::fromArray($change + self::data())->toArray();
        foreach ($change as $field => $value) {
            self::assertSame($value, $stored[$field], $field);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string, ?string, 3?: array<string, string>}> */
    public static function refusedEdits(): iterable
    {
        yield 'no template name' => [['template_name' => " \t"], 'Enter a Data Template name.', 'template_name'];
        yield 'a template name of another type' => [['template_name' => 5], 'Enter single-line text.', 'template_name'];
        yield 'a template name beyond the column' => [['template_name' => str_repeat('é', 151)], 'Enter at most %count% characters.', 'template_name', ['%count%' => '150']];
        yield 'no Data Source name' => [['name' => ' '], 'Enter a Data Source name or allow override.', 'name'];
        yield 'a line break' => [['name' => "a\nb"], 'Enter single-line text.', 'name'];
        yield 'text that is not UTF-8' => [['name' => "a\xffb"], 'Enter single-line text.', 'name'];
        yield 'no maximum' => [['rrd_maximum' => ''], 'Enter a valid maximum value.', 'rrd_maximum'];
        yield 'a maximum that is no number' => [['rrd_maximum' => '10M'], 'Enter a valid maximum value.', 'rrd_maximum'];
        yield 'no minimum' => [['rrd_minimum' => ''], 'Enter a valid minimum value.', 'rrd_minimum'];
        yield 'a minimum only a maximum can be' => [['rrd_minimum' => '|query_ifSpeed|'], 'Enter a valid minimum value.', 'rrd_minimum'];
        yield 'limits that leave no range' => [['rrd_minimum' => '100', 'rrd_maximum' => '100'], 'The Maximum Value must be larger than the Minimum Value.', 'rrd_maximum'];
        yield 'no internal name' => [['data_source_name' => ''], 'Enter an internal Data Source name.', 'data_source_name'];
        yield 'an internal name RRDtool refuses' => [['data_source_name' => 'traffic-in'], 'Use 1 to 19 letters, numbers, or underscores.', 'data_source_name'];
        yield 'an internal name beyond the column' => [['data_source_name' => str_repeat('a', 20)], 'Enter at most %count% characters.', 'data_source_name', ['%count%' => '19']];
        yield 'an identifier with a leading zero' => [['data_input_id' => '01'], 'Choose one of the offered values.', 'data_input_id'];
        yield 'an identifier of another type' => [['data_input_field_id' => true], 'Choose one of the offered values.', 'data_input_field_id'];
        yield 'an identifier beyond the column' => [['data_input_id' => '16777216'], 'Choose one of the offered values.', 'data_input_id'];
        yield 'a negative row' => [['data_template_rrd_id' => -1], 'Choose one of the offered values.', 'data_template_rrd_id'];
        yield 'no profile' => [['data_source_profile_id' => ''], 'Choose one of the offered values.', 'data_source_profile_id'];
        yield 'a custom field named outside its grammar' => [['custom_data' => ['snmp oid' => ['value' => 'x']]], 'Invalid custom data field.', null];
        yield 'custom fields without names' => [['custom_data' => [['value' => 'x']]], 'Invalid custom data field.', null];
        yield 'a custom field that is no record' => [['custom_data' => ['snmp_oid' => 'x']], 'Invalid custom data field.', null];
        yield 'a custom value beyond the column' => [['custom_data' => ['snmp_oid' => ['value' => str_repeat('1', 1025)]]], 'Enter at most %count% characters.', 'custom_snmp_oid', ['%count%' => '1024']];
    }

    /**
     * @param array<string, mixed> $change
     * @param array<string, string> $parameters
     */
    #[DataProvider('refusedEdits')]
    public function testAnEditTheWorkerCannotStoreIsRefusedAtItsField(array $change, string $message, ?string $field, array $parameters = []): void
    {
        try {
            DataTemplateEdit::fromArray($change + self::data());
            self::fail('The edit was accepted.');
        } catch (DataTemplateRejected $error) {
            self::assertSame([$message, $field, $parameters], [$error->getMessage(), $error->field, $error->parameters]);
        }
    }

    public function testARevisionChangesWithAnyPartOfTheSnapshot(): void
    {
        $snapshot = ['template' => ['id' => 7, 'name' => 'Traffic'], 'rrd' => [['id' => 70]], 'instances' => 0];
        $revision = DataTemplateEdit::revision($snapshot);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/D', $revision);
        self::assertSame($revision, DataTemplateEdit::revision($snapshot));
        foreach ([['instances' => 1], ['rrd' => [['id' => 71]]], ['template' => ['id' => 7, 'name' => 'Other']]] as $change) {
            self::assertNotSame($revision, DataTemplateEdit::revision($change + $snapshot));
        }
    }
}
