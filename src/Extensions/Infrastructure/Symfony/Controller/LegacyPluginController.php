<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Infrastructure\Symfony\Controller;

use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginDirectory;
use Kadupul\Extensions\Domain\Management\PluginListFilters;
use Kadupul\Extensions\Application\Port\PluginManagementAccess;
use Kadupul\Extensions\Application\Query\PluginManagementAccessDenied;
use Kadupul\Extensions\Infrastructure\Symfony\PluginManagementGate;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * plugins.php lands here. Old list links navigate to the Symfony list and an
 * old uninstall link opens its confirmation; nothing here changes a plugin.
 */
final readonly class LegacyPluginController
{
    #[Route('/plugins/legacy', name: 'extensions_plugins_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, PluginManagementAccess $access, PluginManagementGate $gate, TranslatorInterface $translator, UrlGeneratorInterface $urls): Response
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
        if ($request->isMethod('POST')) {
            // Only the legacy page posted here, with its own CSRF token.
            return $gate->message('This legacy form has expired. Open Plugin Management and submit a new form.', 409);
        }
        $query = $request->query->all();
        $mode = $query['mode'] ?? '';
        if (!is_string($mode)) {
            return $gate->message('Invalid list filters.', 400);
        }
        unset($query['mode'], $query['id']);
        $action = PluginAction::tryFrom($mode);
        if ($action === PluginAction::Uninstall) {
            try {
                $directory = PluginDirectory::fromInput($request->query->all()['id'] ?? null);
            } catch (\InvalidArgumentException) {
                return $gate->message('Invalid selection.', 400);
            }

            return new RedirectResponse($urls->generate('extensions_plugin_uninstall', ['plugin' => $directory->value]), 302, PluginManagementGate::HEADERS);
        }
        if ($action !== null || in_array($mode, ['installold', 'uninstallold'], true)) {
            // plugins.php answered 405 to a plugin change that was not a POST.
            return new Response('', 405, PluginManagementGate::HEADERS + ['Allow' => 'POST']);
        }
        // Any other mode, including check, only showed the list, and
        // plugins.php ignored parameters it did not read, such as ?plugin=.
        $query = array_intersect_key($query, array_flip([...PluginListFilters::KEYS, 'clear', 'header']));
        try {
            $filters = PluginListFilters::fromQuery($query);
        } catch (\InvalidArgumentException) {
            return $gate->message('Invalid list filters.', 400);
        }

        return new RedirectResponse($urls->generate('extensions_plugins', $filters->values + ($filters->clear ? ['clear' => '1'] : [])), 302, PluginManagementGate::HEADERS);
    }
}
