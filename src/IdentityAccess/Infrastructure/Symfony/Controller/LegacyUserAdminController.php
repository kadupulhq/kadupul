<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Domain\UserAdminEdit;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class LegacyUserAdminController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'user_admin';

    #[Route('/administration/users/legacy', name: 'user_admin_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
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
                $translator->trans('This User form has expired. Open Users again and use the current editor.', [], self::DOMAIN),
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
            return new Response($translator->trans('Invalid User link.', [], self::DOMAIN), 400, self::HEADERS);
        }

        if ($action === '') {
            $listParams = [];
            if (is_string($query['filter'] ?? null) && $query['filter'] !== '' && mb_strlen($query['filter'], 'UTF-8') <= 255) {
                $listParams['filter'] = $query['filter'];
            }

            return new RedirectResponse($urls->generate('admin_users', $listParams), 302, self::HEADERS);
        }

        if ($action === 'user_edit') {
            $rawId = $query['id'] ?? null;
            if ($rawId === null || $rawId === '' || $rawId === '0') {
                return new RedirectResponse($urls->generate('user_admin_create'), 302, self::HEADERS);
            }
            if (!is_string($rawId) || preg_match('/\A[1-9][0-9]{0,7}\z/D', $rawId) !== 1 || (int) $rawId > UserAdminEdit::ID_MAX) {
                return new Response($translator->trans('Invalid User link.', [], self::DOMAIN), 400, self::HEADERS);
            }
            $params = ['id' => (int) $rawId];
            $rawTab = $query['tab'] ?? null;
            if ($rawTab !== null) {
                if (!is_string($rawTab) || !in_array($rawTab, UserAdminEdit::TABS, true)) {
                    return new Response($translator->trans('Invalid User editor tab.', [], self::DOMAIN), 400, self::HEADERS);
                }
                $params['tab'] = $rawTab;
            }

            return new RedirectResponse($urls->generate('user_admin_edit', $params), 302, self::HEADERS);
        }

        return new Response(
            $translator->trans('Open Users and use their current forms.', [], self::DOMAIN),
            405,
            self::HEADERS + ['Allow' => 'GET, HEAD'],
        );
    }
}
