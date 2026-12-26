<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\FunctionsFreeze;

use function Kadupul\Tools\FunctionsInventory\find_unlisted_functions;

require_once dirname(__DIR__, 2) . '/tools/functions-inventory.php';

// lib/functions.php is being decomposed into modules under src/. It may shrink
// but must not grow, so every function it declares has to appear in the
// committed inventory index.

beforeEach(function (): void {
    $this->scratch = '';
});

afterEach(function (): void {
    if ($this->scratch !== '') {
        exec('rm -rf ' . escapeshellarg($this->scratch));
    }
});

test('lib functions declares nothing the inventory does not list', function (): void {
    $unlisted = find_unlisted_functions(dirname(__DIR__, 2));

    expect($unlisted)->toBe([], 'lib/functions.php is frozen while it is decomposed, and declares ' . implode(', ', $unlisted)
        . ' which docs/migration/functions-inventory/index.json does not list. Put new code in a module under src/'
        . ' (Domain, Application or Infrastructure, by layer) and call it from the legacy page. Do not add the name to'
        . ' the index to make this pass; see docs/migration/functions-inventory/README.md.');
});

test('guard fails when a function is added', function (): void {
    $root = copyOfInventoryInputs();
    file_put_contents($root . '/lib/functions.php', "\nfunction freshly_added_helper() {}\n", FILE_APPEND);

    expect(find_unlisted_functions($root))->toBe(['freshly_added_helper']);
});

test('guard fails when a conditional function is added', function (): void {
    $root = copyOfInventoryInputs();
    file_put_contents($root . '/lib/functions.php', "\nif (!function_exists('late_shim')) {\n    function late_shim() {}\n}\n", FILE_APPEND);

    expect(find_unlisted_functions($root))->toBe(['late_shim']);
});

test('guard allows removing a function', function (): void {
    $root = copyOfInventoryInputs();
    $source = (string) file_get_contents($root . '/lib/functions.php');
    $source = preg_replace('/^function padleft\(.*?^}\n/ms', '', $source, 1, $count);
    expect($count)->toBe(1);
    file_put_contents($root . '/lib/functions.php', $source);

    expect(find_unlisted_functions($root))->toBe([]);
});

function copyOfInventoryInputs(): string
{
    $root = dirname(__DIR__, 2);
    test()->scratch = sys_get_temp_dir() . '/functions-freeze-' . bin2hex(random_bytes(6));
    mkdir(test()->scratch . '/lib', 0775, true);
    mkdir(test()->scratch . '/docs/migration/functions-inventory', 0775, true);
    copy($root . '/lib/functions.php', test()->scratch . '/lib/functions.php');
    copy($root . '/docs/migration/functions-inventory/index.json', test()->scratch . '/docs/migration/functions-inventory/index.json');

    return test()->scratch;
}
