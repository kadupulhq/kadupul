<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Make the Boost data source assignment table durable and keyed by partition.
 *
 * Boost workers read their assigned sources by (process_handler,
 * local_data_id), so the table moves from MEMORY, or the InnoDB shape Boost
 * created at run time, to InnoDB with that primary key. Assignment rows are
 * kept: ALTER TABLE copies them, and a NULL partition becomes 0, which is the
 * column's default. Only the two known earlier shapes are changed. Any other
 * shape, and any failed statement, stops the upgrade before the version is
 * recorded, so a rerun starts from whatever the last statement left.
 */
function upgrade_to_1_2_42(): void
{
    $table = 'poller_output_boost_local_data_ids';

    $exists = db_install_fetch_cell(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table]
    );
    if (($exists['status'] ?? DB_STATUS_ERROR) === DB_STATUS_ERROR || !is_numeric($exists['data'] ?? null)) {
        throw new RuntimeException('The Boost assignment table could not be inspected. Rerun the upgrade after correcting the database error.');
    }

    if ((int) $exists['data'] === 0) {
        if (db_install_execute(upgrade_boost_assignment_table_definition()) !== DB_STATUS_SUCCESS) {
            throw new RuntimeException('The Boost assignment table could not be created. Rerun the upgrade after correcting the database error.');
        }
    } elseif (upgrade_boost_assignment_table_shape() !== upgrade_boost_assignment_table_expected_shape()) {
        upgrade_boost_convert_assignment_table($table);
    }

    if (upgrade_boost_assignment_table_shape() !== upgrade_boost_assignment_table_expected_shape()) {
        throw new RuntimeException('Table poller_output_boost_local_data_ids differs from its required InnoDB definition with primary key (process_handler, local_data_id). Review it and rerun the upgrade; its rows were kept.');
    }
}

/** The definition in cacti.sql; a test compares the two. */
function upgrade_boost_assignment_table_definition(): string
{
    return 'CREATE TABLE IF NOT EXISTS poller_output_boost_local_data_ids (
  local_data_id int(10) unsigned NOT NULL DEFAULT 0,
  process_handler int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY USING BTREE (process_handler, local_data_id)
) ENGINE=InnoDB ROW_FORMAT=Dynamic';
}

function upgrade_boost_assignment_table_expected_shape(): string
{
    return 'INNODB|DYNAMIC|local_data_id:int:unsigned:NO:0,process_handler:int:unsigned:NO:0|PRIMARY:process_handler,local_data_id';
}

/**
 * Engine, row format, columns and every index of the assignment table, in a
 * form that MySQL and MariaDB report alike. False when it cannot be read.
 */
function upgrade_boost_assignment_table_shape(): string|false
{
    $shape = db_install_fetch_cell(
        "SELECT CONCAT_WS('|', UPPER(t.ENGINE), UPPER(t.ROW_FORMAT),
            (SELECT GROUP_CONCAT(CONCAT_WS(':', c.COLUMN_NAME, c.DATA_TYPE,
                    IF(c.COLUMN_TYPE LIKE '%unsigned%', 'unsigned', 'signed'), c.IS_NULLABLE,
                    IFNULL(TRIM(BOTH '\\'' FROM c.COLUMN_DEFAULT), 'NULL'))
                ORDER BY c.ORDINAL_POSITION SEPARATOR ',')
                FROM information_schema.COLUMNS c
                WHERE c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME),
            (SELECT GROUP_CONCAT(i.definition ORDER BY i.INDEX_NAME SEPARATOR ';')
                FROM (SELECT s.INDEX_NAME, CONCAT(s.INDEX_NAME, ':', GROUP_CONCAT(s.COLUMN_NAME ORDER BY s.SEQ_IN_INDEX SEPARATOR ',')) AS definition
                    FROM information_schema.STATISTICS s
                    WHERE s.TABLE_SCHEMA = DATABASE() AND s.TABLE_NAME = ?
                    GROUP BY s.INDEX_NAME) AS i))
        FROM information_schema.TABLES t
        WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = ?",
        ['poller_output_boost_local_data_ids', 'poller_output_boost_local_data_ids']
    );

    if (($shape['status'] ?? DB_STATUS_ERROR) === DB_STATUS_ERROR || !is_string($shape['data'] ?? null)) {
        return false;
    }

    return $shape['data'];
}

/**
 * Convert one of the two known earlier shapes in a single ALTER TABLE, which
 * copies every row into the new definition or leaves the table unchanged.
 */
function upgrade_boost_convert_assignment_table(string $table): void
{
    $primary = db_install_fetch_cell(
        'SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
        [$table, 'PRIMARY']
    );
    if (($primary['status'] ?? DB_STATUS_ERROR) === DB_STATUS_ERROR) {
        throw new RuntimeException('The Boost assignment table could not be inspected. Rerun the upgrade after correcting the database error.');
    }
    if ($primary['data'] !== 'local_data_id' && $primary['data'] !== 'process_handler,local_data_id') {
        throw new RuntimeException('Table poller_output_boost_local_data_ids has a primary key this upgrade does not recognise. Review it and rerun the upgrade; its rows were kept.');
    }

    // NOT NULL below would turn a NULL partition into 0 with only a warning
    // in a relaxed session and an error in a strict one; set it explicitly.
    if (db_install_execute('UPDATE ' . $table . ' SET process_handler = 0 WHERE process_handler IS NULL') !== DB_STATUS_SUCCESS) {
        throw new RuntimeException('The Boost assignment table could not be prepared for conversion. Rerun the upgrade after correcting the database error.');
    }

    $changes = [
        'MODIFY local_data_id int(10) unsigned NOT NULL DEFAULT 0',
        'MODIFY process_handler int(10) unsigned NOT NULL DEFAULT 0',
    ];
    if ($primary['data'] === 'local_data_id') {
        $changes[] = 'DROP PRIMARY KEY';
        $changes[] = 'ADD PRIMARY KEY USING BTREE (process_handler, local_data_id)';
    }
    if (db_index_exists($table, 'process_handler')) {
        $changes[] = 'DROP INDEX process_handler';
    }

    if (db_install_execute('ALTER TABLE ' . $table . ' ' . implode(', ', $changes) . ', ENGINE=InnoDB ROW_FORMAT=Dynamic') !== DB_STATUS_SUCCESS) {
        throw new RuntimeException('The Boost assignment table could not be converted to InnoDB. Rerun the upgrade after correcting the database error; its rows were kept.');
    }
}
