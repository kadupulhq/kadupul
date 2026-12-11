<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewGraphPresentation;
use Kadupul\Navigation\Application\Port\GraphPresentationAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\GraphPresentationView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class GraphPresentationController
{
    #[Route('/graph-presentation/graph-scaling/{id}', name: 'presentation_graph_scaling', defaults: ['screen' => 'graph-scaling'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/graph-presentation/graph-grid/{id}', name: 'presentation_graph_grid', defaults: ['screen' => 'graph-grid'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/graph-presentation/graph-axes/{id}', name: 'presentation_graph_axes', defaults: ['screen' => 'graph-axes'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/graph-presentation/graph-legend/{id}', name: 'presentation_graph_legend', defaults: ['screen' => 'graph-legend'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/graph-presentation/graph-units/{id}', name: 'presentation_graph_units', defaults: ['screen' => 'graph-units'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/graph-presentation/aggregate-scaling/{id}', name: 'presentation_aggregate_scaling', defaults: ['screen' => 'aggregate-scaling'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/graph-presentation/aggregate-grid/{id}', name: 'presentation_aggregate_grid', defaults: ['screen' => 'aggregate-grid'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/graph-presentation/aggregate-axes/{id}', name: 'presentation_aggregate_axes', defaults: ['screen' => 'aggregate-axes'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/graph-presentation/aggregate-legend/{id}', name: 'presentation_aggregate_legend', defaults: ['screen' => 'aggregate-legend'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/graph-presentation/aggregate-units/{id}', name: 'presentation_aggregate_units', defaults: ['screen' => 'aggregate-units'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(GraphPresentationView $screen, string $id, Request $request, ConsoleAccess $console, GraphPresentationAccess $access, ViewGraphPresentation $view, DetailsResponse $respond, TranslatorInterface $translator): Response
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

        return $respond->page($request, 'administration/graph_presentation.html.twig', $result);
    }
}
