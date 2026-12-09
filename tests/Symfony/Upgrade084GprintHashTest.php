<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The 0.8.4 upgrade stores a hash on every GPRINT preset. It built the
 * parameter array as a separate statement, so the UPDATE ran with two
 * placeholders and no values. The shipped upgrade file is loaded as is in its
 * own process (so its global functions and the stand-ins below cannot collide
 * with other tests) and its database calls are recorded.
 */
final class Upgrade084GprintHashTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEveryGprintReceivesItsHashAndIdAsParameters(): void
    {
        $GLOBALS['upgrade084'] = [];
        eval('function db_install_drop_table() {} function db_install_drop_column() {} function db_install_add_column() {} function db_install_add_key() {}'
            . ' function db_column_exists() { return false; } function db_table_exists() { return false; } function db_fetch_cell_prepared() { return \'\'; }'
            . ' function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }'
            . ' function db_install_execute($sql, $params = array(), $log = true) { $GLOBALS[\'upgrade084\'][] = array($sql, $params); return true; }'
            . ' function db_install_fetch_assoc($sql, $params = array()) { return array(\'data\' => str_contains($sql, \'FROM graph_templates_gprint\') ? array(array(\'id\' => 4), array(\'id\' => 9)) : false); }'
            . ' function get_hash_gprint($id) { return \'gprint-hash-\' . $id; }'
            . ' function generate_hash() { return \'generated\'; }');
        require dirname(__DIR__, 2) . '/install/upgrades/0_8_4.php';

        \upgrade_to_0_8_4();

        $updates = array_values(array_filter($GLOBALS['upgrade084'], static fn(array $call): bool => str_starts_with($call[0], 'UPDATE graph_templates_gprint SET hash=?')));
        self::assertSame([['gprint-hash-4', 4], ['gprint-hash-9', 9]], array_map(static fn(array $call): array => $call[1], $updates));
        foreach ($updates as $call) {
            self::assertSame(substr_count($call[0], '?'), count($call[1]), 'one value per placeholder');
        }
    }
}
