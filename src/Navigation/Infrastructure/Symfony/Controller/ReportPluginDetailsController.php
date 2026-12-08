<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewReportPluginDetails;
use Kadupul\Navigation\Application\Port\ReportPluginDetailsAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\ReportPluginView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ReportPluginDetailsController
{
    #[Route('/report-plugin/report-settings/{id}', name: 'report_plugin_report_settings', defaults: ['screen' => 'report-settings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/report-schedules/{id}', name: 'report_plugin_report_schedules', defaults: ['screen' => 'report-schedules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/report-items/{id}', name: 'report_plugin_report_items', defaults: ['screen' => 'report-items'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/plugin-details/{id}', name: 'report_plugin_plugin_details', defaults: ['screen' => 'plugin-details'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/plugin-hooks/{id}', name: 'report_plugin_plugin_hooks', defaults: ['screen' => 'plugin-hooks'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/plugin-realms/{id}', name: 'report_plugin_plugin_realms', defaults: ['screen' => 'plugin-realms'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/plugin-database-changes/{id}', name: 'report_plugin_plugin_database_changes', defaults: ['screen' => 'plugin-database-changes'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(ReportPluginView $screen, string $id, Request $request, ConsoleAccess $console, ReportPluginDetailsAccess $access, ViewReportPluginDetails $view, DetailsResponse $respond, TranslatorInterface $translator): Response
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

        return $respond->page($request, 'administration/report_plugin_details.html.twig', $result);
    }
}
