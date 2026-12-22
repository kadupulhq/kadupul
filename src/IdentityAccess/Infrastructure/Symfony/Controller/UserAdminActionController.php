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

/**
 * @extends PrincipalActionController<
 *     array{items: list<array{id: int, name: string, revision: string}>, realms: array<int, string>, template_users: array<int, string>},
 *     array{new_username: string, new_fullname: string, new_realm: int, template_user: int}
 * >
 */
final readonly class UserAdminActionController extends PrincipalActionController
{
    #[Route(
        '/administration/users/actions/{operation}',
        name: 'user_admin_action',
        requirements: ['operation' => 'delete|copy|enable|disable|batch-copy'],
        defaults: ['_native_session' => 'console'],
        methods: ['GET', 'HEAD', 'POST'],
    )]
    #[IsGranted('KADUPUL_REALM_1')]
    public function __invoke(string $operation, Request $request, UserAdminGateway $gateway): Response
    {
        return $this->confirm(
            $request,
            $operation,
            static fn(int $actorId, array $ids): array => $gateway->select($actorId, $operation, $ids),
            static fn(int $actorId, array $revisions, array $options): array => $gateway->apply($actorId, $operation, $revisions, $options),
            $operation === 'copy' ? 'Select a single User to copy.' : null,
        );
    }

    #[\Override]
    protected function kind(): PrincipalKind
    {
        return PrincipalKind::User;
    }

    #[\Override]
    protected function defaultOptions(array $selection): array
    {
        return [
            'new_username' => '',
            'new_fullname' => '',
            'new_realm' => 0,
            'template_user' => array_key_first($selection['template_users']) ?? 0,
        ];
    }

    #[\Override]
    protected function submittedOptions(array $post): ?array
    {
        if (!SubmittedValue::areScalar($post, ['new_username', 'new_fullname', 'new_realm', 'template_user'])) {
            return null;
        }

        return [
            'new_username' => trim(SubmittedValue::string($post['new_username'] ?? null)),
            'new_fullname' => trim(SubmittedValue::string($post['new_fullname'] ?? null)),
            'new_realm' => SubmittedValue::int($post['new_realm'] ?? null, 0),
            'template_user' => SubmittedValue::int($post['template_user'] ?? null, 0),
        ];
    }
}
