<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

final class ApiTokenRefused extends \RuntimeException
{
    public function __construct(public readonly ApiTokenRefusal $reason)
    {
        parent::__construct('The API token was not issued: ' . $reason->name . '.');
    }
}
