<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\ListRow;

use Kadupul\Navigation\Contract\Administration\ListRow;

test('only renderable values leave a row', function (): void {
    expect(ListRow::scalars(['id' => 7, 'ratio' => 1.5, 'name' => '<b>', 'absent' => null, 'on' => true, 'off' => false, 'nested' => ['secret'], 'object' => new \stdClass()]))->toBe(['id' => 7, 'ratio' => 1.5, 'name' => '<b>', 'absent' => null, 'on' => 1, 'off' => 0, 'nested' => '', 'object' => '']);
});
