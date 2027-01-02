<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Database setup for the acceptance harness. Connection details come from the
// environment so that no password appears in a process list.
//
//   load <cacti.sql> <version>     load an empty database and mark it installed
//   template <name> <realm>...     add a local account that holds these realms
//   activate <name>                clear the forced password change
//   user-id <name>                 print the account id

if (PHP_SAPI !== 'cli') {
    exit(1);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(
    (string) getenv('KG_DB_HOST'),
    (string) getenv('KG_DB_USER'),
    (string) getenv('KG_DB_PASS'),
    (string) getenv('KG_DB_NAME'),
    (int) getenv('KG_DB_PORT'),
);
$db->set_charset('utf8mb4');

$drain = static function (mysqli $db): void {
    do {
        $result = $db->store_result();
        if ($result instanceof mysqli_result) {
            $result->free();
        }
    } while ($db->more_results() && $db->next_result());
};

switch ($argv[1] ?? '') {
    case 'load':
        // Never load over existing data: an external server may be given.
        if ($db->query('SHOW TABLES')->num_rows !== 0) {
            fwrite(STDERR, "refusing to load into a database that already has tables\n");
            exit(1);
        }
        // DELIMITER is a command of the mariadb client, not of the server: it
        // marks the trigger bodies, each of which is sent as one statement.
        $delimiter = ';';
        $pending = '';
        $flush = static function () use ($db, $drain, &$pending): void {
            if (preg_match('/^\s*(?!--|\/\*)\S/m', $pending) === 1) {
                $db->multi_query($pending);
                $drain($db);
            }
            $pending = '';
        };
        foreach (file($argv[2]) ?: [] as $line) {
            if (preg_match('/^DELIMITER\s+(\S+)\s*$/', $line, $match) === 1) {
                $flush();
                $delimiter = $match[1];
                continue;
            }
            if ($delimiter !== ';' && str_ends_with(rtrim($line), $delimiter)) {
                $pending .= substr(rtrim($line), 0, -strlen($delimiter));
                $db->query($pending);
                $pending = '';
                continue;
            }
            $pending .= $line;
        }
        $flush();
        $statement = $db->prepare("UPDATE version SET cacti = ? WHERE cacti = 'new_install'");
        $statement->execute([$argv[3]]);
        $db->query("REPLACE INTO settings (name, value) VALUES ('install_complete', '1')");
        // The shipped administrator must change its password before any use,
        // also as the console's acting operator.
        $db->query("UPDATE user_auth SET must_change_password = '' WHERE username = 'admin'");
        break;
    case 'template':
        // A hash of a value that is thrown away: tokens need an account with a
        // credential, and nobody can sign in with this one.
        $hash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
        $statement = $db->prepare("INSERT INTO user_auth (username, password, realm, full_name, enabled, must_change_password) VALUES (?, ?, 0, ?, 'on', '')");
        $statement->execute([$argv[2], $hash, $argv[2]]);
        $id = $db->insert_id;
        $grant = $db->prepare('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (?, ?)');
        foreach (array_slice($argv, 3) as $realm) {
            $grant->execute([(int) $realm, $id]);
        }
        break;
    case 'activate':
        // A copied account must change its password first, and may not hold a
        // token until it has.
        $statement = $db->prepare("UPDATE user_auth SET must_change_password = '' WHERE username = ?");
        $statement->execute([$argv[2]]);
        break;
    case 'user-id':
        $statement = $db->prepare('SELECT id FROM user_auth WHERE username = ?');
        $statement->execute([$argv[2]]);
        $row = $statement->get_result()->fetch_row();
        if ($row === null || $row === false) {
            exit(1);
        }
        echo $row[0], "\n";
        break;
    default:
        exit(2);
}
