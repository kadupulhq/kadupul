<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Domain\Settings\SettingsField;
use Kadupul\Platform\Domain\Settings\SettingsPage;
use Kadupul\Platform\Domain\Settings\SettingsSaveResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The settings worker runs plugin code, so the Symfony side rebuilds its
 * answer only from the exact shape the worker produces. Anything else is
 * refused before it can reach the template, and a secret never carries a value.
 */
final class SettingsAnswerShapeTest extends TestCase
{
    public function testAWellFormedFieldSurvivesTheRoundTrip(): void
    {
        $row = self::field();
        $field = SettingsField::fromArray($row);

        self::assertSame($row, $field->toArray());
        self::assertSame(['a', 'b'], $field->value);
        self::assertSame(['min_range' => 1], $field->filterOptions);
        self::assertTrue($field->regex);
        self::assertSame([['name' => 'item_one', 'label' => 'One', 'value' => 'on']], $field->items);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedFields(): iterable
    {
        $row = self::field();
        yield 'keys out of order' => [array_reverse($row, true)];
        yield 'label that is not text' => [array_replace($row, ['label' => 5])];
        yield 'oversized description' => [array_replace($row, ['description' => str_repeat('x', 65536)])];
        yield 'value that is a map' => [array_replace($row, ['value' => ['a' => 'b']])];
        yield 'value list with a number' => [array_replace($row, ['value' => ['a', 1]])];
        yield 'value that is a number' => [array_replace($row, ['value' => 5])];
        yield 'options that are a map' => [array_replace($row, ['options' => ['x' => ['value' => 'a', 'label' => 'A']]])];
        yield 'option without a label' => [array_replace($row, ['options' => [['value' => 'a']]])];
        yield 'secret that is not a flag' => [array_replace($row, ['secret' => 'yes'])];
        yield 'expression flag that is not a flag' => [array_replace($row, ['regex' => 'on'])];
        yield 'filter option with a numeric key' => [array_replace($row, ['filter_options' => [1]])];
        yield 'item without a value' => [array_replace($row, ['items' => [['name' => 'item_one', 'label' => 'One']]])];
        yield 'item with an unusable name' => [array_replace($row, ['items' => [['name' => '../x', 'label' => 'One', 'value' => 'on']]])];
        yield 'unusable field name' => [array_replace($row, ['name' => 'a b'])];
        yield 'unusable method' => [array_replace($row, ['method' => 'Drop-Array'])];
        yield 'secret carrying its stored value' => [array_replace($row, ['secret' => true, 'value' => null, 'stored' => 'stored-secret'])];
        yield 'secret carrying a value' => [array_replace($row, ['secret' => true, 'value' => 'typed', 'stored' => ''])];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('malformedFields')]
    public function testAMalformedFieldIsRefused(array $row): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SettingsField::fromArray($row);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedPages(): iterable
    {
        $page = self::page();
        yield 'no tabs' => [array_replace($page, ['tabs' => []])];
        yield 'tab that is not listed' => [array_replace($page, ['tab' => 'removed'])];
        yield 'tab name outside the grammar' => [array_replace($page, ['tabs' => ['general' => 'General', '../x' => 'X']])];
        yield 'missing page label' => [array_replace($page, ['labels' => ['title' => 'Settings']])];
        yield 'tab label that is not text' => [array_replace($page, ['tabs' => ['general' => 5]])];
    }

    /** @param array<string, mixed> $page */
    #[DataProvider('malformedPages')]
    public function testAMalformedPageIsRefused(array $page): void
    {
        self::assertNotNull(SettingsPage::fromArray(self::page()));
        $this->expectException(\InvalidArgumentException::class);
        SettingsPage::fromArray($page);
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedResults(): iterable
    {
        $result = ['status' => 'saved', 'messages' => [['level' => 'info', 'text' => 'Save Successful.']], 'invalid' => ['site_name'], 'followup' => false];
        yield 'unknown status' => [array_replace($result, ['status' => 'partly'])];
        yield 'followup that is not a flag' => [array_replace($result, ['followup' => 'no'])];
        yield 'message at an unknown level' => [array_replace($result, ['messages' => [['level' => 'debug', 'text' => 'x']]])];
        yield 'message without text' => [array_replace($result, ['messages' => [['level' => 'info']]])];
        yield 'invalid name outside the grammar' => [array_replace($result, ['invalid' => ['a b']])];
    }

    #[DataProvider('malformedResults')]
    public function testAMalformedSaveResultIsRefused(mixed $result): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SettingsSaveResult::fromArray($result);
    }

    public function testAResultStatusMustBeKnownEvenWhenBuiltDirectly(): void
    {
        self::assertSame('invalid', (new SettingsSaveResult('invalid', [], ['site_name'], false))->status);
        $this->expectException(\InvalidArgumentException::class);
        new SettingsSaveResult('saved-ish', [], [], false);
    }

    /** @return array<string, mixed> */
    private static function field(): array
    {
        return [
            'name' => 'fixture_list', 'method' => 'drop_multi', 'label' => 'List', 'description' => '', 'value' => ['a', 'b'], 'stored' => 'a,b',
            'options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']],
            'items' => [['name' => 'item_one', 'label' => 'One', 'value' => 'on']], 'max_length' => null, 'secret' => false,
            'filter' => FILTER_VALIDATE_INT, 'filter_options' => ['min_range' => 1], 'binary' => false, 'locked' => false, 'rows' => 5, 'columns' => 50,
            'regex' => true,
        ];
    }

    /** @return array<string, mixed> */
    private static function page(): array
    {
        return ['tabs' => ['general' => 'General'], 'tab' => 'general', 'fields' => [self::field()],
            'labels' => ['title' => 'Settings', 'save' => 'Save', 'test_email' => 'Send', 'test_email_results' => 'Results', 'local_paths' => 'Local'],
            'local_paths' => false];
    }
}
