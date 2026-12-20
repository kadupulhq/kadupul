<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain;

final readonly class UserAdminEdit
{
    public const int ID_MAX = 16_777_215;
    public const int MAX_SELECTION = 100;
    public const int USERNAME_MAX_LENGTH = 50;
    public const int FULL_NAME_MAX_LENGTH = 100;
    public const int EMAIL_MAX_LENGTH = 128;
    public const string USERNAME_PATTERN = '/\A[A-Za-z0-9._\\\\@ -]{1,50}\z/D';

    /** @var list<string> */
    public const array OPERATIONS = ['delete', 'copy', 'enable', 'disable', 'batch-copy'];

    /** @var list<string> */
    public const array TABS = ['general', 'realms', 'permsgr', 'permsg', 'permsd', 'permste', 'permstr', 'settings'];
}
