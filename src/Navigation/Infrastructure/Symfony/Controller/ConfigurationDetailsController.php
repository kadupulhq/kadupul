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
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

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
    public function __invoke(ConfigurationView $screen, string $id, Request $request, ConsoleAccess $console, ConfigurationDetailsAccess $access, ViewConfigurationDetails $view, Environment $twig, TranslatorInterface $translator): Response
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
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('administration/configuration_details.html.twig', $result), 200, $headers);
    }
}
