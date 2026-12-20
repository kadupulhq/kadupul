<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Domain\UserGroupEdit;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class LegacyUserGroupAdminController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'user_group';
    private const array LIST_KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction'];
    private const array SORT_ALIASES = [
        'policy_graphs' => 'graph_policy',
        'policy_hosts' => 'device_policy',
        'policy_graph_templates' => 'template_policy',
    ];

    #[Route('/administration/user-groups/legacy', name: 'user_group_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_1')]
    public function __invoke(
        Request $request,
        ConsoleAccess $console,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        if ($console->consoleActor() === null) {
            return new Response($translator->trans('Access denied.', [], self::DOMAIN), 401, self::HEADERS);
        }

        if ($request->isMethod('POST')) {
            return new Response(
                $translator->trans('This User Group form has expired. Open User Groups again and use the current editor.', [], self::DOMAIN),
                409,
                self::HEADERS,
            );
        }

        $query = $request->query->all();
        if (isset($query['update_policy'])) {
            return new Response(
                $translator->trans('State-changing actions require POST.', [], self::DOMAIN),
                405,
                self::HEADERS + ['Allow' => 'GET, HEAD'],
            );
        }

        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return new Response($translator->trans('Invalid User Group link.', [], self::DOMAIN), 400, self::HEADERS);
        }

        if ($action === '' || $action === 'list') {
            try {
                $listParams = LegacyListLinks::listQuery(ListScreen::UserGroups, $query, self::LIST_KEYS, self::SORT_ALIASES);
            } catch (\InvalidArgumentException) {
                return new Response($translator->trans('Invalid User Group link.', [], self::DOMAIN), 400, self::HEADERS);
            }

            return new RedirectResponse($urls->generate('admin_user_groups', $listParams), 302, self::HEADERS);
        }

        if ($action === 'edit') {
            $rawId = $query['id'] ?? null;
            if ($rawId === null || $rawId === '' || $rawId === '0') {
                return new RedirectResponse($urls->generate('user_group_create'), 302, self::HEADERS);
            }
            if (!is_string($rawId) || preg_match('/\A[1-9][0-9]{0,9}\z/D', $rawId) !== 1 || (int) $rawId > UserGroupEdit::ID_MAX) {
                return new Response($translator->trans('Invalid User Group link.', [], self::DOMAIN), 400, self::HEADERS);
            }
            $params = ['id' => (int) $rawId];
            $rawTab = $query['tab'] ?? null;
            if ($rawTab !== null) {
                if (!is_string($rawTab) || !in_array($rawTab, UserGroupEdit::TABS, true)) {
                    return new Response($translator->trans('Invalid User Group editor tab.', [], self::DOMAIN), 400, self::HEADERS);
                }
                $params['tab'] = $rawTab;
            }

            return new RedirectResponse($urls->generate('user_group_edit', $params), 302, self::HEADERS);
        }

        return new Response(
            $translator->trans('Open User Groups and use their current forms.', [], self::DOMAIN),
            405,
            self::HEADERS + ['Allow' => 'GET, HEAD'],
        );
    }
}
