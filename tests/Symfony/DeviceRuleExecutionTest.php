<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Legacy {
    function automation_update_device(int $id): mixed
    {
        \Kadupul\Tests\DeviceRuleExecutionFixture::$calls[] = $id;
        return $id === 9 ? false : true;
    }
}

namespace Kadupul\Tests {
    use Kadupul\Automation\Infrastructure\Legacy\LegacyDeviceRules;

    test('existing rules execute once per selected device', function (): void {
        DeviceRuleExecutionFixture::$calls = [];
        (new LegacyDeviceRules())->apply([7,8]);
        expect(DeviceRuleExecutionFixture::$calls)->toBe([7,8]);
    });

    test('invalid selection is rejected before any rules', function (): void {
        DeviceRuleExecutionFixture::$calls = [];
        try {
            (new LegacyDeviceRules())->apply([7,'8']);
            self::fail('Invalid selection accepted');
        } catch (\InvalidArgumentException) {
            expect(DeviceRuleExecutionFixture::$calls)->toBe([]);
        }
    });

    test('failed rule result cannot report success', function (): void {
        $this->expectException(\RuntimeException::class);
        (new LegacyDeviceRules())->apply([9]);
    });
}
