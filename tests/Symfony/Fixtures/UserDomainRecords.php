<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Domain\UserDomainEdit;

/**
 * The domains 3 (the default, with a stored search password) and 4 (with the
 * template account 7), and the administrator 42 who may change them.
 */
trait UserDomainRecords
{
    /** The search password of domain 3, which no page may show. */
    protected const string STORED_VALUE = 'stored-bind-example';

    protected function userDomainDatabase(): Connection
    {
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'settings' => 'name TEXT PRIMARY KEY, value TEXT',
            'user_auth' => "id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL, realm INTEGER NOT NULL DEFAULT 0, enabled TEXT NOT NULL DEFAULT 'on', locked TEXT NOT NULL DEFAULT ''",
            'user_auth_realm' => 'user_id INTEGER NOT NULL, realm_id INTEGER NOT NULL, PRIMARY KEY (user_id, realm_id)',
            'user_auth_group' => "id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, enabled TEXT NOT NULL DEFAULT 'on'",
            'user_auth_group_members' => 'group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (group_id, user_id)',
            'user_auth_group_realm' => 'group_id INTEGER NOT NULL, realm_id INTEGER NOT NULL, PRIMARY KEY (group_id, realm_id)',
            'user_domains' => "domain_id INTEGER PRIMARY KEY AUTOINCREMENT, domain_name TEXT NOT NULL, type INTEGER NOT NULL DEFAULT 0, enabled TEXT NOT NULL DEFAULT 'on', defdomain INTEGER NOT NULL DEFAULT 0, user_id INTEGER NOT NULL DEFAULT 0",
            'user_domains_ldap' => "domain_id INTEGER PRIMARY KEY, server TEXT NOT NULL, port INTEGER NOT NULL, port_ssl INTEGER NOT NULL, proto_version INTEGER NOT NULL, encryption INTEGER NOT NULL, referrals INTEGER NOT NULL, mode INTEGER NOT NULL, dn TEXT NOT NULL, group_require TEXT NOT NULL, group_dn TEXT NOT NULL, group_attrib TEXT NOT NULL, group_member_type INTEGER NOT NULL, search_base TEXT NOT NULL, search_filter TEXT NOT NULL, specific_dn TEXT NOT NULL, specific_password TEXT NOT NULL, cn_full_name TEXT DEFAULT '', cn_email TEXT DEFAULT ''",
        ] as $table => $columns) {
            $database->executeStatement('CREATE TABLE ' . $table . ' (' . $columns . ')');
        }
        $this->addUserDomains($database);

        return $database;
    }

    protected function addUserDomains(Connection $database): void
    {
        foreach (['ldap_server' => 'ldap.default.test', 'ldap_port' => '389', 'ldap_port_ssl' => '636'] as $name => $value) {
            $database->insert('settings', ['name' => $name, 'value' => $value]);
        }
        $database->insert('user_auth', ['id' => 42, 'username' => 'admin', 'realm' => 0, 'enabled' => 'on', 'locked' => '']);
        $database->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 1]);
        $database->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 8]);
        $database->insert('user_auth', ['id' => 7, 'username' => 'ldap_template', 'realm' => 0, 'enabled' => 'on', 'locked' => '']);
        $database->insert('user_domains', ['domain_id' => 3, 'domain_name' => 'Corp <LDAP>', 'type' => 1, 'enabled' => 'on', 'defdomain' => 1, 'user_id' => 0]);
        $database->insert('user_domains', ['domain_id' => 4, 'domain_name' => 'Lab', 'type' => 2, 'enabled' => 'on', 'defdomain' => 0, 'user_id' => 7]);
        $directory = [
            'port' => 389, 'port_ssl' => 636, 'proto_version' => 3, 'encryption' => 0, 'referrals' => 0, 'mode' => 0, 'dn' => '', 'group_require' => '', 'group_dn' => '',
            'group_attrib' => '', 'group_member_type' => 1, 'search_base' => '', 'search_filter' => '', 'specific_dn' => '', 'specific_password' => '',
        ];
        $database->insert('user_domains_ldap', array_replace($directory, [
            'domain_id' => 3, 'server' => 'ldap.corp.test', 'encryption' => 1, 'mode' => 1, 'dn' => 'uid=<username>,ou=People,dc=corp,dc=test',
            'specific_dn' => 'cn=binder,dc=corp,dc=test', 'specific_password' => self::STORED_VALUE, 'cn_full_name' => 'cn', 'cn_email' => 'mail',
        ]));
        $database->insert('user_domains_ldap', ['domain_id' => 4, 'server' => 'ad.lab.test'] + $directory);
    }

    /** @return list<list<array<string, mixed>>> every row that a domain change may touch, to compare before and after a refusal */
    protected function userDomainRecords(Connection $database): array
    {
        return array_map(static fn(string $table): array => $database->fetchAllAssociative('SELECT * FROM ' . $table), ['user_domains', 'user_domains_ldap', 'user_auth']);
    }

    /** @param array<string, mixed> $changes the properties that differ from a plain directory */
    protected static function edit(array $changes = []): UserDomainEdit
    {
        return new UserDomainEdit(...array_replace([
            'domainName' => 'Directory', 'type' => 1, 'userId' => 0, 'enabled' => true, 'server' => 'ldap.example.test', 'port' => 389, 'portSsl' => 636, 'protoVersion' => 3,
            'encryption' => 0, 'referrals' => 0, 'mode' => 0, 'dn' => '', 'groupRequire' => false, 'groupDn' => '', 'groupAttrib' => '', 'groupMemberType' => 1, 'searchBase' => '',
            'searchFilter' => '', 'specificDn' => '', 'specificPassword' => '', 'clearSpecificPassword' => false, 'cnFullName' => '', 'cnEmail' => '',
        ], $changes));
    }
}
