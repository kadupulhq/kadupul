<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Contract;

/** What a visibility exception names, by its type in user_auth_perms. */
enum VisibilitySubject: int
{
    case Graph = 1;
    case Device = 3;
    case GraphTemplate = 4;
}
