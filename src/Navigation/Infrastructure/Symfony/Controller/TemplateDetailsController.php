<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewTemplateDetails;
use Kadupul\Navigation\Application\Port\TemplateDetailsAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\TemplateView;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class TemplateDetailsController
{
    #[Route('/template-details/data-settings/{id}', name: 'template_view_data_settings', defaults: ['screen' => 'data-settings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-details/data-input-fields/{id}', name: 'template_view_data_input_fields', defaults: ['screen' => 'data-input-fields'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-details/data-graph-templates/{id}', name: 'template_view_data_graph_templates', defaults: ['screen' => 'data-graph-templates'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-details/data-query-mappings/{id}', name: 'template_view_data_query_mappings', defaults: ['screen' => 'data-query-mappings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-details/graph-settings/{id}', name: 'template_view_graph_settings', defaults: ['screen' => 'graph-settings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-details/graph-data-sources/{id}', name: 'template_view_graph_data_sources', defaults: ['screen' => 'graph-data-sources'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-details/graph-query-mappings/{id}', name: 'template_view_graph_query_mappings', defaults: ['screen' => 'graph-query-mappings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-details/graph-aggregate-templates/{id}', name: 'template_view_graph_aggregate_templates', defaults: ['screen' => 'graph-aggregate-templates'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-details/aggregate-settings/{id}', name: 'template_view_aggregate_settings', defaults: ['screen' => 'aggregate-settings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-details/aggregate-graph-settings/{id}', name: 'template_view_aggregate_graph_settings', defaults: ['screen' => 'aggregate-graph-settings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(TemplateView $screen, string $id, Request $request, ConsoleAccess $console, TemplateDetailsAccess $access, ViewTemplateDetails $view, Environment $twig, TranslatorInterface $translator): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'management'), 401, $headers);
        }
        try {
            $access->authorize($screen);
            $result = $view($screen, $request->query->all(), $id);
        } catch (AdministrationListDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'management'), $error->unauthenticated ? 401 : 403, $headers);
        } catch (CatalogParentNotFound) {
            return new Response($translator->trans('Parent record not found.', [], 'management'), 404, $headers);
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans('Invalid list filters.', [], 'management'), 400, $headers);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load this list. Reload before retrying.', [], 'management'), 502, $headers);
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/template_details.html.twig', $result), 200, $headers);
    }
}
