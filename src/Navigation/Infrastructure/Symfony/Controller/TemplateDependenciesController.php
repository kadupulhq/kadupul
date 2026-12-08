<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewTemplateDependencies;
use Kadupul\Navigation\Application\Port\TemplateDependencyAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\TemplateDependencyView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class TemplateDependenciesController
{
    #[Route('/template-dependencies/device-template-automation-selectors/{id}', name: 'template_dependency_device_template_automation_selectors', defaults: ['screen' => 'device-template-automation-selectors'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-dependencies/data-template-profile-settings/{id}', name: 'template_dependency_data_template_profile_settings', defaults: ['screen' => 'data-template-profile-settings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-dependencies/data-template-consolidation-functions/{id}', name: 'template_dependency_data_template_consolidation_functions', defaults: ['screen' => 'data-template-consolidation-functions'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-dependencies/data-template-retention/{id}', name: 'template_dependency_data_template_retention', defaults: ['screen' => 'data-template-retention'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-dependencies/data-template-output-mappings/{id}', name: 'template_dependency_data_template_output_mappings', defaults: ['screen' => 'data-template-output-mappings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-dependencies/graph-template-query-suggestions/{id}', name: 'template_dependency_graph_template_query_suggestions', defaults: ['screen' => 'graph-template-query-suggestions'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-dependencies/graph-template-data-suggestions/{id}', name: 'template_dependency_graph_template_data_suggestions', defaults: ['screen' => 'graph-template-data-suggestions'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-dependencies/data-template-query-suggestions/{id}', name: 'template_dependency_data_template_query_suggestions', defaults: ['screen' => 'data-template-query-suggestions'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-dependencies/device-template-print-formats/{id}', name: 'template_dependency_device_template_print_formats', defaults: ['screen' => 'device-template-print-formats'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/template-dependencies/device-template-source-definitions/{id}', name: 'template_dependency_device_template_source_definitions', defaults: ['screen' => 'device-template-source-definitions'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(TemplateDependencyView $screen, string $id, Request $request, ConsoleAccess $console, TemplateDependencyAccess $access, ViewTemplateDependencies $view, DetailsResponse $respond, TranslatorInterface $translator): Response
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

        return $respond->page($request, 'administration/template_dependencies.html.twig', $result);
    }
}
