<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataTemplateSelection;

use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

test('a selection is held in id order as numbers', function (): void {
    $other = str_repeat('b', 64);
    $selection = new DataTemplateSelection(['16777215' => REVISION, 7 => $other]);
    expect($selection->revisions)->toBe([7 => $other, 16777215 => REVISION])
        ->and($selection->ids())->toBe([7, 16777215])
        ->and(DataTemplateSelection::validateIds(['9', 7, '7']))->toBe([7, 9])
        ->and(DataTemplateSelection::validateIds(range(1, 100)))->toHaveCount(100);
});

dataset('refused selections', function (): iterable {
    yield 'nothing selected' => [[]];
    yield 'more than one batch' => [array_fill(1, 101, REVISION)];
    yield 'no record' => [[0 => REVISION]];
    yield 'an id beyond the column' => [[16777216 => REVISION]];
    yield 'an id with a leading zero' => [['07' => REVISION]];
    yield 'an id that is text' => [['seven' => REVISION]];
    yield 'a revision of another type' => [[7 => 1]];
    yield 'a revision with a line break' => [[7 => REVISION . "\n"]];
});

test('a selection that is not one revision per template is refused', function (array $revisions): void {
    $this->expectExceptionObject(new \InvalidArgumentException('Invalid Data Template selection.'));
    new DataTemplateSelection($revisions);
})->with('refused selections');

dataset('refused ids', function (): iterable {
    yield 'nothing selected' => [[]];
    yield 'more than one batch' => [range(1, 101)];
    yield 'no record' => [[7, 0]];
    yield 'an id beyond the column' => [['16777216']];
    yield 'an id with a leading zero' => [['07']];
    yield 'a nested list' => [[[7]]];
});

test('ids that name no template are refused', function (array $ids): void {
    $this->expectExceptionObject(new \InvalidArgumentException('Invalid Data Template selection.'));
    DataTemplateSelection::validateIds($ids);
})->with('refused ids');

test('a revision covers the row and its use but not the order of its columns', function (): void {
    $row = ['id' => '7', 'hash' => 'abc', 'name' => 'Traffic'];
    $revision = DataTemplateSelection::revision($row, 2);
    expect($revision)->toMatch('/\A[a-f0-9]{64}\z/D')
        ->and(DataTemplateSelection::revision(array_reverse($row, true), 2))->toBe($revision)
        ->and(DataTemplateSelection::revision($row, 3))->not->toBe($revision)
        ->and(DataTemplateSelection::revision(['name' => 'Other'] + $row, 2))->not->toBe($revision);
});

test('a duplicate is named after its source', function (): void {
    expect(DataTemplateSelection::titleFormat(' ' . str_repeat('é', 255) . ' '))->toBe(str_repeat('é', 255))
        ->and(DataTemplateSelection::duplicateName('Copy of <template_title> ', 'Traffic'))->toBe('Copy of Traffic')
        ->and(DataTemplateSelection::duplicateName('<template_title>', str_repeat('é', 150)))->toBe(str_repeat('é', 150));
});

dataset('refused titles', function (): iterable {
    yield 'a line break' => [static fn(): string => DataTemplateSelection::titleFormat("a\nb"), 'Enter single-line text.'];
    yield 'text that is not UTF-8' => [static fn(): string => DataTemplateSelection::titleFormat("a\xffb"), 'Enter single-line text.'];
    yield 'nothing' => [static fn(): string => DataTemplateSelection::titleFormat(' '), 'Enter a title format.'];
    yield 'a long format' => [static fn(): string => DataTemplateSelection::titleFormat(str_repeat('é', 256)), 'Enter at most %count% characters.', ['%count%' => '255']];
    yield 'a source without a name' => [static fn(): string => DataTemplateSelection::duplicateName('<template_title>', ' '), 'Enter a title format.'];
    yield 'a name beyond the column' => [static fn(): string => DataTemplateSelection::duplicateName('<template_title>!', str_repeat('é', 150)), 'Duplicated Data Template names must be at most %count% characters.', ['%count%' => '150']];
});

test('a title no duplicate can have is refused at the format', function (\Closure $title, string $message, array $parameters = []): void {
    expect(fn() => $title())->toThrow(function (DataTemplateRejected $error) use (&$message, &$parameters): void {
        expect([$error->getMessage(), $error->field, $error->parameters])->toBe([$message, 'title_format', $parameters]);
    }, message: 'The title was accepted.');
})->with('refused titles');
