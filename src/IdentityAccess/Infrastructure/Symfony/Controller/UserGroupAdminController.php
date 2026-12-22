<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Port\UserGroupGateway;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalKind;
use Kadupul\IdentityAccess\Infrastructure\Symfony\SubmittedValue;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class UserGroupAdminController extends PrincipalEditorController
{
    #[Route('/administration/user-groups/new', name: 'user_group_create', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/administration/user-groups/{id}/edit', name: 'user_group_edit', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_1')]
    public function edit(Request $request, UserGroupGateway $gateway, int $id = 0): Response
    {
        return $this->editPage($request, $gateway, $id);
    }

    #[Route('/administration/user-groups/{id}/permissions', name: 'user_group_permissions', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_1')]
    public function permissions(int $id, Request $request, UserGroupGateway $gateway): Response
    {
        return $this->changePermissions($request, $gateway, $id);
    }

    #[\Override]
    protected function kind(): PrincipalKind
    {
        return PrincipalKind::Group;
    }

    #[\Override]
    protected function scalarFields(): array
    {
        return ['name', 'description', 'show_tree', 'show_list', 'show_preview', 'login_opts', 'revision'];
    }

    #[\Override]
    protected function storedValues(array $state): array
    {
        return [
            'name' => is_string($state['name'] ?? null) ? $state['name'] : '',
            'description' => is_string($state['description'] ?? null) ? $state['description'] : '',
            'enabled' => (bool) ($state['enabled'] ?? true),
            'graph_settings' => (bool) ($state['graph_settings'] ?? true),
            'show_tree' => is_string($state['show_tree'] ?? null) ? $state['show_tree'] : '1',
            'show_list' => is_string($state['show_list'] ?? null) ? $state['show_list'] : '1',
            'show_preview' => is_string($state['show_preview'] ?? null) ? $state['show_preview'] : '1',
            'login_opts' => is_int($state['login_opts'] ?? null) ? $state['login_opts'] : 1,
        ];
    }

    #[\Override]
    protected function submittedValues(array $post, array $stored): array
    {
        return [
            'name' => trim(SubmittedValue::string($post['name'] ?? null)),
            'description' => trim(SubmittedValue::string($post['description'] ?? null)),
            'enabled' => ($post['enabled'] ?? '') === 'on',
            'graph_settings' => ($post['graph_settings'] ?? '') === 'on',
            'show_tree' => SubmittedValue::string($post['show_tree'] ?? null, '1'),
            'show_list' => SubmittedValue::string($post['show_list'] ?? null, '1'),
            'show_preview' => SubmittedValue::string($post['show_preview'] ?? null, '1'),
            'login_opts' => SubmittedValue::int($post['login_opts'] ?? null, 1),
        ];
    }
}
