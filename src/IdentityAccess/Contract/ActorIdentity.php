<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Contract;

/**
 * The Symfony Security user of a native session request, as other modules
 * read it through #[CurrentUser]: the authenticated actor and nothing else.
 */
interface ActorIdentity
{
    public Actor $actor { get; }
}
