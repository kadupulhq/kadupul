<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeviceTemplateSettingsTest extends TestCase
{
    public function testSettingsAreTrimmedAndKeepAStableRevision(): void
    {
        $settings = new DeviceTemplateSettings('  Edge é  ', ' router ');
        self::assertSame(['name' => 'Edge é', 'class' => 'router'], $settings->columns());
        $row = ['id' => 3, 'hash' => 'h', 'name' => 'Edge', 'class' => 'router'];
        self::assertSame(DeviceTemplateSettings::revision($row), DeviceTemplateSettings::revision(['id' => '3', 'hash' => 'h', 'name' => 'Edge', 'class' => 'router']));
        foreach (['id' => 4, 'hash' => 'x', 'name' => 'Other', 'class' => 'switch'] as $column => $value) {
            self::assertNotSame(DeviceTemplateSettings::revision($row), DeviceTemplateSettings::revision([$column => $value] + $row), $column);
        }
        // A column that is not a scalar is no stored value, so it cannot match a real revision.
        self::assertNotSame(DeviceTemplateSettings::revision($row), DeviceTemplateSettings::revision(['name' => ['Edge']] + $row));
        self::assertSame(100, mb_strlen(new DeviceTemplateSettings(str_repeat('é', 100), 'a')->name));
    }

    public function testARevisionCanAlsoCoverTheDevicesUsingTheTemplate(): void
    {
        $row = ['id' => 3, 'hash' => 'h', 'name' => 'Edge', 'class' => 'router'];
        self::assertNotSame(DeviceTemplateSettings::revision($row), DeviceTemplateSettings::revision($row, 0));
        self::assertSame(DeviceTemplateSettings::revision($row, 2), DeviceTemplateSettings::revision($row, 2));
        self::assertNotSame(DeviceTemplateSettings::revision($row, 2), DeviceTemplateSettings::revision($row, 3));
    }

    #[DataProvider('refusals')]
    public function testRefusedValuesNameTheirField(array $data, string $field, string $message): void
    {
        try {
            DeviceTemplateSettings::fromArray($data);
            self::fail('The value was accepted.');
        } catch (DeviceTemplateRejected $error) {
            self::assertSame([$field, $message], [$error->field, $error->getMessage()]);
        }
    }

    public static function refusals(): iterable
    {
        $good = ['name' => 'Edge', 'class' => 'router'];
        yield 'name missing' => [['class' => 'router'], 'name', 'Enter single-line text.'];
        yield 'class not text' => [['class' => 5] + $good, 'class', 'Enter single-line text.'];
        yield 'empty name' => [['name' => ' '] + $good, 'name', 'Enter a value.'];
        yield 'empty class' => [['class' => ''] + $good, 'class', 'Enter a value.'];
        yield 'control character' => [['name' => "a\nb"] + $good, 'name', 'Enter single-line text.'];
        yield 'invalid UTF-8' => [['name' => "\xff"] + $good, 'name', 'Enter single-line text.'];
        yield 'name too long' => [['name' => str_repeat('n', 101)] + $good, 'name', 'Enter at most %count% characters.'];
        yield 'class too long' => [['class' => str_repeat('c', 41)] + $good, 'class', 'Enter at most %count% characters.'];
    }
}
