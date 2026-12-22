<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain;

final readonly class UserDomainEdit
{
    public const int ID_MAX = 2_147_483_647;
    public const int MAX_SELECTION = 100;
    public const int NAME_MAX_LENGTH = 20;
    public const int SERVER_MAX_LENGTH = 128;
    public const int DN_MAX_LENGTH = 128;
    public const int SEARCH_FILTER_MAX_LENGTH = 512;
    public const int PASSWORD_MAX_LENGTH = 128;
    public const int CN_MAX_LENGTH = 50;

    /** @var list<string> */
    public const array OPERATIONS = ['delete', 'disable', 'enable', 'make-default', 'duplicate'];

    public function __construct(
        public string $domainName,
        public int $type,
        public int $userId,
        public bool $enabled,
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
        public string $specificPassword,
        public bool $clearSpecificPassword,
        public string $cnFullName,
        public string $cnEmail,
    ) {}
}
