<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CliConsoleAccess;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;

beforeEach(function (): void {
    $this->db = seeded();
});

function seeded(): Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    // NOCASE stands in for MySQL's case-insensitive username collation.
    foreach ([
        "CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)",
        "CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT COLLATE NOCASE, realm INTEGER,
                    enabled TEXT, locked TEXT, must_change_password TEXT)",
        "CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)",
        "CREATE TABLE user_auth_group (id INTEGER, enabled TEXT)",
        "CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)",
        "CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)",
        "INSERT INTO user_auth VALUES (1, 'admin', 0, 'on', '', ''), (2, 'ops', 0, 'on', '', ''),
                    (3, 'locked', 0, 'on', 'on', ''), (4, 'off', 0, '', '', ''), (5, 'guest', 0, 'on', '', ''),
                    (6, 'pending', 0, 'on', '', 'on'), (7, 'noconsole', 0, 'on', '', ''),
                    (8, 'dup', 0, 'on', '', ''), (9, 'dup', 3, 'on', '', ''),
                    (10, 'twin', 0, 'on', '', ''), (11, 'TWIN', 3, 'on', '', '')",
        "INSERT INTO user_auth_realm VALUES (1, 15), (1, 8), (3, 15), (3, 8), (4, 15), (4, 8),
                    (5, 8), (6, 8), (6, 15), (7, 15), (8, 8), (9, 8), (10, 8), (11, 8)",
        "INSERT INTO user_auth_group VALUES (9, 'on')",
        "INSERT INTO user_auth_group_members VALUES (9, 2)",
        "INSERT INTO user_auth_group_realm VALUES (9, 15), (9, 8)",
    ] as $statement) {
        $db->executeStatement($statement);
    }

    return $db;
}

function access(?string $as): CliConsoleAccess
{
    $access = new CliConsoleAccess(test()->db, test()->db);
    $access->select($as, OperatorDatabase::Local);

    return $access;
}

test('admin user setting is the default actor', function (): void {
    $this->db->executeStatement("INSERT INTO settings VALUES ('admin_user', '1')");
    $actor = access(null)->actor();
    expect([$actor?->id, $actor?->username])->toBe([1, 'admin'])
        ->and(access(null)->canAdministerInstallation($actor))->toBeTrue();
});

test('named operator gets realm through group', function (): void {
    $access = access('ops');
    $actor = $access->actor();
    expect($actor?->id)->toBe(2)
        ->and($access->canAdministerInstallation($actor))->toBeTrue();
    // Membership alone grants nothing; only the group's own realm 15 row does.
    $this->db->executeStatement('DELETE FROM user_auth_group_realm WHERE group_id = 9 AND realm_id = 15');
    expect($access->actor()?->id)->toBe(2)
        ->and($access->canAdministerInstallation($actor))->toBeFalse();
});

test('upgrade realm comes directly or from an enabled group only', function (): void {
    $this->db->executeStatement("INSERT INTO settings VALUES ('admin_user', '1')");
    $this->db->executeStatement('INSERT INTO user_auth_realm VALUES (1, 26)');
    $admin = access(null);
    expect($admin->canUpgradeInstallation($admin->actor() ?? $this->fail('admin resolves')))->toBeTrue();
    $ops = access('ops');
    $actor = $ops->actor() ?? $this->fail('ops resolves');
    // Group 9 grants realms 8 and 15: enough to analyze, not to change the schema.
    expect($ops->canAdministerInstallation($actor))->toBeTrue()
        ->and($ops->canUpgradeInstallation($actor))->toBeFalse();
    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (9, 26)');
    expect($ops->canUpgradeInstallation($actor))->toBeTrue();
    $this->db->executeStatement("UPDATE user_auth_group SET enabled = '' WHERE id = 9");
    expect($ops->canUpgradeInstallation($actor))->toBeFalse();
});

/** Admin (direct realm 15) and ops (realm 15 through group 9 only) under the realm 26 fallback. */
function upgradeGrants(): array
{
    $admin = access('admin');
    $ops = access('ops');

    return [
        $admin->canUpgradeInstallation($admin->actor() ?? test()->fail('admin resolves')),
        $ops->canUpgradeInstallation($ops->actor() ?? test()->fail('ops resolves')),
    ];
}

test('with no realm 26 holder a direct realm 15 holder may upgrade', function (): void {
    expect(upgradeGrants())->toBe([true, false]);
});

test('the fallback grant writes nothing', function (): void {
    $count = static fn(Connection $db): mixed => $db->fetchOne('SELECT COUNT(*) FROM user_auth_realm');
    $before = $count($this->db);
    expect(upgradeGrants())->toBe([true, false])
        ->and($count($this->db))->toBe($before);
});

dataset('realm 26 holders', function (): iterable {
    yield 'direct row for a disabled user' => ['INSERT INTO user_auth_realm VALUES (4, 26)', [false, false]];
    yield 'direct row for a missing user' => ['INSERT INTO user_auth_realm VALUES (99, 26)', [false, false]];
    yield 'enabled group with members' => ['INSERT INTO user_auth_group_realm VALUES (9, 26)', [false, true]];
});

test('any realm 26 holder ends the fallback', function (string $grant, array $expected): void {
    $this->db->executeStatement($grant);
    expect(upgradeGrants())->toBe($expected);
})->with('realm 26 holders');

test('a disabled group does not hold realm 26', function (): void {
    // A group of its own, so disabling it leaves ops's realm 8 from group 9.
    $this->db->executeStatement("INSERT INTO user_auth_group VALUES (13, '')");
    $this->db->executeStatement('INSERT INTO user_auth_group_members VALUES (13, 1), (13, 2)');
    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (13, 26)');
    expect(upgradeGrants())->toBe([true, false]);
});

test('a group without members does not hold realm 26', function (): void {
    $this->db->executeStatement("INSERT INTO user_auth_group VALUES (12, 'on')");
    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (12, 26)');
    expect(upgradeGrants())->toBe([true, false]);
});

test('the fallback is decided on the selected database', function (): void {
    // Only the local copy has a realm 26 holder.
    $this->db->executeStatement('INSERT INTO user_auth_realm VALUES (4, 26)');
    $access = new CliConsoleAccess($this->db, seeded());
    $access->select('admin', OperatorDatabase::Main);
    expect($access->canUpgradeInstallation($access->actor() ?? $this->fail('admin resolves on main')))->toBeTrue();
    $access->select('admin', OperatorDatabase::Local);
    expect($access->canUpgradeInstallation($access->actor() ?? $this->fail('admin resolves locally')))->toBeFalse();
});

test('the fallback keeps the account checks', function (): void {
    // Both hold a direct realm 15, but pending must change its password and
    // noconsole lacks realm 8, so neither resolves to an actor to check.
    expect(access('pending')->actor())->toBeNull()
        ->and(access('noconsole')->actor())->toBeNull();
});

test('realm 15 check ignores the realm 26 fallback', function (): void {
    $grants = function (): array {
        $admin = access('admin');
        $ops = access('ops');

        return [
            $admin->canAdministerInstallation($admin->actor() ?? $this->fail('admin resolves')),
            $ops->canAdministerInstallation($ops->actor() ?? $this->fail('ops resolves')),
        ];
    };
    expect($grants())->toBe([true, true]);
    $this->db->executeStatement('INSERT INTO user_auth_realm VALUES (99, 26)');
    expect($grants())->toBe([true, true]);
    $this->db->executeStatement('DELETE FROM user_auth_group_realm WHERE group_id = 9 AND realm_id = 15');
    expect($grants())->toBe([true, false]);
});

dataset('group tables', function (): iterable {
    foreach (['user_auth_group_realm', 'user_auth_group', 'user_auth_group_members'] as $table) {
        yield $table => [$table];
    }
});

// A database upgraded from before 1.x may lack any of the group tables.
// auth.php then counts only direct rows, so a grant held through group 9
// vanishes and querying the missing table must not throw.
test('without a group table only direct realms count', function (string $table): void {
    // Group 9 also holds realm 26, which would end the fallback if it counted.
    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (9, 26)');
    $this->db->executeStatement('INSERT INTO user_auth_realm VALUES (2, 8)');
    $this->db->executeStatement('DROP TABLE ' . $table);

    $admin = access('admin');
    $actor = $admin->actor() ?? $this->fail('admin resolves');
    expect($admin->canAdministerInstallation($actor))->toBeTrue()
        ->and($admin->canUpgradeInstallation($actor))->toBeTrue('direct realm 15 through the fallback');

    $this->db->executeStatement('INSERT INTO user_auth_realm VALUES (1, 26)');
    expect(access('admin')->canUpgradeInstallation($actor))->toBeTrue('direct realm 26');

    $ops = access('ops');
    $actor = $ops->actor() ?? $this->fail('ops resolves through its direct realm 8');
    expect([$ops->canAdministerInstallation($actor), $ops->canUpgradeInstallation($actor)])->toBe([false, false])
        ->and(access('noconsole')->actor())->toBeNull();
})->with('group tables');

test('absent admin user row falls back to the declared default', function (): void {
    expect(access(null)->actor()?->id)->toBe(1);
});

test('malformed admin user resolves no actor', function (string $value): void {
    $this->db->executeStatement("INSERT INTO settings VALUES ('admin_user', ?)", [$value]);
    expect(access(null)->actor())->toBeNull();
})->with('malformed admin users');

dataset('malformed admin users', function (): iterable {
    // Each of these would cast to a real id, or to 0, under (int).
    foreach (['1abc', '1.9', ' 1', '-1', '0', '', 'admin'] as $value) {
        yield var_export($value, true) => [$value];
    }
});

test('realm from a disabled group is not granted', function (): void {
    $this->db->executeStatement("INSERT INTO user_auth VALUES (12, 'grouped', 0, 'on', '', '')");
    $this->db->executeStatement("INSERT INTO user_auth_group VALUES (10, '')");
    $this->db->executeStatement('INSERT INTO user_auth_group_members VALUES (10, 12)');
    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (10, 8), (10, 15)');
    expect(access('grouped')->actor())->toBeNull();
    $this->db->executeStatement("UPDATE user_auth_group SET enabled = 'on' WHERE id = 10");
    expect(access('grouped')->actor()?->id)->toBe(12);
});

test('locked account resolves no actor', function (): void {
    expect(access('locked')->actor())->toBeNull()
        ->and(access('off')->actor())->toBeNull();
});

test('unknown operator and missing realm look the same', function (): void {
    expect(access('nobody')->actor())->toBeNull();
    $this->db->executeStatement("INSERT INTO user_auth VALUES (13, 'viewer', 0, 'on', '', '')");
    $this->db->executeStatement('INSERT INTO user_auth_realm VALUES (13, 8)');
    $viewer = access('viewer');
    $actor = $viewer->actor();
    expect($actor?->id)->toBe(13)
        ->and($viewer->canAdministerInstallation($actor))->toBeFalse();
});

test('unsupported auth method resolves no actor', function (): void {
    $this->db->executeStatement("INSERT INTO settings VALUES ('auth_method', '1')");
    expect(access('ops')->actor())->not->toBeNull();
    $this->db->executeStatement("UPDATE settings SET value = '0' WHERE name = 'auth_method'");
    expect(access('ops')->actor())->toBeNull();
});

test('guest account resolves no actor', function (): void {
    expect(access('guest')->actor())->not->toBeNull();
    $this->db->executeStatement("INSERT INTO settings VALUES ('guest_user', '5')");
    expect(access('guest')->actor())->toBeNull();
    $this->db->executeStatement("UPDATE settings SET value = 'guest' WHERE name = 'guest_user'");
    expect(access('guest')->actor())->toBeNull();
});

test('account without console realm resolves no actor', function (): void {
    expect(access('noconsole')->actor())->toBeNull();
});

test('pending password change resolves no actor', function (): void {
    expect(access('pending')->actor())->toBeNull();
});

test('ambiguous username resolves no actor', function (): void {
    expect(access('dup')->actor())->toBeNull()
        ->and(access('twin')->actor())->toBeNull();
});

test('operator is read from the selected database', function (): void {
    $main = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach (['settings (name TEXT, value TEXT)', 'user_auth (id INTEGER, username TEXT, realm INTEGER, enabled TEXT, locked TEXT, must_change_password TEXT)'] as $table) {
        $main->executeStatement('CREATE TABLE ' . $table);
    }
    $access = new CliConsoleAccess($this->db, $main);
    $access->select('ops', OperatorDatabase::Main);
    expect($access->actor())->toBeNull();
    $access->select('ops', OperatorDatabase::Local);
    expect($access->actor()?->id)->toBe(2);
});

test('resolving before selecting is an error', function (): void {
    $this->expectException(\LogicException::class);
    (new CliConsoleAccess($this->db, $this->db))->actor();
});

test('user management is realm1 and realm 15 does not imply it', function (): void {
    $access = access('ops');
    $actor = $access->actor() ?? $this->fail('ops resolves');
    // ops holds realms 15 and 8 through group 9 only.
    expect($access->canManageUsers($actor))->toBeFalse();

    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (9, 1)');
    expect($access->canManageUsers($actor))->toBeTrue('an enabled group grants it');

    $this->db->executeStatement("UPDATE user_auth_group SET enabled = '' WHERE id = 9");
    expect($access->canManageUsers($actor))->toBeFalse('a disabled group does not');

    $this->db->executeStatement('INSERT INTO user_auth_realm VALUES (2, 1)');
    expect($access->canManageUsers($actor))->toBeTrue('a direct grant does');
});

test('graph management is realm5 and realm 15 does not imply it', function (): void {
    $access = access('ops');
    $actor = $access->actor() ?? $this->fail('ops resolves');
    expect($access->canManageGraphs($actor))->toBeFalse();

    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (9, 5)');
    expect($access->canManageGraphs($actor))->toBeTrue('an enabled group grants it');

    $this->db->executeStatement("UPDATE user_auth_group SET enabled = '' WHERE id = 9");
    expect($access->canManageGraphs($actor))->toBeFalse('a disabled group does not');

    $this->db->executeStatement('INSERT INTO user_auth_realm VALUES (2, 5)');
    expect($access->canManageGraphs($actor))->toBeTrue('a direct grant does');
});

test('device management is realm3 and graphs do not imply it', function (): void {
    $access = access('ops');
    $actor = $access->actor() ?? $this->fail('ops resolves');
    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (9, 5)');
    expect($access->canManageDevices($actor))->toBeFalse('realm 5 is not realm 3');

    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (9, 3)');
    expect($access->canManageDevices($actor))->toBeTrue('an enabled group grants it');

    $this->db->executeStatement("UPDATE user_auth_group SET enabled = '' WHERE id = 9");
    expect($access->canManageDevices($actor))->toBeFalse('a disabled group does not');

    $this->db->executeStatement('INSERT INTO user_auth_realm VALUES (2, 3)');
    expect($access->canManageDevices($actor))->toBeTrue('a direct grant does');
});

test('tree management is realm4 and neighbouring realms do not imply it', function (): void {
    $access = access('ops');
    $actor = $access->actor() ?? $this->fail('ops resolves');
    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (9, 3)');
    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (9, 5)');
    expect($access->canManageTrees($actor))->toBeFalse('realms 3 and 5 are not realm 4');

    $this->db->executeStatement('INSERT INTO user_auth_group_realm VALUES (9, 4)');
    expect($access->canManageTrees($actor))->toBeTrue('an enabled group grants it');

    $this->db->executeStatement("UPDATE user_auth_group SET enabled = '' WHERE id = 9");
    expect($access->canManageTrees($actor))->toBeFalse('a disabled group does not');

    $this->db->executeStatement('INSERT INTO user_auth_realm VALUES (2, 4)');
    expect($access->canManageTrees($actor))->toBeTrue('a direct grant does');
});

/** A web session's account, with the columns and credential mapping the session check reads. */
function sessionDatabase(): Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
        'CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)',
        'CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT COLLATE NOCASE, password TEXT, realm INTEGER,
                    enabled TEXT, locked TEXT, must_change_password TEXT, password_change TEXT)',
        'CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)',
        "INSERT INTO user_auth VALUES (8, 'dup', 'local-hash', 0, 'on', '', '', 'on'), (9, 'dup', 'ldap-hash', 3, 'on', '', '', 'on')",
        'INSERT INTO user_auth_realm VALUES (8, 8), (8, 15), (9, 8)',
    ] as $statement) {
        $db->executeStatement($statement);
    }

    return $db;
}

function sessionActor(Connection $db, int $id, string $credential): ?int
{
    $access = new CliConsoleAccess($db, $db);
    $access->selectSession($id, $credential, OperatorDatabase::Local);

    return $access->actor()?->id;
}

test('a session selects its account by id when the username repeats across realms', function (): void {
    $db = sessionDatabase();
    expect(sessionActor($db, 8, hash('sha256', 'local-hash')))->toBe(8)
        ->and(sessionActor($db, 9, hash('sha256', 'ldap-hash')))->toBe(9);
    $byName = new CliConsoleAccess($db, $db);
    $byName->select('dup', OperatorDatabase::Local);
    expect($byName->actor())->toBeNull('a name alone still names no one');
});

test('a session must match its credential', function (): void {
    $db = sessionDatabase();
    expect(sessionActor($db, 8, hash('sha256', 'ldap-hash')))->toBeNull()
        ->and(sessionActor($db, 8, 'not-a-credential'))->toBeNull();
    $db->executeStatement("UPDATE user_auth SET password = 'changed' WHERE id = 8");
    expect(sessionActor($db, 8, hash('sha256', 'local-hash')))->toBeNull('a password change revokes the session');
});

test('a session is refused only for a password change that login forces', function (): void {
    $db = sessionDatabase();
    $credential = hash('sha256', 'local-hash');
    $db->executeStatement("UPDATE user_auth SET must_change_password = 'on', password_change = '' WHERE id = 8");
    expect(sessionActor($db, 8, $credential))->toBe(8, 'login does not force a change the account may not make');
    $db->executeStatement("UPDATE user_auth SET password_change = 'on' WHERE id = 8");
    expect(sessionActor($db, 8, $credential))->toBeNull();
    $db->executeStatement("UPDATE user_auth SET must_change_password = 'on' WHERE id = 9");
    expect(sessionActor($db, 9, hash('sha256', 'ldap-hash')))->toBe(9, 'login never forces it on a directory account');
});
