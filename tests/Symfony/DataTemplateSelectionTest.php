<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DataTemplateSelectionTest extends TestCase
{
    private const string REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testASelectionIsHeldInIdOrderAsNumbers(): void
    {
        $other = str_repeat('b', 64);
        $selection = new DataTemplateSelection(['16777215' => self::REVISION, 7 => $other]);
        self::assertSame([7 => $other, 16777215 => self::REVISION], $selection->revisions);
        self::assertSame([7, 16777215], $selection->ids());
        self::assertSame([7, 9], DataTemplateSelection::validateIds(['9', 7, '7']));
        self::assertCount(100, DataTemplateSelection::validateIds(range(1, 100)));
    }

    /** @return iterable<string, array{array<int|string, mixed>}> */
    public static function refusedSelections(): iterable
    {
        yield 'nothing selected' => [[]];
        yield 'more than one batch' => [array_fill(1, 101, self::REVISION)];
        yield 'no record' => [[0 => self::REVISION]];
        yield 'an id beyond the column' => [[16777216 => self::REVISION]];
        yield 'an id with a leading zero' => [['07' => self::REVISION]];
        yield 'an id that is text' => [['seven' => self::REVISION]];
        yield 'a revision of another type' => [[7 => 1]];
        yield 'a revision with a line break' => [[7 => self::REVISION . "\n"]];
    }

    /** @param array<int|string, mixed> $revisions */
    #[DataProvider('refusedSelections')]
    public function testASelectionThatIsNotOneRevisionPerTemplateIsRefused(array $revisions): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException('Invalid Data Template selection.'));
        new DataTemplateSelection($revisions);
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function refusedIds(): iterable
    {
        yield 'nothing selected' => [[]];
        yield 'more than one batch' => [range(1, 101)];
        yield 'no record' => [[7, 0]];
        yield 'an id beyond the column' => [['16777216']];
        yield 'an id with a leading zero' => [['07']];
        yield 'a nested list' => [[[7]]];
    }

    /** @param array<mixed> $ids */
    #[DataProvider('refusedIds')]
    public function testIdsThatNameNoTemplateAreRefused(array $ids): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException('Invalid Data Template selection.'));
        DataTemplateSelection::validateIds($ids);
    }

    public function testARevisionCoversTheRowAndItsUseButNotTheOrderOfItsColumns(): void
    {
        $row = ['id' => '7', 'hash' => 'abc', 'name' => 'Traffic'];
        $revision = DataTemplateSelection::revision($row, 2);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/D', $revision);
        self::assertSame($revision, DataTemplateSelection::revision(array_reverse($row, true), 2));
        self::assertNotSame($revision, DataTemplateSelection::revision($row, 3));
        self::assertNotSame($revision, DataTemplateSelection::revision(['name' => 'Other'] + $row, 2));
    }

    public function testADuplicateIsNamedAfterItsSource(): void
    {
        self::assertSame(str_repeat('é', 255), DataTemplateSelection::titleFormat(' ' . str_repeat('é', 255) . ' '));
        self::assertSame('Copy of Traffic', DataTemplateSelection::duplicateName('Copy of <template_title> ', 'Traffic'));
        self::assertSame(str_repeat('é', 150), DataTemplateSelection::duplicateName('<template_title>', str_repeat('é', 150)));
    }

    /** @return iterable<string, array{\Closure(): string, string, 2?: array<string, string>}> */
    public static function refusedTitles(): iterable
    {
        yield 'a line break' => [static fn(): string => DataTemplateSelection::titleFormat("a\nb"), 'Enter single-line text.'];
        yield 'text that is not UTF-8' => [static fn(): string => DataTemplateSelection::titleFormat("a\xffb"), 'Enter single-line text.'];
        yield 'nothing' => [static fn(): string => DataTemplateSelection::titleFormat(' '), 'Enter a title format.'];
        yield 'a long format' => [static fn(): string => DataTemplateSelection::titleFormat(str_repeat('é', 256)), 'Enter at most %count% characters.', ['%count%' => '255']];
        yield 'a source without a name' => [static fn(): string => DataTemplateSelection::duplicateName('<template_title>', ' '), 'Enter a title format.'];
        yield 'a name beyond the column' => [static fn(): string => DataTemplateSelection::duplicateName('<template_title>!', str_repeat('é', 150)), 'Duplicated Data Template names must be at most %count% characters.', ['%count%' => '150']];
    }

    /**
     * @param \Closure(): string $title
     * @param array<string, string> $parameters
     */
    #[DataProvider('refusedTitles')]
    public function testATitleNoDuplicateCanHaveIsRefusedAtTheFormat(\Closure $title, string $message, array $parameters = []): void
    {
        try {
            $title();
            self::fail('The title was accepted.');
        } catch (DataTemplateRejected $error) {
            self::assertSame([$message, 'title_format', $parameters], [$error->getMessage(), $error->field, $error->parameters]);
        }
    }
}
