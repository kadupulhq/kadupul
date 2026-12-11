<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewConfigurationDetails;
use Kadupul\Navigation\Application\Port\ConfigurationDetailsAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\ConfigurationView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ConfigurationDetailsController
{
    #[Route('/configuration/device-templates/{id}', name: 'configuration_device_templates', defaults: ['screen' => 'device-templates'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/configuration/data-queries/{id}', name: 'configuration_data_queries', defaults: ['screen' => 'data-queries'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/configuration/graph-rules/{id}', name: 'configuration_graph_rules', defaults: ['screen' => 'graph-rules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/configuration/tree-rules/{id}', name: 'configuration_tree_rules', defaults: ['screen' => 'tree-rules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/configuration/discovery-settings/{id}', name: 'configuration_discovery_settings', defaults: ['screen' => 'discovery-settings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/configuration/discovery-schedules/{id}', name: 'configuration_discovery_schedules', defaults: ['screen' => 'discovery-schedules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/configuration/collectors/{id}', name: 'configuration_collectors', defaults: ['screen' => 'collectors'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/configuration/graph-trees/{id}', name: 'configuration_graph_trees', defaults: ['screen' => 'graph-trees'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/configuration/authentication-domains/{id}', name: 'configuration_authentication_domains', defaults: ['screen' => 'authentication-domains'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/configuration/notification-receivers/{id}', name: 'configuration_notification_receivers', defaults: ['screen' => 'notification-receivers'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(ConfigurationView $screen, string $id, Request $request, ConsoleAccess $console, ConfigurationDetailsAccess $access, ViewConfigurationDetails $view, DetailsResponse $respond, TranslatorInterface $translator): Response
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

        return $respond->page($request, 'administration/configuration_details.html.twig', $result);
    }
}
