<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AggregateTemplateSelectionTest extends TestCase
{
    private const string HASH = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    public function testASelectionIsAscendingAndKeepsEachRevision(): void
    {
        $selection = new AggregateTemplateSelection([9 => self::HASH, '3' => str_repeat('d', 64)]);
        self::assertSame([3, 9], $selection->ids());
        self::assertSame([3 => str_repeat('d', 64), 9 => self::HASH], $selection->revisions);
        self::assertSame([3, 9, 12], AggregateTemplateSelection::validateIds(['12', 3, '9']));
        self::assertCount(100, AggregateTemplateSelection::validateIds(range(1, 100)));
        self::assertSame([4294967295], AggregateTemplateSelection::validateIds(['4294967295']));
    }

    /** @param array<mixed> $revisions */
    #[DataProvider('refusedSelections')]
    public function testASelectionOutsideTheContractIsRefused(array $revisions, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new AggregateTemplateSelection($revisions);
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function refusedSelections(): iterable
    {
        yield 'empty' => [[], 'Select between 1 and 100 aggregate templates.'];
        yield 'too many' => [array_fill_keys(range(1, 101), self::HASH), 'Select between 1 and 100 aggregate templates.'];
        yield 'id zero' => [[0 => self::HASH], 'Invalid aggregate template selection.'];
        yield 'id beyond the column' => [[4294967296 => self::HASH], 'Invalid aggregate template selection.'];
        yield 'id not a number' => [['x' => self::HASH], 'Invalid aggregate template selection.'];
        yield 'revision not a hash' => [[3 => 'stale'], 'Invalid aggregate template selection.'];
        yield 'revision not text' => [[3 => 7], 'Invalid aggregate template selection.'];
        yield 'revision in capitals' => [[3 => strtoupper(self::HASH)], 'Invalid aggregate template selection.'];
    }

    public function testRepeatedOrMalformedIdsAreRefused(): void
    {
        foreach ([[1, 1], [1.5], ['01'], [[1]], ['a' => 1]] as $ids) {
            try {
                AggregateTemplateSelection::validateIds($ids);
                self::fail('The ids were accepted: ' . json_encode($ids));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testTheRevisionCoversEveryTemplateColumnAndTheGraphCount(): void
    {
        $row = ['id' => '3', 'name' => 'Edge', 'graph_template_id' => '1', 'gprint_prefix' => '', 'gprint_format' => '', 'graph_type' => '0', 'total' => '0', 'total_type' => '0', 'total_prefix' => '', 'order_type' => '0', 'user_id' => '1'];
        $revision = AggregateTemplateSelection::revision($row, 2);
        self::assertSame(1, preg_match('/\A[a-f0-9]{64}\z/D', $revision));
        self::assertSame($revision, AggregateTemplateSelection::revision($row, 2));
        self::assertNotSame($revision, AggregateTemplateSelection::revision($row, 3));
        foreach (AggregateTemplateSelection::REVISION_COLUMNS as $column) {
            self::assertNotSame($revision, AggregateTemplateSelection::revision([$column => 'changed'] + $row, 2), $column);
        }
        // A column that is not text or a number counts as absent.
        self::assertNotSame($revision, AggregateTemplateSelection::revision(['name' => ['x']] + $row, 2));
        // The created timestamp is not part of the revision.
        self::assertSame($revision, AggregateTemplateSelection::revision($row + ['created' => 'x'], 2));
    }
}
