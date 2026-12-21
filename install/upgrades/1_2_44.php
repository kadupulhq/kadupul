<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Widen foreign-key-like columns referencing graph_tree_items.id so they match
 * its bigint(20) unsigned type.
 *
 * automation_tree_rules.tree_item_id was mediumint(8) unsigned (clamping above
 * 16777215), while reports_items.branch_id and settings_tree.graph_tree_item_id
 * were int(10) unsigned (clamping above 4294967295). Columns already widened are
 * skipped without issuing DDL so reruns and fresh installs are no-ops. Any read
 * failure, negative value, or failed ALTER stops the upgrade before the version
 * is recorded.
 */
function upgrade_to_1_2_44(): void
{
    upgrade_widen_tree_item_id_columns();
}

function upgrade_widen_tree_item_id_columns(): void
{
    $ranks = array('tinyint' => 1, 'smallint' => 2, 'mediumint' => 3, 'int' => 4, 'bigint' => 5);
    $columns = array(
        array('automation_tree_rules', 'tree_item_id', 'bigint', "bigint(20) unsigned NOT NULL DEFAULT '0'"),
        array('reports_items', 'branch_id', 'bigint', "bigint(20) unsigned NOT NULL DEFAULT '0'"),
        array('settings_tree', 'graph_tree_item_id', 'bigint', "bigint(20) unsigned NOT NULL default '0'"),
    );

    foreach ($columns as list($table, $column, $type, $definition)) {
        $current = db_install_fetch_cell(
            'SELECT CONCAT_WS(\'|\', DATA_TYPE, COLUMN_TYPE) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            array($table, $column)
        );
        if ($current['status'] === DB_STATUS_ERROR) {
            throw new RuntimeException('The type of ' . $table . '.' . $column . ' could not be read. Rerun the upgrade.');
        }
        if (!is_string($current['data']) || $current['data'] === '') {
            continue;
        }

        list($data_type, $column_type) = array_pad(explode('|', strtolower($current['data']), 2), 2, '');
        $rank = $ranks[$data_type] ?? 0;
        if ($rank > $ranks[$type] || ($rank === $ranks[$type] && str_contains($column_type, 'unsigned'))) {
            continue;
        }

        $negative = db_install_fetch_cell('SELECT COUNT(*) FROM `' . $table . '` WHERE `' . $column . '` < 0');
        if ($negative['status'] === DB_STATUS_ERROR) {
            throw new RuntimeException('Table ' . $table . ' could not be read. Rerun the upgrade.');
        }
        if ((int) $negative['data'] > 0) {
            throw new RuntimeException('Column ' . $table . '.' . $column . ' holds negative ids, which widening would change to 0. Review them and rerun the upgrade.');
        }

        if (db_install_execute('ALTER TABLE `' . $table . '` MODIFY `' . $column . '` ' . $definition) === DB_STATUS_ERROR) {
            throw new RuntimeException('Column ' . $table . '.' . $column . ' could not be widened. Rerun the upgrade.');
        }
    }
}
