<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Add the second-factor tables (ADR 0015, decision 8) and create the key file
 * that encrypts the secrets.
 *
 * The tables are new and additive; no existing table is read or changed. A
 * table is confirmed after it is created, and any other shape stops the
 * upgrade before the version is recorded, so a rerun starts from the same
 * place. The key file is created only on the primary and only when it does
 * not exist; if it cannot be created the upgrade still completes, the second
 * factor stays unavailable (it fails closed) and the log names the command
 * that creates the key.
 */
/** @param ?string $installation_root the installation whose include/config.php names the key; tests pass their own */
function upgrade_to_1_2_43(?string $installation_root = null): void
{
    foreach (upgrade_two_factor_tables() as $table => $definition) {
        db_install_execute($definition['create']);
        $found = db_install_fetch_cell(
            'SELECT CONCAT_WS(\'|\', t.ENGINE, t.TABLE_COLLATION,
                (SELECT GROUP_CONCAT(c.COLUMN_NAME ORDER BY c.ORDINAL_POSITION) FROM information_schema.COLUMNS c
                    WHERE c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME),
                (SELECT GROUP_CONCAT(s.COLUMN_NAME ORDER BY s.SEQ_IN_INDEX) FROM information_schema.STATISTICS s
                    WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA AND s.TABLE_NAME = t.TABLE_NAME AND s.INDEX_NAME = \'PRIMARY\'))
            FROM information_schema.TABLES t WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = ?',
            array($table)
        );
        $expected = 'InnoDB|utf8mb4_unicode_ci|' . implode(',', $definition['columns']) . '|' . implode(',', $definition['primary']);
        if (($found['data'] ?? null) !== $expected) {
            throw new RuntimeException('Table ' . $table . ' is missing or differs from the second-factor definition. Review it and rerun the upgrade; existing rows are not changed.');
        }
    }

    upgrade_two_factor_key($installation_root ?? dirname(__DIR__, 2));
}

/** Create the key file on the primary when it is missing; never replace one. */
function upgrade_two_factor_key(string $installation_root): void
{
    $message = \Kadupul\IdentityAccess\Infrastructure\Legacy\TwoFactorKeyProvisioning::forInstallation($installation_root);
    if ($message !== '' && function_exists('cacti_log')) {
        cacti_log($message, false, 'INSTALL');
    }
}

/**
 * The same definitions as cacti.sql; a test compares the two.
 *
 * @return array<string, array{create: string, columns: list<string>, primary: list<string>}>
 */
function upgrade_two_factor_tables(): array
{
    return array(
        'user_auth_two_factor' => array(
            'create' => 'CREATE TABLE IF NOT EXISTS user_auth_two_factor (
  user_id int(10) unsigned NOT NULL,
  secret varbinary(255) DEFAULT NULL,
  confirmed tinyint(3) unsigned NOT NULL DEFAULT 0,
  must_enrol tinyint(3) unsigned NOT NULL DEFAULT 0,
  last_step bigint(20) unsigned DEFAULT NULL,
  updated int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=Dynamic',
            'columns' => array('user_id', 'secret', 'confirmed', 'must_enrol', 'last_step', 'updated'),
            'primary' => array('user_id'),
        ),
        'user_auth_two_factor_recovery' => array(
            'create' => 'CREATE TABLE IF NOT EXISTS user_auth_two_factor_recovery (
  id int(10) unsigned NOT NULL AUTO_INCREMENT,
  user_id int(10) unsigned NOT NULL,
  code_hash varchar(255) NOT NULL,
  used int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (id),
  KEY user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=Dynamic',
            'columns' => array('id', 'user_id', 'code_hash', 'used'),
            'primary' => array('id'),
        ),
        'user_auth_two_factor_policy' => array(
            'create' => 'CREATE TABLE IF NOT EXISTS user_auth_two_factor_policy (
  group_id int(10) unsigned NOT NULL,
  enrol_by int(10) unsigned NOT NULL,
  PRIMARY KEY (group_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=Dynamic',
            'columns' => array('group_id', 'enrol_by'),
            'primary' => array('group_id'),
        ),
    );
}
