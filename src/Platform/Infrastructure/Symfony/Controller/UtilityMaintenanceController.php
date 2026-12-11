<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Application\Command\RunUtilityMaintenance;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Contract\InstallationUpgradeRequired;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;
use Kadupul\Platform\Infrastructure\Symfony\Form\UtilityMaintenanceType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One System Utilities maintenance action. utilities.php ran each on its
 * menu's POST without a confirmation step; so does this. Only a POST carrying
 * the menu form's token reaches the worker.
 */
final readonly class UtilityMaintenanceController
{
    #[Route('/utilities/maintenance/{operation}', name: 'platform_utility_maintenance', requirements: ['operation' => 'poller-cache|resource-cache|data-source-statistics|snmp-agent-cache|user-log|snmp-notifications'], methods: ['POST'])]
    public function __invoke(Request $request, string $operation, ConsoleAccess $console, RrdCheckAccess $access, RunUtilityMaintenance $maintain, FormFactoryInterface $forms, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'diagnostics'), 401, $headers);
        }
        try {
            // Authorization comes before the form is read.
            $actor = $access->authorize();
            $selected = UtilityOperation::from($operation);
            $form = $forms->create(UtilityMaintenanceType::class, null, ['action' => $urls->generate('platform_utility_maintenance', ['operation' => $selected->value])]);
            $form->handleRequest($request);
            if (!$form->isSubmitted() || !$form->isValid()) {
                // A missing, stale or cross-site token, or any extra field: nothing runs.
                return new Response($translator->trans('This System Utilities form has expired. Open System Utilities and submit it again.', [], 'diagnostics'), 422, $headers);
            }
            $maintain($selected);
        } catch (RrdCheckAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'diagnostics'), $error->unauthenticated ? 401 : 403, $headers);
        } catch (InstallationUpgradeRequired $upgrade) {
            // The worker found an outstanding upgrade; open the installer as the legacy page did.
            return new RedirectResponse($upgrade->location(), 302, $headers);
        } catch (\Throwable) {
            return new Response($translator->trans('The maintenance outcome is uncertain. Check System Utilities before retrying.', [], 'diagnostics'), 502, $headers);
        }

        // Where utilities.php went after each action.
        $route = match ($selected) {
            UtilityOperation::PollerCache => 'platform_diagnostics_poller_cache',
            UtilityOperation::ResourceCache, UtilityOperation::DataSourceStatistics => 'platform_utilities',
            UtilityOperation::SnmpAgentCache => 'admin_snmp_objects',
            UtilityOperation::UserLog => 'admin_login_history',
            UtilityOperation::SnmpNotifications => 'admin_snmp_notifications',
        };

        return new RedirectResponse($urls->generate($route), 303, $headers);
    }
}
