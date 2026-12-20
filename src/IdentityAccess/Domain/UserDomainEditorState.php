<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain;

final readonly class UserDomainEditorState
{
    /**
     * @param array<int, string> $templateUsers
     */
    public function __construct(
        public int $id,
        public string $domainName,
        public int $type,
        public int $userId,
        public bool $enabled,
        public bool $defaultDomain,
        public string $server,
        public int $port,
        public int $portSsl,
        public int $protoVersion,
        public int $encryption,
        public int $referrals,
        public int $mode,
        public string $dn,
        public bool $groupRequire,
        public string $groupDn,
        public string $groupAttrib,
        public int $groupMemberType,
        public string $searchBase,
        public string $searchFilter,
        public string $specificDn,
        public bool $hasStoredPassword,
        public string $cnFullName,
        public string $cnEmail,
        public array $templateUsers,
        public string $revision,
    ) {}

    /** @return array<string, mixed> */
    public function formData(): array
    {
        return [
            'domain_name' => $this->domainName,
            'type' => $this->type,
            'user_id' => $this->userId,
            'enabled' => $this->enabled,
            'server' => $this->server,
            'port' => (string) $this->port,
            'port_ssl' => (string) $this->portSsl,
            'proto_version' => $this->protoVersion,
            'encryption' => $this->encryption,
            'referrals' => $this->referrals,
            'mode' => $this->mode,
            'dn' => $this->dn,
            'group_require' => $this->groupRequire,
            'group_dn' => $this->groupDn,
            'group_attrib' => $this->groupAttrib,
            'group_member_type' => $this->groupMemberType,
            'search_base' => $this->searchBase,
            'search_filter' => $this->searchFilter,
            'specific_dn' => $this->specificDn,
            'specific_password' => '',
            'specific_password_clear' => false,
            'cn_full_name' => $this->cnFullName,
            'cn_email' => $this->cnEmail,
            'revision' => $this->revision,
        ];
    }

    /** @param array<string, mixed> $data */
    public function edit(array $data): UserDomainEdit
    {
        $portRaw = is_scalar($data['port'] ?? null) ? trim((string) $data['port']) : '';
        $portSslRaw = is_scalar($data['port_ssl'] ?? null) ? trim((string) $data['port_ssl']) : '';

        return new UserDomainEdit(
            domainName: is_scalar($data['domain_name'] ?? null) ? trim((string) $data['domain_name']) : '',
            type: is_int($data['type'] ?? null) ? $data['type'] : $this->type,
            userId: is_int($data['user_id'] ?? null) ? $data['user_id'] : 0,
            enabled: (bool) ($data['enabled'] ?? false),
            server: is_scalar($data['server'] ?? null) ? trim((string) $data['server']) : '',
            port: preg_match('/\A[1-9][0-9]{0,4}\z/', $portRaw) === 1 ? (int) $portRaw : -1,
            portSsl: preg_match('/\A[1-9][0-9]{0,4}\z/', $portSslRaw) === 1 ? (int) $portSslRaw : -1,
            protoVersion: is_int($data['proto_version'] ?? null) ? $data['proto_version'] : 3,
            encryption: is_int($data['encryption'] ?? null) ? $data['encryption'] : 0,
            referrals: is_int($data['referrals'] ?? null) ? $data['referrals'] : 0,
            mode: is_int($data['mode'] ?? null) ? $data['mode'] : 0,
            dn: is_scalar($data['dn'] ?? null) ? trim((string) $data['dn']) : '',
            groupRequire: (bool) ($data['group_require'] ?? false),
            groupDn: is_scalar($data['group_dn'] ?? null) ? trim((string) $data['group_dn']) : '',
            groupAttrib: is_scalar($data['group_attrib'] ?? null) ? trim((string) $data['group_attrib']) : '',
            groupMemberType: is_int($data['group_member_type'] ?? null) ? $data['group_member_type'] : 1,
            searchBase: is_scalar($data['search_base'] ?? null) ? trim((string) $data['search_base']) : '',
            searchFilter: is_scalar($data['search_filter'] ?? null) ? trim((string) $data['search_filter']) : '',
            specificDn: is_scalar($data['specific_dn'] ?? null) ? trim((string) $data['specific_dn']) : '',
            specificPassword: is_string($data['specific_password'] ?? null) ? $data['specific_password'] : '',
            clearSpecificPassword: (bool) ($data['specific_password_clear'] ?? false),
            cnFullName: is_scalar($data['cn_full_name'] ?? null) ? trim((string) $data['cn_full_name']) : '',
            cnEmail: is_scalar($data['cn_email'] ?? null) ? trim((string) $data['cn_email']) : '',
        );
    }
}
