<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\SecurityActor;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compatibility URL for the Symfony viewer. The native link.php entry point
 * remains available for installed content. This redirect drops header=false:
 * Symfony reads realms on every request.
 */
final readonly class LegacyExternalLinkViewController
{
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/links/view/legacy', name: 'navigation_link_view_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, SecurityActor $security, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($security->current() === null) {
            return new Response($translator->trans('Access denied.', [], 'navigation'), 401, $headers);
        }
        if ($request->isMethod('POST')) {
            return new Response($translator->trans('Open the link again to view its page.', [], 'navigation'), 405, $headers + ['Allow' => 'GET, HEAD']);
        }
        $id = $request->query->all()['id'] ?? null;
        $header = $request->query->all()['header'] ?? null;
        if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,7}\z/D', $id) !== 1 || ($header !== null && !is_string($header))) {
            return new Response($translator->trans('Page is not defined.  Therefore, it cannot be displayed.', [], 'navigation'), 404, $headers);
        }

        return new RedirectResponse($urls->generate('navigation_link_view', ['id' => (int) $id]), 302, $headers);
    }
}
