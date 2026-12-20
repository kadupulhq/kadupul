<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Port\AccountProfileGateway;
use Kadupul\IdentityAccess\Domain\AccountProfileRejected;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\SessionIdentity;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class LegacyAccountProfileController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'account_profile';
    private const string PAGE_CSRF_ID = 'kadupul_page';

    #[Route('/account/profile/legacy', name: 'account_profile_legacy', methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_20')]
    public function __invoke(
        Request $request,
        #[CurrentUser]
        ?SessionIdentity $user,
        AccountProfileGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        if ($user === null) {
            return new Response($translator->trans('Access denied.', [], self::DOMAIN), 401, self::HEADERS);
        }

        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return new Response($translator->trans('Invalid profile request.', [], self::DOMAIN), 400, self::HEADERS);
        }

        if ($request->isMethod('POST')) {
            $post = $request->request->all();
            $postAction = $post['action'] ?? $action;
            if ($postAction !== 'update_data') {
                return new Response(
                    $translator->trans('This legacy form has expired. Reload the page and submit the updated form.', [], self::DOMAIN),
                    409,
                    self::HEADERS,
                );
            }

            $token = self::submittedPageToken($request, $post);
            if ($token === null || !$csrf->isTokenValid(new CsrfToken(self::PAGE_CSRF_ID, $token))) {
                return new Response($translator->trans('The form token is invalid. Reload the page and try again.', [], self::DOMAIN), 403, self::HEADERS);
            }

            $rawTab = $query['tab'] ?? ($post['tab'] ?? 'general');
            $name = $post['name'] ?? null;
            $value = $post['value'] ?? '';
            if (!is_string($rawTab)
                || ($rawTab !== '' && preg_match('/\A[a-zA-Z_]{1,40}\z/D', $rawTab) !== 1)
                || !is_string($name)
                || !is_scalar($value)) {
                return new Response($translator->trans('Invalid profile request.', [], self::DOMAIN), 400, self::HEADERS);
            }

            try {
                $gateway->updateSetting($user->actor->id, $rawTab !== '' ? $rawTab : 'general', $name, (string) $value);
            } catch (AccountProfileRejected $error) {
                return new Response($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN), 422, self::HEADERS);
            } catch (\Throwable) {
                return new Response($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN), 502, self::HEADERS);
            }

            return new Response('', 204, self::HEADERS);
        }

        if (!in_array($action, ['', 'edit', 'noreturn'], true)) {
            return new Response(
                $translator->trans('State-changing actions require POST.', [], self::DOMAIN),
                405,
                self::HEADERS + ['Allow' => 'GET, HEAD'],
            );
        }

        $params = [];
        $rawTab = $query['tab'] ?? null;
        if ($rawTab !== null) {
            if (!is_string($rawTab) || preg_match('/\A[a-zA-Z_]{1,40}\z/D', $rawTab) !== 1) {
                return new Response($translator->trans('Invalid profile tab.', [], self::DOMAIN), 400, self::HEADERS);
            }
            $params['tab'] = $rawTab;
        }

        return new RedirectResponse($urls->generate('account_profile', $params), 302, self::HEADERS);
    }

    /** @param array<array-key, mixed> $post */
    private static function submittedPageToken(Request $request, array $post): ?string
    {
        foreach ([$request->headers->get('X-CSRF-Token'), $post['_csrf_token'] ?? null, $post['__csrf_magic'] ?? null] as $candidate) {
            if ($candidate !== null) {
                return is_string($candidate) && $candidate !== '' ? $candidate : null;
            }
        }

        return null;
    }
}
