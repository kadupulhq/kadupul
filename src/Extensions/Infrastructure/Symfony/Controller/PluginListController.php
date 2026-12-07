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
use Kadupul\Extensions\Infrastructure\Symfony\PluginManagementGate;
use Kadupul\IdentityAccess\Contract\Actor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/** The Plugin Management list. Reading it changes no plugin; every action is a POST from its row. */
final readonly class PluginListController
{
    #[Route('/plugins', name: 'extensions_plugins', methods: ['GET', 'HEAD'])]
    public function __invoke(Request $request, PluginManagementGate $gate, ViewPluginList $view, Environment $twig): Response
    {
        $actor = $gate->admit();
        if (!$actor instanceof Actor) {
            return $actor;
        }
        try {
            $filters = PluginListFilters::fromQuery($request->query->all());
        } catch (\InvalidArgumentException) {
            return $gate->message('Invalid list filters.', 400);
        }
        try {
            $page = $view($actor, $filters);
        } catch (\RuntimeException) {
            return $gate->message('Unable to load this list. Reload before retrying.', 502);
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('extensions/plugins.html.twig', [
            'page' => $page,
            'uninstall' => PluginAction::Uninstall,
        ]), 200, PluginManagementGate::HEADERS);
    }
}
