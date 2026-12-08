<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewCollectionDetails;
use Kadupul\Navigation\Application\Port\CollectionDetailsAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\CollectionView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class CollectionDetailsController
{
    #[Route('/collection-references/collector-sites/{id}', name: 'collection_collector_sites', defaults: ['screen' => 'collector-sites'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/collection-references/collector-device-templates/{id}', name: 'collection_collector_device_templates', defaults: ['screen' => 'collector-device-templates'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/collection-references/collector-query-assignments/{id}', name: 'collection_collector_query_assignments', defaults: ['screen' => 'collector-query-assignments'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/collection-references/collector-data-templates/{id}', name: 'collection_collector_data_templates', defaults: ['screen' => 'collector-data-templates'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/collection-references/collector-graph-templates/{id}', name: 'collection_collector_graph_templates', defaults: ['screen' => 'collector-graph-templates'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/collection-references/collector-reindex-summary/{id}', name: 'collection_collector_reindex_summary', defaults: ['screen' => 'collector-reindex-summary'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/collection-references/query-reindex-summary/{id}', name: 'collection_query_reindex_summary', defaults: ['screen' => 'query-reindex-summary'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/collection-references/tree-automation-rules/{id}', name: 'collection_tree_automation_rules', defaults: ['screen' => 'tree-automation-rules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/collection-references/graph-template-automation-rules/{id}', name: 'collection_graph_template_automation_rules', defaults: ['screen' => 'graph-template-automation-rules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/collection-references/query-automation-rules/{id}', name: 'collection_query_automation_rules', defaults: ['screen' => 'query-automation-rules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(CollectionView $screen, string $id, Request $request, ConsoleAccess $console, CollectionDetailsAccess $access, ViewCollectionDetails $view, DetailsResponse $respond, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'management'), 401, DetailsResponse::HEADERS);
        }
        try {
            $access->authorize($screen);
            $result = $view($screen, $request->query->all(), $id);
        } catch (\Throwable $error) {
            return $respond->failure($error);
        }

        return $respond->page($request, 'administration/collection_details.html.twig', $result);
    }
}
