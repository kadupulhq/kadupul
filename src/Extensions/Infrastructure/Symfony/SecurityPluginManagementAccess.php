<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Infrastructure\Symfony;

use Kadupul\Extensions\Application\Port\PluginManagementAccess;
use Kadupul\Extensions\Application\Query\PluginManagementAccessDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Admits the console account through RealmVoter: Console Access (realm 8), as
 * every console feature requires, and Plugin Management (realm 101). The
 * native session firewall on the plugin routes supplies the voter's token.
 */
#[AsAlias(PluginManagementAccess::class)]
final readonly class SecurityPluginManagementAccess implements PluginManagementAccess
{
    public function __construct(private ConsoleAccess $console, private AuthorizationCheckerInterface $authorization) {}

    #[\Override]
    public function authorize(): Actor
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new PluginManagementAccessDenied(true);
        }
        if (!$this->authorization->isGranted('KADUPUL_REALM_8') || !$this->authorization->isGranted('KADUPUL_REALM_101')) {
            throw new PluginManagementAccessDenied();
        }

        return $actor;
    }
}
