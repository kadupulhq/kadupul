<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceTemplateSelection;

use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSelection;

const HASH = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

test('a selection is ascending and keeps each revision', function (): void {
    $selection = new DeviceTemplateSelection([9 => HASH, '3' => str_repeat('d', 64)]);
    expect($selection->ids())->toBe([3, 9])
        ->and($selection->revisions)->toBe([3 => str_repeat('d', 64), 9 => HASH])
        ->and(DeviceTemplateSelection::validateIds(['12', 3, '9']))->toBe([3, 9, 12])
        ->and(DeviceTemplateSelection::validateIds(range(1, 100)))->toHaveCount(100)
        ->and(DeviceTemplateSelection::validateIds([16777215]))->toBe([16777215]);
});

test('a selection outside the contract is refused', function (array $revisions, string $message): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage($message);
    new DeviceTemplateSelection($revisions);
})->with('refused selections');

dataset('refused selections', function (): iterable {
    yield 'empty' => [[], 'Select between 1 and 100 device templates.'];
    yield 'too many' => [array_fill_keys(range(1, 101), HASH), 'Select between 1 and 100 device templates.'];
    yield 'id zero' => [[0 => HASH], 'Invalid device template selection.'];
    yield 'id beyond the column' => [[16777216 => HASH], 'Invalid device template selection.'];
    yield 'id not a number' => [['x' => HASH], 'Invalid device template selection.'];
    yield 'revision not a hash' => [[3 => 'stale'], 'Invalid device template selection.'];
    yield 'revision not text' => [[3 => 7], 'Invalid device template selection.'];
    yield 'revision in capitals' => [[3 => strtoupper(HASH)], 'Invalid device template selection.'];
});

test('repeated or malformed ids are refused', function (): void {
    foreach ([[1, 1], [1.5], ['01'], [[1]], ['a' => 1]] as $ids) {
        expect(fn() => DeviceTemplateSelection::validateIds($ids))->toThrow(\InvalidArgumentException::class, message: 'The ids were accepted: ' . json_encode($ids));
    }
});

test('a duplicate title substitutes the name and checks the column width', function (): void {
    expect(DeviceTemplateSelection::duplicateName('<template_title> (copy)', 'Edge'))->toBe('Edge (copy)')
        ->and(DeviceTemplateSelection::duplicateName('  Copy of <template_title>, <template_title> ', 'Edge'))->toBe('Copy of Edge, Edge')
        ->and(DeviceTemplateSelection::duplicateName('Fixed', 'Edge'))->toBe('Fixed')
        ->and(mb_strlen(DeviceTemplateSelection::duplicateName('<template_title>', str_repeat('é', 100))))->toBe(100);
});

test('a refused title format names its field', function (string $format, string $name, string $message): void {
    expect(fn() => DeviceTemplateSelection::duplicateName($format, $name))->toThrow(function (DeviceTemplateRejected $error) use (&$message): void {
        expect([$error->getMessage(), $error->field])->toBe([$message, 'title_format']);
    }, message: 'The format was accepted.');
})->with('refused formats');

dataset('refused formats', function (): iterable {
    yield 'empty' => ['  ', 'Edge', 'Enter a value.'];
    yield 'two lines' => ["a\nb", 'Edge', 'Enter single-line text.'];
    yield 'invalid UTF-8' => ["\xff", 'Edge', 'Enter single-line text.'];
    yield 'longer than the field' => [str_repeat('x', 256), 'Edge', 'Enter single-line text.'];
    yield 'new name longer than the column' => ['<template_title> (copy)', str_repeat('n', 100), 'Each new name may have at most %count% characters.'];
});
