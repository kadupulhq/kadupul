<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\AccessAttribute;
use Kadupul\IdentityAccess\Contract\SecurityActor;
use Kadupul\Navigation\Application\Query\ViewExternalLink;
use Kadupul\Navigation\Application\ReadModel\ExternalLinkView;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Kadupul\Platform\Contract\InstallationPaths;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** One External Link page: its own realm (10000 plus its ID) admits the viewer, guest sessions included. */
final readonly class ExternalLinkViewController
{
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/links/{id}/view', name: 'navigation_link_view', requirements: ['id' => '[1-9][0-9]{0,7}'], methods: ['GET', 'HEAD'])]
    public function __invoke(int $id, SecurityActor $security, AuthorizationCheckerInterface $authorization, ViewExternalLink $view, Environment $twig, TranslatorInterface $translator, InstallationPaths $paths): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $viewer = $security->current();
        if ($viewer === null) {
            return new Response($translator->trans('Access denied.', [], 'navigation'), 401, $headers);
        }
        // The realm is checked before the link is read, so a refused viewer
        // cannot tell a missing link from one it may not open.
        if (!$authorization->isGranted(AccessAttribute::VIEW_EXTERNAL_LINK, $id)) {
            return new Response($translator->trans('Access denied.', [], 'navigation'), 403, $headers);
        }
        try {
            $page = $view($id);
        } catch (\RuntimeException) {
            return new Response($translator->trans('The page could not be loaded. Reload before retrying.', [], 'navigation'), 502, $headers);
        }
        if ($page === null) {
            return new Response($translator->trans('Page is not defined.  Therefore, it cannot be displayed.', [], 'navigation'), 404, $headers);
        }

        if ($page->kind === ExternalLinkView::CONTENT) {
            return new RedirectResponse($paths->path('link.php') . '?id=' . $id, 302, $headers);
        }

        return new Response($twig->render('navigation/link_view.html.twig', [
            'page' => $page,
        ]), $page->kind === ExternalLinkView::BLOCKED ? 422 : 200, $headers);
    }
}
