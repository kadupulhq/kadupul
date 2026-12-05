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
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class ReportPluginDetailsController
{
    #[Route('/report-plugin/report-settings/{id}', name: 'report_plugin_report_settings', defaults: ['screen' => 'report-settings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/report-schedules/{id}', name: 'report_plugin_report_schedules', defaults: ['screen' => 'report-schedules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/report-items/{id}', name: 'report_plugin_report_items', defaults: ['screen' => 'report-items'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/plugin-details/{id}', name: 'report_plugin_plugin_details', defaults: ['screen' => 'plugin-details'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/plugin-hooks/{id}', name: 'report_plugin_plugin_hooks', defaults: ['screen' => 'plugin-hooks'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/plugin-realms/{id}', name: 'report_plugin_plugin_realms', defaults: ['screen' => 'plugin-realms'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/plugin-database-changes/{id}', name: 'report_plugin_plugin_database_changes', defaults: ['screen' => 'plugin-database-changes'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(ReportPluginView $screen, string $id, Request $request, ConsoleAccess $console, ReportPluginDetailsAccess $access, ViewReportPluginDetails $view, Environment $twig, TranslatorInterface $translator): Response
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
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('administration/report_plugin_details.html.twig', $result), 200, $headers);
    }
}
