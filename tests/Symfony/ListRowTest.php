<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Navigation\Contract\Administration\ListRow;
use PHPUnit\Framework\TestCase;

final class ListRowTest extends TestCase
{
    public function testOnlyRenderableValuesLeaveARow(): void
    {
        self::assertSame(
            ['id' => 7, 'ratio' => 1.5, 'name' => '<b>', 'absent' => null, 'on' => 1, 'off' => 0, 'nested' => '', 'object' => ''],
            ListRow::scalars(['id' => 7, 'ratio' => 1.5, 'name' => '<b>', 'absent' => null, 'on' => true, 'off' => false, 'nested' => ['secret'], 'object' => new \stdClass()]),
        );
    }
}
