<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\GraphTemplateResize;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The shape and grammar of what the editor posts and what a bulk action carries. */
final class GraphTemplateEditTest extends TestCase
{
    private const string HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @return array<string, mixed> */
    private static function data(array $override = []): array
    {
        return $override + ['name' => ' Traffic ', 'multiple' => true, 'test_source' => false, 'graph_template_graph_id' => 4,
            'parameters' => ['height' => ['value' => '120', 'override' => true], 'slope_mode' => ['value' => true, 'override' => false]]];
    }

    public function testAnEditRoundTripsThroughThePayloadTheWorkerDecodes(): void
    {
        $edit = GraphTemplateEdit::fromArray(self::data());
        self::assertSame(['Traffic', true, false, 4], [$edit->name, $edit->multiple, $edit->testSource, $edit->graphTemplateGraphId]);
        self::assertEquals($edit, GraphTemplateEdit::fromArray($edit->toArray()));
        self::assertSame(['height' => ['value' => '120', 'override' => true], 'slope_mode' => ['value' => true, 'override' => false]], $edit->parameters);
        self::assertSame(0, GraphTemplateEdit::fromArray(self::data(['graph_template_graph_id' => 0]))->graphTemplateGraphId);
    }

    /** @return iterable<string, array{array<string, mixed>, ?string, string}> */
    public static function refusedEdits(): iterable
    {
        yield 'unknown key' => [['extra' => 1], null, 'Invalid command.'];
        yield 'name missing' => [['name' => null], 'name', 'Enter single-line text.'];
        yield 'name not text' => [['name' => 5], 'name', 'Enter single-line text.'];
        yield 'name blank' => [['name' => " \t"], 'name', 'Enter a value.'];
        yield 'name with a line break' => [['name' => "a\nb"], 'name', 'Enter single-line text.'];
        yield 'name not utf-8' => [['name' => "a\xff"], 'name', 'Enter single-line text.'];
        yield 'name too long' => [['name' => str_repeat('n', 256)], 'name', 'Enter at most %count% characters.'];
        yield 'multiple not a boolean' => [['multiple' => 'on'], null, 'Invalid command.'];
        yield 'test source not a boolean' => [['test_source' => 1], null, 'Invalid command.'];
        yield 'row id not a number' => [['graph_template_graph_id' => '4'], null, 'Invalid command.'];
        yield 'row id negative' => [['graph_template_graph_id' => -1], 'graph_template_graph_id', 'Invalid command.'];
        yield 'row id beyond the column' => [['graph_template_graph_id' => 4294967296], 'graph_template_graph_id', 'Invalid command.'];
        yield 'parameters not a list of fields' => [['parameters' => 'x'], null, 'Invalid command.'];
        yield 'parameter name a number' => [['parameters' => [5 => ['value' => 'x', 'override' => false]]], null, 'Invalid command.'];
        yield 'parameter not an object' => [['parameters' => ['height' => '5']], null, 'Invalid command.'];
        yield 'parameter with an extra key' => [['parameters' => ['height' => ['value' => '5', 'override' => false, 'x' => 1]]], null, 'Invalid command.'];
        yield 'parameter without a value' => [['parameters' => ['height' => ['override' => false]]], null, 'Invalid command.'];
        yield 'parameter value a number' => [['parameters' => ['height' => ['value' => 5, 'override' => false]]], null, 'Invalid command.'];
        yield 'parameter override not a boolean' => [['parameters' => ['height' => ['value' => '5', 'override' => 'on']]], null, 'Invalid command.'];
        yield 'parameter named badly' => [['parameters' => ['Height' => ['value' => '5', 'override' => false]]], null, 'Invalid command.'];
        yield 'parameter value with a control character' => [['parameters' => ['height' => ['value' => "5\x00", 'override' => false]]], 'height', 'Enter single-line text.'];
        yield 'parameter value too long' => [['parameters' => ['height' => ['value' => str_repeat('9', 256), 'override' => false]]], 'height', 'Enter at most %count% characters.'];
        yield 'too many parameters' => [['parameters' => array_fill_keys(array_map(static fn(int $i): string => 'f' . str_repeat('a', $i), range(1, 65)), ['value' => '', 'override' => false])], null, 'Invalid command.'];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('refusedEdits')]
    public function testAMalformedEditIsRefusedWithItsField(array $override, ?string $field, string $message): void
    {
        try {
            GraphTemplateEdit::fromArray(self::data($override));
            self::fail('A malformed edit was accepted.');
        } catch (GraphTemplateRejected $error) {
            self::assertSame([$field, $message], [$error->field, $error->getMessage()]);
        }
    }

    public function testTheRevisionCoversTheTemplateAndItsGraphRowWhateverTheDriverReturns(): void
    {
        $row = ['id' => '1', 'name' => 'Traffic', 'multiple' => '', 'test_source' => 'on', 'hash' => 'ignored'];
        $graph = ['id' => 1, 'title' => 'T', 'height' => '120', 'unit_value' => null];
        $revision = GraphTemplateEdit::revision($row, $graph);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $revision);
        // The order of the columns, an integer for a string, a null and a column that is not covered change nothing.
        self::assertSame($revision, GraphTemplateEdit::revision(['id' => 1, 'test_source' => 'on', 'name' => 'Traffic', 'multiple' => '', 'hash' => 'other'], ['height' => 120, 'title' => 'T', 'id' => '1']));
        foreach ([[['name' => 'Other'] + $row, $graph], [$row, ['title' => 'U'] + $graph], [$row, []], [['test_source' => ''] + $row, $graph]] as [$changedRow, $changedGraph]) {
            self::assertNotSame($revision, GraphTemplateEdit::revision($changedRow, $changedGraph));
        }
    }

    public function testASelectionNeedsOneToHundredDistinctTemplatesWithRevisions(): void
    {
        $selection = new GraphTemplateSelection([5 => self::HASH, '2' => self::HASH]);
        self::assertSame([2, 5], $selection->ids());
        self::assertSame([2 => self::HASH, 5 => self::HASH], $selection->revisions);
        self::assertSame([2, 9], GraphTemplateSelection::validateIds(['9', 2]));
        foreach ([[], range(1, 101)] as $ids) {
            try {
                GraphTemplateSelection::validateIds($ids);
                self::fail('A selection of the wrong size was accepted.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Select between 1 and 100 graph templates.', $error->getMessage());
            }
        }
        foreach ([['a' => 1], [0], [1, 1], [1.5], ['01'], [16777216], [null]] as $ids) {
            try {
                GraphTemplateSelection::validateIds($ids);
                self::fail('A malformed selection was accepted: ' . json_encode($ids));
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Invalid graph template selection.', $error->getMessage());
            }
        }
        foreach ([[1 => 'abc'], [1 => 5], [1 => strtoupper(self::HASH)]] as $revisions) {
            $this->expectedRefusal(static fn() => new GraphTemplateSelection($revisions), 'Invalid graph template selection.');
        }
        self::assertSame(16777215, max(GraphTemplateSelection::validateIds([16777215])));
    }

    private function expectedRefusal(callable $build, string $message): void
    {
        try {
            $build();
            self::fail('A malformed selection was accepted.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame($message, $error->getMessage());
        }
    }

    public function testTheSelectionRevisionCoversTheTemplateAndTheGraphsThatUseIt(): void
    {
        $row = ['id' => '1', 'name' => 'Traffic', 'multiple' => '', 'test_source' => ''];
        $revision = GraphTemplateSelection::revision($row, 2);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $revision);
        self::assertSame($revision, GraphTemplateSelection::revision(['id' => 1] + $row + ['hash' => 'x'], 2));
        self::assertNotSame($revision, GraphTemplateSelection::revision($row, 3));
        self::assertNotSame($revision, GraphTemplateSelection::revision(['name' => 'Other'] + $row, 2));
    }

    public function testADuplicateNameIsTheLegacySubstitutionWithinTheColumn(): void
    {
        self::assertSame('Traffic (1)', GraphTemplateSelection::duplicateName(GraphTemplateSelection::TITLE_FORMAT, 'Traffic'));
        self::assertSame('Copy of Traffic', GraphTemplateSelection::duplicateName(' Copy of <template_title> ', 'Traffic'));
        self::assertSame('Fixed', GraphTemplateSelection::duplicateName('Fixed', 'Traffic'));
        foreach ([['', 'Enter a value.'], ["a\nb", 'Enter single-line text.'], ["a\xff", 'Enter single-line text.'], [str_repeat('x', 256), 'Enter single-line text.'], [str_repeat('x', 200) . '<template_title>', 'Each new name may have at most %count% characters.']] as [$format, $message]) {
            try {
                GraphTemplateSelection::duplicateName($format, str_repeat('n', 100));
                self::fail('A format that makes no valid name was accepted.');
            } catch (GraphTemplateRejected $error) {
                self::assertSame(['title_format', $message], [$error->field, $error->getMessage()]);
            }
        }
    }

    public function testATitleFormatIsTrimmedOneLineText(): void
    {
        self::assertSame('Copy of <template_title>', GraphTemplateSelection::titleFormat(" \tCopy of <template_title> "));
        self::assertSame('', GraphTemplateSelection::titleFormat('  '));
        foreach (["a\nb", "a\xff", str_repeat('x', 256)] as $format) {
            $this->expectedRefusal(static fn() => GraphTemplateSelection::titleFormat($format), 'Enter single-line text.');
        }
    }

    public function testTheChangeSettingsFormPostsTextThatIsReadAsWholeNumbersOrRefusedOnItsField(): void
    {
        self::assertSame(['width' => 800, 'height' => 250, 'image_format' => 1], GraphTemplateResize::fromForm('800', '250', '1')->toArray());
        self::assertSame(0, GraphTemplateResize::fromForm('1', '1', '0')->imageFormat);
        foreach ([['', '1', '1', 'graph_width'], ['1', '1.5', '1', 'graph_height'], ['1', '1', '1e1', 'image_format_id'], ['01', '1', '1', 'graph_width'], ['1', '-1', '1', 'graph_height'], ['99999999999', '1', '1', 'graph_width'],
            ['0', '1', '1', 'graph_width'], ['8388608', '1', '1', 'graph_width'], ['1', '1', '256', 'image_format_id'], ['1', '1', ' 1', 'image_format_id']] as [$width, $height, $format, $field]) {
            try {
                GraphTemplateResize::fromForm($width, $height, $format);
                self::fail('A value that is not a whole number in range was accepted.');
            } catch (GraphTemplateRejected $error) {
                self::assertSame($field, $error->field, $width . '/' . $height . '/' . $format);
            }
        }
    }

    public function testAResizeHoldsASizeAndFormatTheColumnsStore(): void
    {
        $resize = GraphTemplateResize::fromArray(['width' => 640, 'height' => 200, 'image_format' => 3]);
        self::assertSame(['width' => 640, 'height' => 200, 'image_format' => 3], $resize->toArray());
        self::assertSame(1, (new GraphTemplateResize(1, 8388607, 0))->width);
        foreach ([[0, 1, 1, 'graph_width'], [1, 8388608, 1, 'graph_height'], [1, 1, -1, 'image_format_id'], [1, 1, 256, 'image_format_id']] as [$width, $height, $format, $field]) {
            try {
                new GraphTemplateResize($width, $height, $format);
                self::fail('A size the columns cannot store was accepted.');
            } catch (GraphTemplateRejected $error) {
                self::assertSame($field, $error->field);
            }
        }
        foreach ([[], ['width' => 1, 'height' => 1], ['width' => '1', 'height' => 1, 'image_format' => 1], ['width' => 1, 'height' => 1, 'image_format' => 1, 'x' => 1]] as $data) {
            try {
                GraphTemplateResize::fromArray($data);
                self::fail('A malformed resize was accepted.');
            } catch (GraphTemplateRejected $error) {
                self::assertSame(['Invalid command.', null], [$error->getMessage(), $error->field]);
            }
        }
    }
}
