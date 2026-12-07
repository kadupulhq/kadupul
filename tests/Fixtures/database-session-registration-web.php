<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-2.0-or-later

// Disposable web-SAPI fixture: native registration, PHP session engine and SQL.
ini_set('zend.exception_ignore_args', '1');
set_error_handler(static function (int $severity): bool {
    throw new RuntimeException('Native session registration warning: ' . $severity);
});
$database = new PDO(getenv('KADUPUL_SESSION_FIXTURE_DSN'), getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root'), getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
preg_match_all('/(\w+)=([^;]*)/', substr(getenv('KADUPUL_SESSION_FIXTURE_DSN'), 6), $pairs, PREG_SET_ORDER);
$options = array_column($pairs, 2, 1);
$database_hostname = $options['host'];
$database_port = (int) $options['port'];
$database_default = $database->query('SELECT DATABASE()')->fetchColumn();
$database_sessions = ["$database_hostname:$database_port:$database_default" => $database];
function db_column_exists(string $table, string $column): bool {
    $statement = $GLOBALS['database']->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
    $statement->execute([$table, $column]);
    return (int) $statement->fetchColumn() === 1;
}
function db_execute(string $sql): bool { return $GLOBALS['database']->exec($sql) !== false; }
function db_execute_prepared(string $sql, array $parameters = []): bool { return $GLOBALS['database']->prepare($sql)->execute($parameters); }
function db_fetch_cell_prepared(string $sql, array $parameters = []): mixed {
    $statement = $GLOBALS['database']->prepare($sql);
    $statement->execute($parameters);
    return $statement->fetchColumn();
}
function db_begin_transaction(): bool { return $GLOBALS['database']->beginTransaction(); }
function db_commit_transaction(): bool { return $GLOBALS['database']->commit(); }
function db_rollback_transaction(): bool { return $GLOBALS['database']->rollBack(); }
function get_client_addr(): string { return '192.0.2.42'; }
require dirname(__DIR__, 2) . '/include/session.php';
ini_set('session.use_cookies', '0');
$action = $_GET['action'] ?? '';
$strict = str_starts_with($action, 'strict-');
if ($strict) {
    // include/global.php enables strict mode for every web request.
    ini_set('session.use_strict_mode', '1');
    $requested = $_GET['id'] ?? '';
    if (!is_string($requested)) throw new RuntimeException('Invalid requested session ID.');
    session_id($requested);
} else {
    session_id('native-owned-session');
}
if (!session_start()) throw new RuntimeException('Session startup failed.');
if ($strict) {
    $started = session_id();
    // The store keeps only authenticated sessions; anonymous data is never written.
    if ($action === 'strict-write') $_SESSION = ['sess_user_id' => 42, 'value' => 'strict retained value'];
    if ($action === 'strict-anonymous') $_SESSION['value'] = 'anonymous value';
    if ($action === 'strict-slow') usleep(200000);
    $regenerated = null;
    if ($action === 'strict-regenerate') {
        if (!session_regenerate_id(true)) throw new RuntimeException('Session regeneration failed.');
        $regenerated = session_id();
    }
    $created = $action === 'strict-create' ? session_create_id() : null;
    if ($action === 'strict-restart') {
        // Legacy pages close and reopen the session within one request.
        if (!session_write_close() || !session_start()) throw new RuntimeException('Session restart failed.');
        $created = session_id();
    }
    if ($action === 'strict-collision') {
        // The registered handler is not reachable, so probe a second instance
        // through the same store. PHP marks the IDs create_sid() issued.
        $probe = new CactiDatabaseSessionHandler();
        $issued = $probe->create_sid();
        $generated = new ReflectionProperty(CactiDatabaseSessionHandler::class, 'generated');
        $generated->setValue($probe, [$started => true] + $generated->getValue($probe));
        $created = ['stored' => $probe->validateId($started), 'fresh' => $probe->validateId($issued), 'presented' => $probe->validateId('presentedbutnotstored0123456789a')];
    }
    $value = $_SESSION['value'] ?? null;
    if (!session_write_close()) throw new RuntimeException('Session close failed.');
    header('Content-Type: application/json');
    print json_encode(['started' => $started, 'regenerated' => $regenerated, 'created' => $created, 'value' => $value], JSON_THROW_ON_ERROR);
    return;
}
if ($action === 'write') $_SESSION = ['sess_user_id' => 42, 'value' => 'native retained value'];
$identity = $_SESSION['sess_user_id'] ?? null;
$module = session_module_name();
if ($action === 'destroy') {
    if (!session_destroy()) throw new RuntimeException('Session destruction failed.');
} else {
    if ($action === 'gc' && session_gc() !== 1) throw new RuntimeException('Native GC acknowledgement changed.');
    if (!session_write_close()) throw new RuntimeException('Session close failed.');
}
header('Content-Type: application/json');
print json_encode(['module' => $module, 'actor' => $identity], JSON_THROW_ON_ERROR);
