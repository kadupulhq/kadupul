<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Navigation\Application\Port\LinkAccess;
use Kadupul\Navigation\Application\Port\LinkStore;
use Kadupul\Navigation\Application\Port\LinkPreferences;
use Kadupul\Navigation\Application\Query\LinkAccessDenied;
use Kadupul\Navigation\Application\Query\ListLinks;
use Kadupul\Navigation\Infrastructure\Symfony\LinkListParameters;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** Serves the External Links list, restoring and storing each user's filters. */
final class LinkListController
{
    /** Renders one page of links; remembered filters are used unless the request carries "clear", and are saved only on the primary collector. */
    #[Route('/links', name: 'navigation_links', methods: ['GET', 'HEAD'])]
    public function __invoke(Request $request, ConsoleAccess $console, LinkAccess $access, LinkStore $store, LinkPreferences $preferences, LegacyConfiguration $configuration, ListLinks $list, Environment $twig, TranslatorInterface $translator): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'navigation'), 401, $headers);
        }
        try {
            $access->authorize();
        } catch (LinkAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'navigation'), $error->unauthenticated ? 401 : 403, $headers);
        }
        try {
            $query = $request->query->all();
            $remembered = isset($query['clear']) ? [] : ($preferences->load() ?? []);
            $filters = LinkListParameters::parse(array_replace($remembered, $query), $store->defaultRows());
            foreach (['filter', 'rows'] as $key) {
                if (array_key_exists($key, $query) && $filters[$key] !== ($remembered[$key] ?? $filters[$key])) {
                    $filters['page'] = '1';
                }
            }
            $saved = $filters;
            unset($saved['limit']);
            if (($configuration->values()['collector_id'] ?? null) === 1) {
                $preferences->save($saved);
            }
            $page = $list($filters);
        } catch (LinkAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'navigation'), $error->unauthenticated ? 401 : 403, $headers);
        } catch (\InvalidArgumentException $error) {
            return new Response($translator->trans($error->getMessage(), [], 'navigation'), 400, $headers);
        }
        $urlPath = $configuration->values()['url_path'] ?? '/';
        return new Response($twig->render('navigation/links.html.twig', ['links' => $page['links'], 'filters' => $filters, 'total' => $page['total'], 'viewPath' => rtrim(is_string($urlPath) ? $urlPath : '/', '/') . '/link.php']), 200, $headers);
    }
}
