<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Add the Kadupul Graph scope grant table and grant the graph read realm to
 * the admin account. The realm alone shows nothing: an account also needs a
 * grant on a scope. The table is confirmed after it is created; another
 * engine, collation, column list or key, or a failed realm grant, stops the
 * upgrade before the version is recorded, so a rerun starts from the same place.
 */
function upgrade_to_1_2_46(): void
{
    db_install_execute(upgrade_graph_grant_table());
    $found = db_install_fetch_cell(
        'SELECT CONCAT_WS(\'|\', t.ENGINE, t.TABLE_COLLATION,
            (SELECT GROUP_CONCAT(CONCAT_WS(\':\', c.COLUMN_NAME, c.DATA_TYPE, c.IS_NULLABLE, c.COLLATION_NAME) ORDER BY c.ORDINAL_POSITION)
                FROM information_schema.COLUMNS c WHERE c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME),
            (SELECT GROUP_CONCAT(CONCAT_WS(\':\', s.INDEX_NAME, s.NON_UNIQUE, s.COLUMN_NAME) ORDER BY s.INDEX_NAME, s.SEQ_IN_INDEX)
                FROM information_schema.STATISTICS s WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA AND s.TABLE_NAME = t.TABLE_NAME))
        FROM information_schema.TABLES t WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = ?',
        array('kadupul_graph_grant')
    );
    $expected = 'InnoDB|utf8mb4_unicode_ci|principal_type:varchar:NO:ascii_bin,principal_id:int:NO,scope_id:char:NO:ascii_bin,effect:varchar:NO:ascii_bin,inherit:tinyint:NO,created:int:NO,created_by:mediumint:NO|PRIMARY:0:principal_type,PRIMARY:0:principal_id,PRIMARY:0:scope_id,PRIMARY:0:effect';
    if (($found['data'] ?? null) !== $expected) {
        throw new RuntimeException('Table kadupul_graph_grant is missing or differs from the graph grant definition. Review it and rerun the upgrade; existing rows are not changed.');
    }

    upgrade_graph_realm();
}

/** Graph Resources (31) for user 1, the admin account cacti.sql creates. A row that is already there is kept. */
function upgrade_graph_realm(): void
{
    $admin = db_install_fetch_cell('SELECT id FROM user_auth WHERE id = 1');
    if (empty($admin['data'])) {
        return;
    }
    db_install_execute('INSERT IGNORE INTO user_auth_realm (realm_id, user_id) VALUES (31, 1)');
    $granted = db_install_fetch_cell('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id = 31 AND user_id = 1');
    if ((int) ($granted['data'] ?? 0) !== 1) {
        throw new RuntimeException('The graph realm could not be granted to the admin account. Review user_auth_realm and rerun the upgrade.');
    }
}

/** The same definition as cacti.sql; a test compares the two. */
function upgrade_graph_grant_table(): string
{
    return 'CREATE TABLE IF NOT EXISTS kadupul_graph_grant (
  principal_type varchar(5) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  principal_id int(10) unsigned NOT NULL,
  scope_id char(29) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  effect varchar(5) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  inherit tinyint(3) unsigned NOT NULL,
  created int(10) unsigned NOT NULL,
  created_by mediumint(8) unsigned NOT NULL,
  PRIMARY KEY (principal_type,principal_id,scope_id,effect)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=Dynamic';
}
