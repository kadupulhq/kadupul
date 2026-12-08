<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewReportPluginDetails;
use Kadupul\Navigation\Application\Port\ReportPluginDetailsAccess;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\Navigation\Contract\ReportPluginView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class PersonalReportDetailsController
{
    #[Route('/report-plugin/my-report-settings/{id}', name: 'report_plugin_my_report_settings', defaults: ['screen' => 'my-report-settings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/my-report-schedules/{id}', name: 'report_plugin_my_report_schedules', defaults: ['screen' => 'my-report-schedules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/my-report-items/{id}', name: 'report_plugin_my_report_items', defaults: ['screen' => 'my-report-items'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(ReportPluginView $screen, string $id, Request $request, AuthenticatedAccess $identity, ReportPluginDetailsAccess $access, ViewReportPluginDetails $view, DetailsResponse $respond, TranslatorInterface $translator): Response
    {
        $actor = $identity->authenticatedActor();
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
