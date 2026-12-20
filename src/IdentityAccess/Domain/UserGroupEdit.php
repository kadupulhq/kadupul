<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain;

final readonly class UserGroupEdit
{
    public const int ID_MAX = 2_147_483_647;
    public const int MAX_SELECTION = 100;
    public const int NAME_MAX_LENGTH = 20;
    public const int DESCRIPTION_MAX_LENGTH = 255;
    public const string NAME_PATTERN = '/\A[A-Za-z0-9._\\\\@ -]{1,20}\z/D';

    /** @var list<string> */
    public const array OPERATIONS = ['delete', 'copy', 'enable', 'disable'];

    /** @var list<string> */
    public const array TABS = ['general', 'members', 'realms', 'permsg', 'permsd', 'permste', 'permstr', 'settings'];
}
