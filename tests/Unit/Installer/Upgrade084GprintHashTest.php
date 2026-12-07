<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

/**
 * The 0.8.4 upgrade stores a hash on every GPRINT preset. It built the
 * parameter array as a separate statement, so the UPDATE ran with two
 * placeholders and no values. The upgrade function runs here from its shipped
 * source in its own namespace, with a recording stand-in for the installer's
 * database layer, so the stand-ins cannot shadow the real functions.
 */
final class Upgrade084GprintHashTest extends TestCase
{
    public function testEveryGprintReceivesItsHashAndIdAsParameters(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/install/upgrades/0_8_4.php');
        self::assertIsString($source);
        $function = \test_php_function_source($source, 'upgrade_to_0_8_4');
        eval('namespace Kadupul\Tests\Upgrade084 {'
            . ' function db_install_drop_table() {} function db_install_drop_column() {} function db_install_add_column() {} function db_install_add_key() {}'
            . ' function db_column_exists() { return false; } function db_table_exists() { return false; } function db_fetch_cell_prepared() { return \'\'; }'
            . ' function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }'
            . ' function db_install_execute($sql, $params = array(), $log = true) { $GLOBALS[\'upgrade084\'][] = array($sql, $params); return true; }'
            . ' function db_install_fetch_assoc($sql, $params = array()) { return array(\'data\' => str_contains($sql, \'FROM graph_templates_gprint\') ? array(array(\'id\' => 4), array(\'id\' => 9)) : false); }'
            . ' function get_hash_gprint($id) { return \'gprint-hash-\' . $id; }'
            . ' function generate_hash() { return \'generated\'; }'
            . $function . ' }');
        $GLOBALS['upgrade084'] = [];

        \Kadupul\Tests\Upgrade084\upgrade_to_0_8_4();

        $updates = array_values(array_filter($GLOBALS['upgrade084'], static fn(array $call): bool => str_starts_with($call[0], 'UPDATE graph_templates_gprint SET hash=?')));
        self::assertSame([['gprint-hash-4', 4], ['gprint-hash-9', 9]], array_map(static fn(array $call): array => $call[1], $updates));
        foreach ($updates as $call) {
            self::assertSame(substr_count($call[0], '?'), count($call[1]), 'one value per placeholder');
        }
        unset($GLOBALS['upgrade084']);
    }
}
