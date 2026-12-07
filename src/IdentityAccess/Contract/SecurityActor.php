<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Contract;

/**
 * The actor the Symfony Security firewall authenticated for this request, so
 * modules can read it without the firewall's user class. Voters decide access.
 */
interface SecurityActor
{
    public function current(): ?Actor;
}
