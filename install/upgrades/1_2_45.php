<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Add the API token table (ADR 0016, decision 2).
 *
 * The table is new; no existing table is read or changed. It is confirmed
 * after it is created, including the unique token hash that authentication
 * relies on. Another engine, collation, column list or index stops the upgrade
 * before the version is recorded, so a rerun starts from the same place.
 */
function upgrade_to_1_2_45(): void
{
    db_install_execute(upgrade_api_token_table());
    $found = db_install_fetch_cell(
        'SELECT CONCAT_WS(\'|\', t.ENGINE, t.TABLE_COLLATION,
            (SELECT GROUP_CONCAT(c.COLUMN_NAME ORDER BY c.ORDINAL_POSITION) FROM information_schema.COLUMNS c
                WHERE c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME),
            (SELECT GROUP_CONCAT(CONCAT(s.INDEX_NAME, \':\', s.NON_UNIQUE, \':\', s.COLUMN_NAME) ORDER BY s.INDEX_NAME, s.SEQ_IN_INDEX) FROM information_schema.STATISTICS s
                WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA AND s.TABLE_NAME = t.TABLE_NAME))
        FROM information_schema.TABLES t WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = ?',
        array('user_api_token')
    );
    $expected = 'InnoDB|utf8mb4_unicode_ci|id,user_id,name,token_hash,credential_generation,created,expires,last_used,revoked|PRIMARY:0:id,token_hash:0:token_hash,user_id:1:user_id';
    if (($found['data'] ?? null) !== $expected) {
        throw new RuntimeException('Table user_api_token is missing or differs from the API token definition. Review it and rerun the upgrade; existing rows are not changed.');
    }
}

/** The same definition as cacti.sql; a test compares the two. */
function upgrade_api_token_table(): string
{
    return 'CREATE TABLE IF NOT EXISTS user_api_token (
  id int(10) unsigned NOT NULL AUTO_INCREMENT,
  user_id mediumint(8) unsigned NOT NULL,
  name varchar(100) NOT NULL,
  token_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  credential_generation char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created int(10) unsigned NOT NULL,
  expires int(10) unsigned NOT NULL,
  last_used int(10) unsigned DEFAULT NULL,
  revoked int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY token_hash (token_hash),
  KEY user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=Dynamic';
}
