<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\IdentityAccess\Application\Port\UserDomainStore;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Domain\UserDomainAccessDenied;
use Kadupul\IdentityAccess\Domain\UserDomainConflict;
use Kadupul\IdentityAccess\Domain\UserDomainEdit;
use Kadupul\IdentityAccess\Domain\UserDomainEditorState;
use Kadupul\IdentityAccess\Domain\UserDomainNotFound;
use Kadupul\IdentityAccess\Domain\UserDomainRejected;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(UserDomainStore::class)]
final readonly class DbalUserDomainStore implements UserDomainStore
{
    private const string TARGET_TYPE = 'identity_access.user_domain';

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.main_connection')]
        private Connection $database,
        private AuditTrail $audit,
    ) {}

    #[\Override]
    public function find(int $id): UserDomainEditorState
    {
        $templateUsers = [0 => 'No User'];
        foreach ($this->database->fetchAllAssociative('SELECT id, username FROM user_auth WHERE realm = 0 ORDER BY username, id') as $userRow) {
            if (is_numeric($userRow['id'] ?? null) && is_scalar($userRow['username'] ?? null)) {
                $templateUsers[(int) $userRow['id']] = (string) $userRow['username'];
            }
        }

        $defaults = $this->ldapDefaults();
        if ($id === 0) {
            return new UserDomainEditorState(
                id: 0,
                domainName: '',
                type: 2,
                userId: 0,
                enabled: false,
                defaultDomain: false,
                server: $defaults['server'],
                port: $defaults['port'],
                portSsl: $defaults['port_ssl'],
                protoVersion: $defaults['proto_version'],
                encryption: $defaults['encryption'],
                referrals: $defaults['referrals'],
                mode: $defaults['mode'],
                dn: '',
                groupRequire: false,
                groupDn: '',
                groupAttrib: '',
                groupMemberType: 1,
                searchBase: '',
                searchFilter: '',
                specificDn: '',
                hasStoredPassword: false,
                cnFullName: '',
                cnEmail: '',
                templateUsers: $templateUsers,
                revision: '',
            );
        }

        $row = $this->fetchDomainRow($id, false);
        if ($row === null) {
            throw new UserDomainNotFound('User Domain not found.');
        }

        return $this->hydrateState($row, $defaults, $templateUsers);
    }

    #[\Override]
    public function save(int $actorId, int $id, UserDomainEdit $edit, ?string $expectedRevision): int
    {
        $this->validateEdit($edit);

        $correlationId = bin2hex(random_bytes(16));
        $action = $id === 0 ? 'user_domain.create' : 'user_domain.save';

        try {
            $savedId = $this->database->transactional(function () use ($actorId, $id, $edit, $expectedRevision): int {
                $this->assertActorAuthorized($actorId);
                if ($edit->userId > 0) {
                    $shareLock = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' LOCK IN SHARE MODE' : '';
                    $userExists = $this->database->fetchOne('SELECT 1 FROM user_auth WHERE id = ? AND realm = 0' . $shareLock, [$edit->userId]);
                    if ($userExists === false) {
                        throw new UserDomainRejected('Select a valid local User Template.', 'user_id');
                    }
                }
                $existingPassword = '';
                $hasLdapRow = false;

                if ($id > 0) {
                    $current = $this->fetchDomainRow($id, true);
                    if ($current === null) {
                        throw new UserDomainNotFound('User Domain not found.');
                    }
                    $currentRevision = $this->revisionOf($current);
                    if ($expectedRevision === null || !hash_equals($currentRevision, $expectedRevision)) {
                        throw new UserDomainConflict('The User Domain changed since you opened this page. Reload before retrying.');
                    }
                    $hasLdapRow = $current['ldap_domain_id'] !== null;
                    $existingPassword = is_string($current['specific_password'] ?? null) ? $current['specific_password'] : '';
                }

                if ($id === 0) {
                    $this->database->insert('user_domains', [
                        'domain_name' => $edit->domainName,
                        'type' => $edit->type,
                        'enabled' => $edit->enabled ? 'on' : '',
                        'defdomain' => 0,
                        'user_id' => $edit->userId,
                    ]);
                    $domainId = (int) $this->database->lastInsertId();
                } else {
                    $this->database->update('user_domains', [
                        'domain_name' => $edit->domainName,
                        'type' => $edit->type,
                        'enabled' => $edit->enabled ? 'on' : '',
                        'user_id' => $edit->userId,
                    ], ['domain_id' => $id]);
                    $domainId = $id;
                }

                if ($edit->userId > 0) {
                    $this->database->executeStatement("UPDATE user_auth SET enabled = '' WHERE id = ?", [$edit->userId]);
                }

                $passwordToStore = $edit->clearSpecificPassword
                    ? ''
                    : ($edit->specificPassword !== '' || !$hasLdapRow ? $edit->specificPassword : $existingPassword);

                $ldapColumns = [
                    'server' => $edit->server,
                    'port' => $edit->port,
                    'port_ssl' => $edit->portSsl,
                    'proto_version' => $edit->protoVersion,
                    'encryption' => $edit->encryption,
                    'referrals' => $edit->referrals,
                    'mode' => $edit->mode,
                    'dn' => $edit->dn,
                    'group_require' => $edit->groupRequire ? 'on' : '',
                    'group_dn' => $edit->groupDn,
                    'group_attrib' => $edit->groupAttrib,
                    'group_member_type' => $edit->groupMemberType,
                    'search_base' => $edit->searchBase,
                    'search_filter' => $edit->searchFilter,
                    'specific_dn' => $edit->specificDn,
                    'specific_password' => $passwordToStore,
                    'cn_full_name' => $edit->cnFullName,
                    'cn_email' => $edit->cnEmail,
                ];

                if ($hasLdapRow) {
                    $this->database->update('user_domains_ldap', $ldapColumns, ['domain_id' => $domainId]);
                } else {
                    $this->database->insert('user_domains_ldap', ['domain_id' => $domainId] + $ldapColumns);
                }

                return $domainId;
            });

            $this->recordAudit($correlationId, $actorId, $action, [$savedId], AuditEvent::ALLOWED, AuditEvent::SUCCEEDED);

            return $savedId;
        } catch (UserDomainAccessDenied|UserDomainNotFound|UserDomainConflict|UserDomainRejected $error) {
            $this->recordAudit($correlationId, $actorId, $action, [$id], AuditEvent::DENIED, AuditEvent::DENIED);
            throw $error;
        } catch (\Throwable $error) {
            $this->recordAudit($correlationId, $actorId, $action, [$id], AuditEvent::ALLOWED, AuditEvent::FAILED);
            throw $error;
        }
    }

    #[\Override]
    public function select(string $operation, array $ids): array
    {
        if (!in_array($operation, UserDomainEdit::OPERATIONS, true) || $ids === [] || count($ids) > UserDomainEdit::MAX_SELECTION) {
            throw new UserDomainRejected('Invalid User Domain selection.');
        }
        if ($operation === 'make-default' && count($ids) > 1) {
            throw new UserDomainRejected('Select a single User Domain to make default.');
        }

        $rows = $this->fetchDomainRows($ids, false);
        if (count($rows) !== count($ids)) {
            throw new UserDomainNotFound('One or more selected User Domains no longer exist.');
        }

        $items = [];
        foreach ($ids as $id) {
            $row = $rows[$id];
            $items[] = [
                'id' => $id,
                'name' => is_scalar($row['domain_name'] ?? null) ? (string) $row['domain_name'] : '',
                'revision' => $this->revisionOf($row),
            ];
        }

        return $items;
    }

    #[\Override]
    public function apply(int $actorId, string $operation, array $revisions, string $titleFormat = ''): void
    {
        if (!in_array($operation, UserDomainEdit::OPERATIONS, true) || $revisions === [] || count($revisions) > UserDomainEdit::MAX_SELECTION) {
            throw new UserDomainRejected('Invalid User Domain selection.');
        }
        if ($operation === 'make-default' && count($revisions) !== 1) {
            throw new UserDomainRejected('Select a single User Domain to make default.');
        }
        $trimmedFormat = trim($titleFormat);
        if ($operation === 'duplicate' && $trimmedFormat === '') {
            throw new UserDomainRejected('Enter a title format.', 'title_format');
        }

        $ids = array_map('intval', array_keys($revisions));
        $correlationId = bin2hex(random_bytes(16));
        $auditAction = 'user_domain.' . str_replace('-', '_', $operation);

        try {
            $this->database->transactional(function () use ($actorId, $operation, $ids, $revisions, $trimmedFormat): void {
                $this->assertActorAuthorized($actorId);
                $rows = $this->fetchDomainRows($ids, true);
                if (count($rows) !== count($ids)) {
                    throw new UserDomainNotFound('One or more selected User Domains no longer exist.');
                }
                foreach ($ids as $id) {
                    if (!hash_equals($this->revisionOf($rows[$id]), $revisions[$id])) {
                        throw new UserDomainConflict('One or more selected User Domains changed since you opened this page.');
                    }
                }

                if ($operation === 'delete') {
                    $this->database->executeStatement(
                        'DELETE FROM user_domains_ldap WHERE domain_id IN (?)',
                        [$ids],
                        [ArrayParameterType::INTEGER],
                    );
                    $this->database->executeStatement(
                        'DELETE FROM user_domains WHERE domain_id IN (?)',
                        [$ids],
                        [ArrayParameterType::INTEGER],
                    );
                } elseif ($operation === 'disable') {
                    $this->database->executeStatement(
                        "UPDATE user_domains SET enabled = '' WHERE domain_id IN (?)",
                        [$ids],
                        [ArrayParameterType::INTEGER],
                    );
                } elseif ($operation === 'enable') {
                    $this->database->executeStatement(
                        "UPDATE user_domains SET enabled = 'on' WHERE domain_id IN (?)",
                        [$ids],
                        [ArrayParameterType::INTEGER],
                    );
                } elseif ($operation === 'make-default') {
                    $this->database->executeStatement('UPDATE user_domains SET defdomain = 0 WHERE defdomain != 0');
                    $this->database->executeStatement('UPDATE user_domains SET defdomain = 1 WHERE domain_id = ?', [$ids[0]]);
                } elseif ($operation === 'duplicate') {
                    $newNames = [];
                    foreach ($ids as $id) {
                        $sourceName = is_scalar($rows[$id]['domain_name'] ?? null) ? (string) $rows[$id]['domain_name'] : '';
                        $candidate = trim(str_replace('<domain_title>', $sourceName, $trimmedFormat));
                        if ($candidate === '' || mb_strlen($candidate, 'UTF-8') > UserDomainEdit::NAME_MAX_LENGTH) {
                            throw new UserDomainRejected(
                                'Duplicated Domain Name must be between 1 and %max% characters.',
                                'title_format',
                                ['%max%' => UserDomainEdit::NAME_MAX_LENGTH],
                            );
                        }
                        $newNames[$id] = $candidate;
                    }

                    foreach ($ids as $id) {
                        $row = $rows[$id];
                        $this->database->insert('user_domains', [
                            'domain_name' => $newNames[$id],
                            'type' => is_numeric($row['type'] ?? null) ? (int) $row['type'] : 2,
                            'enabled' => '',
                            'defdomain' => 0,
                            'user_id' => is_numeric($row['user_id'] ?? null) ? (int) $row['user_id'] : 0,
                        ]);
                        $newId = (int) $this->database->lastInsertId();
                        if ($row['ldap_domain_id'] !== null) {
                            $this->database->insert('user_domains_ldap', [
                                'domain_id' => $newId,
                                'server' => is_scalar($row['server'] ?? null) ? (string) $row['server'] : '',
                                'port' => is_numeric($row['port'] ?? null) ? (int) $row['port'] : 389,
                                'port_ssl' => is_numeric($row['port_ssl'] ?? null) ? (int) $row['port_ssl'] : 636,
                                'proto_version' => is_numeric($row['proto_version'] ?? null) ? (int) $row['proto_version'] : 3,
                                'encryption' => is_numeric($row['encryption'] ?? null) ? (int) $row['encryption'] : 0,
                                'referrals' => is_numeric($row['referrals'] ?? null) ? (int) $row['referrals'] : 0,
                                'mode' => is_numeric($row['mode'] ?? null) ? (int) $row['mode'] : 0,
                                'dn' => is_scalar($row['dn'] ?? null) ? (string) $row['dn'] : '',
                                'group_require' => ($row['group_require'] ?? '') === 'on' ? 'on' : '',
                                'group_dn' => is_scalar($row['group_dn'] ?? null) ? (string) $row['group_dn'] : '',
                                'group_attrib' => is_scalar($row['group_attrib'] ?? null) ? (string) $row['group_attrib'] : '',
                                'group_member_type' => is_numeric($row['group_member_type'] ?? null) ? (int) $row['group_member_type'] : 1,
                                'search_base' => is_scalar($row['search_base'] ?? null) ? (string) $row['search_base'] : '',
                                'search_filter' => is_scalar($row['search_filter'] ?? null) ? (string) $row['search_filter'] : '',
                                'specific_dn' => is_scalar($row['specific_dn'] ?? null) ? (string) $row['specific_dn'] : '',
                                'specific_password' => is_string($row['specific_password'] ?? null) ? $row['specific_password'] : '',
                                'cn_full_name' => is_scalar($row['cn_full_name'] ?? null) ? (string) $row['cn_full_name'] : '',
                                'cn_email' => is_scalar($row['cn_email'] ?? null) ? (string) $row['cn_email'] : '',
                            ]);
                        }
                    }
                }
            });

            $this->recordAudit($correlationId, $actorId, $auditAction, $ids, AuditEvent::ALLOWED, AuditEvent::SUCCEEDED);
        } catch (UserDomainAccessDenied|UserDomainNotFound|UserDomainConflict|UserDomainRejected $error) {
            $this->recordAudit($correlationId, $actorId, $auditAction, $ids, AuditEvent::DENIED, AuditEvent::DENIED);
            throw $error;
        } catch (\Throwable $error) {
            $this->recordAudit($correlationId, $actorId, $auditAction, $ids, AuditEvent::ALLOWED, AuditEvent::FAILED);
            throw $error;
        }
    }

    private function validateEdit(UserDomainEdit $edit): void
    {
        if ($edit->domainName === '' || mb_strlen($edit->domainName, 'UTF-8') > UserDomainEdit::NAME_MAX_LENGTH) {
            throw new UserDomainRejected(
                'Enter a Domain Name between 1 and %max% characters.',
                'domain_name',
                ['%max%' => UserDomainEdit::NAME_MAX_LENGTH],
            );
        }
        if (!in_array($edit->type, [1, 2], true)) {
            throw new UserDomainRejected('Select a valid Domain Type.', 'type');
        }
        if ($edit->userId < 0) {
            throw new UserDomainRejected('Select a valid local User Template.', 'user_id');
        }
        if ($edit->server === '' || mb_strlen($edit->server, 'UTF-8') > UserDomainEdit::SERVER_MAX_LENGTH) {
            throw new UserDomainRejected(
                'Enter LDAP server hostnames or addresses (1-%max% characters).',
                'server',
                ['%max%' => UserDomainEdit::SERVER_MAX_LENGTH],
            );
        }
        if ($edit->port < 1 || $edit->port > 65535) {
            throw new UserDomainRejected('Enter a standard port between 1 and 65535.', 'port');
        }
        if ($edit->portSsl < 1 || $edit->portSsl > 65535) {
            throw new UserDomainRejected('Enter an SSL port between 1 and 65535.', 'port_ssl');
        }
        if (!in_array($edit->protoVersion, [2, 3], true)) {
            throw new UserDomainRejected('Select a valid LDAP protocol version.', 'proto_version');
        }
        if (!in_array($edit->encryption, [0, 1, 2], true)) {
            throw new UserDomainRejected('Select a valid LDAP encryption mode.', 'encryption');
        }
        if ($edit->encryption === 2 && $edit->protoVersion !== 3) {
            throw new UserDomainRejected('TLS encryption requires LDAP Protocol Version 3.', 'encryption');
        }
        if (!in_array($edit->referrals, [0, 1], true)) {
            throw new UserDomainRejected('Select a valid LDAP referrals option.', 'referrals');
        }
        if (!in_array($edit->mode, [0, 1, 2], true)) {
            throw new UserDomainRejected('Select a valid LDAP search mode.', 'mode');
        }
        if (!in_array($edit->groupMemberType, [1, 2], true)) {
            throw new UserDomainRejected('Select a valid LDAP group member type.', 'group_member_type');
        }
        foreach ([
            'dn' => [$edit->dn, UserDomainEdit::DN_MAX_LENGTH],
            'group_dn' => [$edit->groupDn, UserDomainEdit::DN_MAX_LENGTH],
            'group_attrib' => [$edit->groupAttrib, UserDomainEdit::DN_MAX_LENGTH],
            'search_base' => [$edit->searchBase, UserDomainEdit::DN_MAX_LENGTH],
            'search_filter' => [$edit->searchFilter, UserDomainEdit::SEARCH_FILTER_MAX_LENGTH],
            'specific_dn' => [$edit->specificDn, UserDomainEdit::DN_MAX_LENGTH],
            'specific_password' => [$edit->specificPassword, UserDomainEdit::PASSWORD_MAX_LENGTH],
            'cn_full_name' => [$edit->cnFullName, UserDomainEdit::CN_MAX_LENGTH],
            'cn_email' => [$edit->cnEmail, UserDomainEdit::CN_MAX_LENGTH],
        ] as $field => [$value, $max]) {
            if (mb_strlen($value, 'UTF-8') > $max) {
                throw new UserDomainRejected(
                    'Value exceeds the maximum length of %max% characters.',
                    $field,
                    ['%max%' => $max],
                );
            }
        }
    }

    /**
     * @return array{server: string, port: int, port_ssl: int, proto_version: int, encryption: int, referrals: int, mode: int}
     */
    private function ldapDefaults(): array
    {
        $raw = $this->database->fetchAllKeyValue(
            "SELECT name, value FROM settings WHERE name IN ('ldap_server', 'ldap_port', 'ldap_port_ssl', 'ldap_version', 'ldap_encryption', 'ldap_referrals', 'ldap_mode')",
        );
        $port = is_scalar($raw['ldap_port'] ?? null) && preg_match('/\A[1-9][0-9]{0,4}\z/', (string) $raw['ldap_port']) === 1 ? (int) $raw['ldap_port'] : 389;
        $portSsl = is_scalar($raw['ldap_port_ssl'] ?? null) && preg_match('/\A[1-9][0-9]{0,4}\z/', (string) $raw['ldap_port_ssl']) === 1 ? (int) $raw['ldap_port_ssl'] : 636;
        $proto = is_scalar($raw['ldap_version'] ?? null) && (int) $raw['ldap_version'] === 2 ? 2 : 3;
        $enc = is_scalar($raw['ldap_encryption'] ?? null) && in_array((int) $raw['ldap_encryption'], [0, 1, 2], true) ? (int) $raw['ldap_encryption'] : 0;
        $ref = is_scalar($raw['ldap_referrals'] ?? null) && (int) $raw['ldap_referrals'] === 1 ? 1 : 0;
        $mode = is_scalar($raw['ldap_mode'] ?? null) && in_array((int) $raw['ldap_mode'], [0, 1, 2], true) ? (int) $raw['ldap_mode'] : 0;

        return [
            'server' => is_scalar($raw['ldap_server'] ?? null) ? trim((string) $raw['ldap_server']) : '',
            'port' => $port >= 1 && $port <= 65535 ? $port : 389,
            'port_ssl' => $portSsl >= 1 && $portSsl <= 65535 ? $portSsl : 636,
            'proto_version' => $proto,
            'encryption' => $enc,
            'referrals' => $ref,
            'mode' => $mode,
        ];
    }

    /** @return array<string, mixed>|null */
    private function fetchDomainRow(int $id, bool $lock): ?array
    {
        $rows = $this->fetchDomainRows([$id], $lock);

        return $rows[$id] ?? null;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function fetchDomainRows(array $ids, bool $lock): array
    {
        $sorted = $ids;
        sort($sorted, SORT_NUMERIC);
        $forUpdate = $lock && $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
        $sql = 'SELECT d.domain_id, d.domain_name, d.type, d.enabled, d.defdomain, d.user_id,
                       l.domain_id AS ldap_domain_id, l.server, l.port, l.port_ssl, l.proto_version,
                       l.encryption, l.referrals, l.mode, l.dn, l.group_require, l.group_dn,
                       l.group_attrib, l.group_member_type, l.search_base, l.search_filter,
                       l.specific_dn, l.specific_password, l.cn_full_name, l.cn_email
                FROM user_domains AS d
                LEFT JOIN user_domains_ldap AS l ON l.domain_id = d.domain_id
                WHERE d.domain_id IN (?)
                ORDER BY d.domain_id ASC' . $forUpdate;

        $indexed = [];
        foreach ($this->database->fetchAllAssociative($sql, [$sorted], [ArrayParameterType::INTEGER]) as $row) {
            if (is_numeric($row['domain_id'] ?? null)) {
                $indexed[(int) $row['domain_id']] = $row;
            }
        }

        return $indexed;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{server: string, port: int, port_ssl: int, proto_version: int, encryption: int, referrals: int, mode: int} $defaults
     * @param array<int, string> $templateUsers
     */
    private function hydrateState(array $row, array $defaults, array $templateUsers): UserDomainEditorState
    {
        $hasLdap = $row['ldap_domain_id'] !== null;
        $userId = is_numeric($row['user_id'] ?? null) ? (int) $row['user_id'] : 0;
        if ($userId > 0 && !isset($templateUsers[$userId])) {
            $templateUsers[$userId] = '#' . $userId;
        }

        return new UserDomainEditorState(
            id: is_numeric($row['domain_id'] ?? null) ? (int) $row['domain_id'] : 0,
            domainName: is_scalar($row['domain_name'] ?? null) ? (string) $row['domain_name'] : '',
            type: is_numeric($row['type'] ?? null) && in_array((int) $row['type'], [1, 2], true) ? (int) $row['type'] : 2,
            userId: $userId,
            enabled: ($row['enabled'] ?? '') === 'on',
            defaultDomain: is_numeric($row['defdomain'] ?? null) && (int) $row['defdomain'] === 1,
            server: $hasLdap && is_scalar($row['server'] ?? null) ? (string) $row['server'] : $defaults['server'],
            port: $hasLdap && is_numeric($row['port'] ?? null) && (int) $row['port'] > 0 ? (int) $row['port'] : $defaults['port'],
            portSsl: $hasLdap && is_numeric($row['port_ssl'] ?? null) && (int) $row['port_ssl'] > 0 ? (int) $row['port_ssl'] : $defaults['port_ssl'],
            protoVersion: $hasLdap && is_numeric($row['proto_version'] ?? null) && in_array((int) $row['proto_version'], [2, 3], true) ? (int) $row['proto_version'] : $defaults['proto_version'],
            encryption: $hasLdap && is_numeric($row['encryption'] ?? null) && in_array((int) $row['encryption'], [0, 1, 2], true) ? (int) $row['encryption'] : $defaults['encryption'],
            referrals: $hasLdap && is_numeric($row['referrals'] ?? null) && in_array((int) $row['referrals'], [0, 1], true) ? (int) $row['referrals'] : $defaults['referrals'],
            mode: $hasLdap && is_numeric($row['mode'] ?? null) && in_array((int) $row['mode'], [0, 1, 2], true) ? (int) $row['mode'] : $defaults['mode'],
            dn: $hasLdap && is_scalar($row['dn'] ?? null) ? (string) $row['dn'] : '',
            groupRequire: $hasLdap && ($row['group_require'] ?? '') === 'on',
            groupDn: $hasLdap && is_scalar($row['group_dn'] ?? null) ? (string) $row['group_dn'] : '',
            groupAttrib: $hasLdap && is_scalar($row['group_attrib'] ?? null) ? (string) $row['group_attrib'] : '',
            groupMemberType: $hasLdap && is_numeric($row['group_member_type'] ?? null) && in_array((int) $row['group_member_type'], [1, 2], true) ? (int) $row['group_member_type'] : 1,
            searchBase: $hasLdap && is_scalar($row['search_base'] ?? null) ? (string) $row['search_base'] : '',
            searchFilter: $hasLdap && is_scalar($row['search_filter'] ?? null) ? (string) $row['search_filter'] : '',
            specificDn: $hasLdap && is_scalar($row['specific_dn'] ?? null) ? (string) $row['specific_dn'] : '',
            hasStoredPassword: $hasLdap && is_string($row['specific_password'] ?? null) && $row['specific_password'] !== '',
            cnFullName: $hasLdap && is_scalar($row['cn_full_name'] ?? null) ? (string) $row['cn_full_name'] : '',
            cnEmail: $hasLdap && is_scalar($row['cn_email'] ?? null) ? (string) $row['cn_email'] : '',
            templateUsers: $templateUsers,
            revision: $this->revisionOf($row),
        );
    }

    /** @param array<string, mixed> $row */
    private function revisionOf(array $row): string
    {
        $snapshot = [
            'domain_id' => is_numeric($row['domain_id'] ?? null) ? (int) $row['domain_id'] : 0,
            'domain_name' => is_scalar($row['domain_name'] ?? null) ? (string) $row['domain_name'] : '',
            'type' => is_numeric($row['type'] ?? null) ? (int) $row['type'] : 0,
            'enabled' => is_scalar($row['enabled'] ?? null) ? (string) $row['enabled'] : '',
            'defdomain' => is_numeric($row['defdomain'] ?? null) ? (int) $row['defdomain'] : 0,
            'user_id' => is_numeric($row['user_id'] ?? null) ? (int) $row['user_id'] : 0,
            'ldap_domain_id' => $row['ldap_domain_id'] !== null ? (int) (is_numeric($row['ldap_domain_id']) ? $row['ldap_domain_id'] : 0) : null,
            'server' => is_scalar($row['server'] ?? null) ? (string) $row['server'] : '',
            'port' => is_numeric($row['port'] ?? null) ? (int) $row['port'] : 0,
            'port_ssl' => is_numeric($row['port_ssl'] ?? null) ? (int) $row['port_ssl'] : 0,
            'proto_version' => is_numeric($row['proto_version'] ?? null) ? (int) $row['proto_version'] : 0,
            'encryption' => is_numeric($row['encryption'] ?? null) ? (int) $row['encryption'] : 0,
            'referrals' => is_numeric($row['referrals'] ?? null) ? (int) $row['referrals'] : 0,
            'mode' => is_numeric($row['mode'] ?? null) ? (int) $row['mode'] : 0,
            'dn' => is_scalar($row['dn'] ?? null) ? (string) $row['dn'] : '',
            'group_require' => is_scalar($row['group_require'] ?? null) ? (string) $row['group_require'] : '',
            'group_dn' => is_scalar($row['group_dn'] ?? null) ? (string) $row['group_dn'] : '',
            'group_attrib' => is_scalar($row['group_attrib'] ?? null) ? (string) $row['group_attrib'] : '',
            'group_member_type' => is_numeric($row['group_member_type'] ?? null) ? (int) $row['group_member_type'] : 0,
            'search_base' => is_scalar($row['search_base'] ?? null) ? (string) $row['search_base'] : '',
            'search_filter' => is_scalar($row['search_filter'] ?? null) ? (string) $row['search_filter'] : '',
            'specific_dn' => is_scalar($row['specific_dn'] ?? null) ? (string) $row['specific_dn'] : '',
            'password_hash' => hash('sha256', is_string($row['specific_password'] ?? null) ? $row['specific_password'] : ''),
            'cn_full_name' => is_scalar($row['cn_full_name'] ?? null) ? (string) $row['cn_full_name'] : '',
            'cn_email' => is_scalar($row['cn_email'] ?? null) ? (string) $row['cn_email'] : '',
        ];

        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    private function assertActorAuthorized(int $actorId): void
    {
        if ($actorId < 1) {
            throw new UserDomainAccessDenied('Access denied.');
        }

        $lock = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' LOCK IN SHARE MODE' : '';
        $actorRow = $this->database->fetchAssociative(
            'SELECT username, enabled, locked FROM user_auth WHERE id = ?' . $lock,
            [$actorId],
        );
        if (!is_array($actorRow) || ($actorRow['enabled'] ?? '') !== 'on' || ($actorRow['locked'] ?? '') === 'on') {
            throw new UserDomainAccessDenied('Access denied.');
        }

        $guestSetting = $this->database->fetchOne("SELECT value FROM settings WHERE name = 'guest_user'" . $lock);
        if (is_string($guestSetting) && $guestSetting !== '' && $guestSetting !== '0') {
            if ((ctype_digit($guestSetting) && (int) $guestSetting === $actorId) || $guestSetting === ($actorRow['username'] ?? '')) {
                throw new UserDomainAccessDenied('Access denied.');
            }
        }

        $directRealm1 = $this->database->fetchOne(
            'SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = 1' . $lock,
            [$actorId],
        );
        if ($directRealm1 === false) {
            throw new UserDomainAccessDenied('Access denied.');
        }

        $directConsole = $this->database->fetchOne(
            'SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = 8' . $lock,
            [$actorId],
        );
        if ($directConsole === false) {
            $groupConsole = $this->database->fetchOne(
                "SELECT r.realm_id
                 FROM user_auth_group_realm AS r
                 INNER JOIN user_auth_group_members AS m ON m.group_id = r.group_id
                 INNER JOIN user_auth_group AS g ON g.id = r.group_id
                 WHERE g.enabled = 'on' AND m.user_id = ? AND r.realm_id = 8
                 LIMIT 1" . $lock,
                [$actorId],
            );
            if ($groupConsole === false) {
                throw new UserDomainAccessDenied('Access denied.');
            }
        }
    }

    /**
     * One event for each record: a list of ids is not a valid audit target.
     *
     * @param list<int> $targetIds
     */
    private function recordAudit(string $correlationId, int $actorId, string $action, array $targetIds, string $decision, string $outcome): void
    {
        foreach ($targetIds as $targetId) {
            try {
                $this->audit->record(new AuditEvent($correlationId, $actorId, $action, self::TARGET_TYPE, (string) $targetId, $decision, $outcome));
            } catch (\Throwable) {
                // An audit failure changes neither what was written nor the events after it.
            }
        }
    }
}
