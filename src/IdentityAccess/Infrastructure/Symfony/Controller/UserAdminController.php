<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Port\UserAdminGateway;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalKind;
use Kadupul\IdentityAccess\Infrastructure\Symfony\SubmittedValue;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class UserAdminController extends PrincipalEditorController
{
    #[Route('/administration/users/new', name: 'user_admin_create', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/administration/users/{id}/edit', name: 'user_admin_edit', requirements: ['id' => '[1-9][0-9]{0,7}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_1')]
    public function edit(Request $request, UserAdminGateway $gateway, int $id = 0): Response
    {
        return $this->editPage($request, $gateway, $id);
    }

    #[Route('/administration/users/{id}/permissions', name: 'user_admin_permissions', requirements: ['id' => '[1-9][0-9]{0,7}'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_1')]
    public function permissions(int $id, Request $request, UserAdminGateway $gateway): Response
    {
        return $this->changePermissions($request, $gateway, $id);
    }

    #[\Override]
    protected function kind(): PrincipalKind
    {
        return PrincipalKind::User;
    }

    #[\Override]
    protected function scalarFields(): array
    {
        return ['username', 'full_name', 'email_address', 'password', 'password_confirm', 'realm', 'login_opts', 'revision'];
    }

    #[\Override]
    protected function storedValues(array $state): array
    {
        return [
            'username' => is_string($state['username'] ?? null) ? $state['username'] : '',
            'full_name' => is_string($state['full_name'] ?? null) ? $state['full_name'] : '',
            'email_address' => is_string($state['email_address'] ?? null) ? $state['email_address'] : '',
            'realm' => is_int($state['realm'] ?? null) ? $state['realm'] : 0,
            'enabled' => (bool) ($state['enabled'] ?? true),
            'locked' => (bool) ($state['locked'] ?? false),
            'must_change_password' => (bool) ($state['must_change_password'] ?? false),
            'password_change' => (bool) ($state['password_change'] ?? true),
            'graph_settings' => (bool) ($state['graph_settings'] ?? true),
            'show_tree' => (bool) ($state['show_tree'] ?? true),
            'show_list' => (bool) ($state['show_list'] ?? true),
            'show_preview' => (bool) ($state['show_preview'] ?? true),
            'login_opts' => is_int($state['login_opts'] ?? null) ? $state['login_opts'] : 1,
        ];
    }

    #[\Override]
    protected function submittedValues(array $post, array $stored): array
    {
        return [
            'username' => trim(SubmittedValue::string($post['username'] ?? null)),
            'full_name' => trim(SubmittedValue::string($post['full_name'] ?? null)),
            'email_address' => trim(SubmittedValue::string($post['email_address'] ?? null)),
            'realm' => SubmittedValue::int($post['realm'] ?? null, (int) $stored['realm']),
            'enabled' => ($post['enabled'] ?? '') === 'on',
            'locked' => ($post['locked'] ?? '') === 'on',
            'must_change_password' => ($post['must_change_password'] ?? '') === 'on',
            'password_change' => ($post['password_change'] ?? '') === 'on',
            'graph_settings' => ($post['graph_settings'] ?? '') === 'on',
            'show_tree' => ($post['show_tree'] ?? '') === 'on',
            'show_list' => ($post['show_list'] ?? '') === 'on',
            'show_preview' => ($post['show_preview'] ?? '') === 'on',
            'login_opts' => SubmittedValue::int($post['login_opts'] ?? null, 1),
        ];
    }

    #[\Override]
    protected function secretValues(array $post): array
    {
        return [
            'password' => SubmittedValue::string($post['password'] ?? null),
            'password_confirm' => SubmittedValue::string($post['password_confirm'] ?? null),
        ];
    }
}
