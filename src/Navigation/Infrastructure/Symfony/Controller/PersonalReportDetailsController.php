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
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class PersonalReportDetailsController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    #[Route('/report-plugin/my-report-settings/{id}', name: 'report_plugin_my_report_settings', defaults: ['screen' => 'my-report-settings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/my-report-schedules/{id}', name: 'report_plugin_my_report_schedules', defaults: ['screen' => 'my-report-schedules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/report-plugin/my-report-items/{id}', name: 'report_plugin_my_report_items', defaults: ['screen' => 'my-report-items'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(ReportPluginView $screen, string $id, Request $request, AuthenticatedAccess $identity, ReportPluginDetailsAccess $access, ViewReportPluginDetails $view, Environment $twig, TranslatorInterface $translator): Response
    {
        $actor = $identity->authenticatedActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'management'), 401, self::HEADERS);
        }
        try {
            $access->authorize($screen);
            $result = $view($screen, $request->query->all(), $id);
        } catch (AdministrationListDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'management'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (CatalogParentNotFound) {
            return new Response($translator->trans('Parent record not found.', [], 'management'), 404, self::HEADERS);
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans('Invalid list filters.', [], 'management'), 400, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load this list. Reload before retrying.', [], 'management'), 502, self::HEADERS);
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('administration/report_plugin_details.html.twig', $result), 200, self::HEADERS);
    }
}
