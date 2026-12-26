<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\TableCatalog;

use Kadupul\Platform\Application\Port\TableCatalog;
use Kadupul\Platform\Domain\Schema\TableStatus;

test('names keep their read order and stay strings', function (): void {
    $status = new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 0);

    // PHP turns the key "123" into an int; names() must still hand back a string.
    expect(new TableCatalog(['host' => $status, '123' => $status, 'Host' => $status])->names())->toBe(['host', '123', 'Host']);
});

test('an empty catalog has no names', function (): void {
    expect(new TableCatalog([])->names())->toBe([]);
});
