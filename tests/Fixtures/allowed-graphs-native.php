<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Prints the graph IDs get_allowed_graphs() allows each account in each
// graph_auth_method, as JSON, from the schema named by the first argument.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

$user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
$password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
$database = new PDO(getenv('KADUPUL_TEST_MYSQL_DSN') . ';dbname=' . $argv[1], $user, $password, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$options = array('auth_method' => '1');
$_SESSION = array();

function db_fetch_assoc_prepared($sql, $params = array())
{
    $statement = $GLOBALS['database']->prepare($sql);
    $statement->execute($params);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_row_prepared($sql, $params = array())
{
    return db_fetch_assoc_prepared($sql, $params)[0] ?? array();
}

function db_fetch_cell_prepared($sql, $params = array())
{
    $row = db_fetch_row_prepared($sql, $params);

    return $row === array() ? false : reset($row);
}

function read_config_option($name)
{
    return $GLOBALS['options'][$name];
}

function read_user_setting($name, $default = false, $force = false, $user = 0)
{
    return '';
}

function cacti_sizeof($array)
{
    return is_array($array) ? count($array) : 0;
}

require dirname(__DIR__, 2) . '/lib/auth.php';

$allowed = array();
foreach (array(1, 2, 3, 4) as $mode) {
    $options['graph_auth_method'] = $mode;
    foreach (db_fetch_assoc_prepared('SELECT id FROM user_auth ORDER BY id') as $account) {
        $total = 0;
        $sql = get_allowed_graphs('', '', '', $total, (int) $account['id'], 0, true, true);
        $ids = array_map('intval', array_column(db_fetch_assoc_prepared($sql), 'id'));
        sort($ids);
        $allowed[$mode][$account['id']] = $ids;
    }
}

print json_encode($allowed, JSON_THROW_ON_ERROR);
