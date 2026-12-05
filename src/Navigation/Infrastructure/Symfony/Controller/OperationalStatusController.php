<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewOperationalStatus;
use Kadupul\Navigation\Application\Port\OperationalStatusAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\OperationalView;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class OperationalStatusController
{
    #[Route('/operations/network-notifications/{id}', name: 'operational_network_notifications', defaults: ['screen' => 'network-notifications'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/operations/network-last-run/{id}', name: 'operational_network_last_run', defaults: ['screen' => 'network-last-run'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/operations/network-scan-queue/{id}', name: 'operational_network_scan_queue', defaults: ['screen' => 'network-scan-queue'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/operations/network-processes/{id}', name: 'operational_network_processes', defaults: ['screen' => 'network-processes'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/operations/collector-timings/{id}', name: 'operational_collector_timings', defaults: ['screen' => 'collector-timings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/operations/collector-networks/{id}', name: 'operational_collector_networks', defaults: ['screen' => 'collector-networks'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/operations/collector-discovery-processes/{id}', name: 'operational_collector_discovery_processes', defaults: ['screen' => 'collector-discovery-processes'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/operations/collector-command-summary/{id}', name: 'operational_collector_command_summary', defaults: ['screen' => 'collector-command-summary'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/operations/collector-polling-statistics/{id}', name: 'operational_collector_polling_statistics', defaults: ['screen' => 'collector-polling-statistics'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/operations/collector-synchronization/{id}', name: 'operational_collector_synchronization', defaults: ['screen' => 'collector-synchronization'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(OperationalView $screen, string $id, Request $request, ConsoleAccess $console, OperationalStatusAccess $access, ViewOperationalStatus $view, Environment $twig, TranslatorInterface $translator): Response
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
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('administration/operational_status.html.twig', $result), 200, $headers);
    }
}
