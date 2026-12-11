<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Csrf;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\NativeSessionTokenStorage;

/**
 * Give security.csrf.token_manager session-bound IDs as well as stateless ones.
 *
 * With framework.session disabled, FrameworkBundle builds a manager that only
 * knows stateless IDs. Legacy pages, Symfony and the authentication code share
 * the native PHP session, so session-bound IDs (CsrfTokenIds::PAGE and the
 * others in docs/migrations/csrf-symfony.md) are stored there.
 * LegacyRequestForgeryGuard::create() builds the same manager outside the kernel.
 */
final class CsrfTokenManagerConfiguration
{
    public const string SESSION_MANAGER = 'kadupul.csrf.session_token_manager';

    public static function register(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('security.csrf.same_origin_token_manager')) {
            return;
        }

        $container->setDefinition('security.csrf.token_storage', new Definition(NativeSessionTokenStorage::class));
        $container->setDefinition(self::SESSION_MANAGER, new Definition(CsrfTokenManager::class, [
            new Reference('security.csrf.token_generator'),
            new Reference('security.csrf.token_storage'),
            new Reference('request_stack'),
        ]));
        $container->getDefinition('security.csrf.same_origin_token_manager')
            ->replaceArgument(2, new Reference(self::SESSION_MANAGER));
    }
}
