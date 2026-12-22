<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Port\UserGroupGateway;
use Kadupul\IdentityAccess\Infrastructure\Symfony\PrincipalKind;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @extends PrincipalActionController<
 *     array{items: list<array{id: int, name: string, revision: string}>},
 *     array{group_prefix: string}
 * >
 */
final readonly class UserGroupAdminActionController extends PrincipalActionController
{
    #[Route(
        '/administration/user-groups/actions/{operation}',
        name: 'user_group_action',
        requirements: ['operation' => 'delete|copy|enable|disable'],
        defaults: ['_native_session' => 'console'],
        methods: ['GET', 'HEAD', 'POST'],
    )]
    #[IsGranted('KADUPUL_REALM_1')]
    public function __invoke(string $operation, Request $request, UserGroupGateway $gateway): Response
    {
        return $this->confirm(
            $request,
            $operation,
            static fn(int $actorId, array $ids): array => ['items' => $gateway->select($actorId, $operation, $ids)],
            static function (int $actorId, array $revisions, array $options) use ($gateway, $operation): array {
                $gateway->apply($actorId, $operation, $revisions, $options['group_prefix']);

                return [];
            },
        );
    }

    #[\Override]
    protected function kind(): PrincipalKind
    {
        return PrincipalKind::Group;
    }

    #[\Override]
    protected function defaultOptions(array $selection): array
    {
        return ['group_prefix' => 'New Group'];
    }

    #[\Override]
    protected function submittedOptions(array $post): ?array
    {
        $prefix = $post['group_prefix'] ?? 'New Group';

        return is_string($prefix) ? ['group_prefix' => trim($prefix)] : null;
    }
}
