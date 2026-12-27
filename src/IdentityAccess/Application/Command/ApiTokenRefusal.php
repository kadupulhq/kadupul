<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

/** Why a token was not issued. */
enum ApiTokenRefusal
{
    case Name;
    case Lifetime;
    case Account;
    case NameTaken;
    case Limit;
}
