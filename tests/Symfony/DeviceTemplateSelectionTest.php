<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeviceTemplateSelectionTest extends TestCase
{
    private const string HASH = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    public function testASelectionIsAscendingAndKeepsEachRevision(): void
    {
        $selection = new DeviceTemplateSelection([9 => self::HASH, '3' => str_repeat('d', 64)]);
        self::assertSame([3, 9], $selection->ids());
        self::assertSame([3 => str_repeat('d', 64), 9 => self::HASH], $selection->revisions);
        self::assertSame([3, 9, 12], DeviceTemplateSelection::validateIds(['12', 3, '9']));
        self::assertCount(100, DeviceTemplateSelection::validateIds(range(1, 100)));
        self::assertSame([16777215], DeviceTemplateSelection::validateIds([16777215]));
    }

    /** @param array<mixed> $revisions */
    #[DataProvider('refusedSelections')]
    public function testASelectionOutsideTheContractIsRefused(array $revisions, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new DeviceTemplateSelection($revisions);
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function refusedSelections(): iterable
    {
        yield 'empty' => [[], 'Select between 1 and 100 device templates.'];
        yield 'too many' => [array_fill_keys(range(1, 101), self::HASH), 'Select between 1 and 100 device templates.'];
        yield 'id zero' => [[0 => self::HASH], 'Invalid device template selection.'];
        yield 'id beyond the column' => [[16777216 => self::HASH], 'Invalid device template selection.'];
        yield 'id not a number' => [['x' => self::HASH], 'Invalid device template selection.'];
        yield 'revision not a hash' => [[3 => 'stale'], 'Invalid device template selection.'];
        yield 'revision not text' => [[3 => 7], 'Invalid device template selection.'];
        yield 'revision in capitals' => [[3 => strtoupper(self::HASH)], 'Invalid device template selection.'];
    }

    public function testRepeatedOrMalformedIdsAreRefused(): void
    {
        foreach ([[1, 1], [1.5], ['01'], [[1]], ['a' => 1]] as $ids) {
            try {
                DeviceTemplateSelection::validateIds($ids);
                self::fail('The ids were accepted: ' . json_encode($ids));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testADuplicateTitleSubstitutesTheNameAndChecksTheColumnWidth(): void
    {
        self::assertSame('Edge (copy)', DeviceTemplateSelection::duplicateName('<template_title> (copy)', 'Edge'));
        self::assertSame('Copy of Edge, Edge', DeviceTemplateSelection::duplicateName('  Copy of <template_title>, <template_title> ', 'Edge'));
        self::assertSame('Fixed', DeviceTemplateSelection::duplicateName('Fixed', 'Edge'));
        self::assertSame(100, mb_strlen(DeviceTemplateSelection::duplicateName('<template_title>', str_repeat('é', 100))));
    }

    #[DataProvider('refusedFormats')]
    public function testARefusedTitleFormatNamesItsField(string $format, string $name, string $message): void
    {
        try {
            DeviceTemplateSelection::duplicateName($format, $name);
            self::fail('The format was accepted.');
        } catch (DeviceTemplateRejected $error) {
            self::assertSame([$message, 'title_format'], [$error->getMessage(), $error->field]);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function refusedFormats(): iterable
    {
        yield 'empty' => ['  ', 'Edge', 'Enter a value.'];
        yield 'two lines' => ["a\nb", 'Edge', 'Enter single-line text.'];
        yield 'invalid UTF-8' => ["\xff", 'Edge', 'Enter single-line text.'];
        yield 'longer than the field' => [str_repeat('x', 256), 'Edge', 'Enter single-line text.'];
        yield 'new name longer than the column' => ['<template_title> (copy)', str_repeat('n', 100), 'Each new name may have at most %count% characters.'];
    }
}
