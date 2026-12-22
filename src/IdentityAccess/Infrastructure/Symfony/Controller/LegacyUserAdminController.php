<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Port\UserAdminGateway;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalKind;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class LegacyUserAdminController extends LegacyPrincipalController
{
    #[Route('/administration/users/legacy', name: 'user_admin_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_1')]
    public function __invoke(Request $request, UserAdminGateway $gateway): Response
    {
        return $this->forward($request, $gateway, PrincipalKind::User, 'user_edit', [
            'username' => 'name',
            'realm' => 'auth_realm',
            'policy_graphs' => 'graph_policy',
            'policy_hosts' => 'device_policy',
            'policy_graph_templates' => 'template_policy',
            'dtime' => 'last_attempt',
        ]);
    }
}
