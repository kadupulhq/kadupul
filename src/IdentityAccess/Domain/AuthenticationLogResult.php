<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain;

/** user_log.result codes, as the User Login History page reads them. */
enum AuthenticationLogResult: int
{
    case Failed = 0;
    case Password = 1;
    case Token = 2;
    case PasswordChange = 3;
}
