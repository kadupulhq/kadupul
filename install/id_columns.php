<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Widens id columns to the type of the id they hold. A column that is already
 * as wide is left alone, so a rerun changes nothing, and a missing column is
 * skipped. A failed read or a negative id, which the upgrade session would
 * clamp to 0, stops the upgrade before the version is recorded.
 *
 * @param list<array{string, string, string, string}> $columns table, column, required type and full definition
 */
function db_install_widen_id_columns(array $columns): void
{
    $ranks = array('tinyint' => 1, 'smallint' => 2, 'mediumint' => 3, 'int' => 4, 'bigint' => 5);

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
