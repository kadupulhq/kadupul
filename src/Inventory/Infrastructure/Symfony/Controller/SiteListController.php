<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Controller;

use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Application\Query\ListSites;
use Kadupul\Inventory\Infrastructure\Symfony\SiteListParameters;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Kadupul\Platform\Contract\LegacyConfiguration;

/**
 * The site list, served as an HTML page or a JSON page.
 */
final class SiteListController
{
    /**
     * Parses the filters and returns the matching page of sites in the requested format.
     * Errors are returned as JSON: 401 or 403 when access is denied and 400 for invalid filters. Responses are private and not cacheable.
     */
    #[Route('/inventory/sites', name: 'inventory_sites', methods: ['GET', 'HEAD'])]
    #[Route('/inventory/sites.json', name: 'inventory_sites_json', defaults: ['_format' => 'json'], methods: ['GET', 'HEAD'])]
    public function __invoke(Request $request, ListSites $list, Environment $twig, LegacyConfiguration $configuration): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $criteria = SiteListParameters::parse($request->query->all());
            $result = $list($criteria);
        } catch (InventoryAccessDenied $error) {
            return new JsonResponse(['error' => $error->getMessage()], $error->unauthenticated ? 401 : 403, $headers);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'Invalid site list filters.'], 400, $headers);
        }
        if ($request->getRequestFormat() === 'json') {
            return new JsonResponse(['sites' => $result->sites, 'page' => $criteria->page,
                'pageSize' => $criteria->pageSize, 'hasNext' => $result->hasNext], 200, $headers);
        }
        $config = $configuration->values();
        $urlPath = is_string($config['url_path'] ?? null) ? $config['url_path'] : '';
        return new Response($twig->render('inventory/sites.html.twig', ['result' => $result, 'criteria' => $criteria, 'filters' => SiteListParameters::encode($criteria), 'completed' => $request->query->all()['completed'] ?? '', 'legacyDeviceUrl' => ($config['collector_id'] ?? 1) === 1 ? null : rtrim($urlPath, '/') . '/host.php']), 200, $headers);
    }
}
