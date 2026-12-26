<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\CatalogPage;

use Kadupul\Navigation\Contract\Management\CatalogPage;

test('stored zero empty and null values remain distinct', function (): void {
    $rows = [['id' => 4294967296, 'zero' => 0, 'empty' => '', 'null' => null, 'fraction' => 1.25, 'literal' => '<b>']];
    $page = CatalogPage::fromRows($rows, null);
    expect($page->records)->toBe($rows)
        ->and($page->parentName)->toBe('')
        ->and(CatalogPage::fromRows([], '0')->parentName)->toBe('0');
});

dataset('invalid values', function (): iterable {
    yield 'nested array' => [[['private' => 'credential-canary']], 'parent'];
    yield 'object' => [[new \stdClass()], 'parent'];
    yield 'boolean driver value' => [[false], 'parent'];
    yield 'invalid parent' => [[], ['credential-canary']];
});

test('unexpected driver shapes fail before rendering', function (array $values, mixed $parent): void {
    $this->expectException(\UnexpectedValueException::class);
    CatalogPage::fromRows($values === [] ? [] : [['value' => $values[0]]], $parent);
})->with('invalid values');
