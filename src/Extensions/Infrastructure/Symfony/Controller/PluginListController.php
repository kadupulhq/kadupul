<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Infrastructure\Symfony\Controller;

use Kadupul\Extensions\Application\Query\ViewPluginList;
use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginListFilters;
use Kadupul\Extensions\Application\Port\PluginManagementAccess;
use Kadupul\Extensions\Application\Query\PluginManagementAccessDenied;
use Kadupul\Extensions\Infrastructure\Symfony\PluginManagementGate;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** The Plugin Management list. Reading it changes no plugin; every action is a POST from its row. */
final readonly class PluginListController
{
    #[Route('/plugins', name: 'extensions_plugins', methods: ['GET', 'HEAD'])]
    public function __invoke(Request $request, ConsoleAccess $console, PluginManagementAccess $access, PluginManagementGate $gate, TranslatorInterface $translator, ViewPluginList $view, Environment $twig): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'plugins'), 401, PluginManagementGate::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (PluginManagementAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'plugins'), $error->unauthenticated ? 401 : 403, PluginManagementGate::HEADERS);
        }
        try {
            $filters = PluginListFilters::fromQuery($request->query->all());
        } catch (\InvalidArgumentException) {
            return $gate->message('Invalid list filters.', 400);
        }
        // The list worker stores filters and cleans old plugin records, as
        // plugins.php did on every view; a HEAD request starts no worker.
        if ($request->isMethod('HEAD')) {
            return new Response('', 200, PluginManagementGate::HEADERS);
        }
        try {
            $page = $view($actor, $filters);
        } catch (\RuntimeException $error) {
            return $gate->workerFailure($error, false);
        }

        return new Response($twig->render('extensions/plugins.html.twig', [
            'page' => $page,
            'uninstall' => PluginAction::Uninstall,
        ]), 200, PluginManagementGate::HEADERS);
    }
}
