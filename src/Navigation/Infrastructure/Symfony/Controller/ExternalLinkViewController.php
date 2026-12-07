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
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Markup;

/** One External Link page: its own realm (10000 plus its ID) admits the viewer, guest sessions included. */
final readonly class ExternalLinkViewController
{
    #[Route('/links/{id}/view', name: 'navigation_link_view', requirements: ['id' => '[1-9][0-9]{0,7}'], methods: ['GET', 'HEAD'])]
    public function __invoke(int $id, SecurityActor $security, AuthorizationCheckerInterface $authorization, ViewExternalLink $view, Environment $twig, TranslatorInterface $translator): Response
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
            $page = $view($viewer, $id);
        } catch (\RuntimeException) {
            return new Response($translator->trans('The page could not be loaded. Reload before retrying.', [], 'navigation'), 502, $headers);
        }
        if ($page === null) {
            return new Response($translator->trans('Page is not defined.  Therefore, it cannot be displayed.', [], 'navigation'), 404, $headers);
        }

        return new Response($twig->render('navigation/link_view.html.twig', [
            'page' => $page,
            // Content files are operator-installed PHP that ran with the
            // installation's privileges; this keeps their HTML as link.php
            // printed it. It is not a sanitizer and never carries request or
            // stored-field text: titles and URLs are escaped by the template.
            'content' => $page->kind === ExternalLinkView::CONTENT ? new Markup((string) $page->html, 'UTF-8') : null,
        ]), $page->kind === ExternalLinkView::BLOCKED ? 422 : 200, $headers);
    }
}
