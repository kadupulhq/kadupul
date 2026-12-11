<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Infrastructure\Symfony\Controller;

use Kadupul\Extensions\Application\Command\ManagePlugin;
use Kadupul\Extensions\Application\ReadModel\PluginActionResult;
use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginDirectory;
use Kadupul\Extensions\Application\Port\PluginManagementAccess;
use Kadupul\Extensions\Application\Query\PluginManagementAccessDenied;
use Kadupul\Extensions\Infrastructure\Symfony\PluginManagementGate;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Runs one plugin action from a POST carrying the list's CSRF token. A GET
 * only shows the uninstall confirmation; it never changes a plugin.
 */
final readonly class PluginActionController
{
    public const string TOKEN = 'extensions_plugin_action';

    #[Route('/plugins/uninstall', name: 'extensions_plugin_uninstall', defaults: ['action' => 'uninstall'], methods: ['GET', 'HEAD'])]
    #[Route('/plugins/{action}', name: 'extensions_plugin_action', requirements: ['action' => 'install|uninstall|enable|disable|moveup|movedown|remote_enable|remote_disable'], methods: ['POST'])]
    public function __invoke(string $action, Request $request, ConsoleAccess $console, PluginManagementAccess $access, PluginManagementGate $gate, TranslatorInterface $translator, ManagePlugin $manage, CsrfTokenManagerInterface $csrf, UrlGeneratorInterface $urls, Environment $twig): Response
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
        $operation = PluginAction::from($action);
        $source = $request->isMethod('POST') ? $request->request->all() : $request->query->all();
        try {
            $directory = PluginDirectory::fromInput($source['plugin'] ?? null);
        } catch (\InvalidArgumentException) {
            return $gate->message('Invalid selection.', 400);
        }
        if (!$request->isMethod('POST')) {
            return new Response($request->isMethod('HEAD') ? '' : $twig->render('extensions/plugin_uninstall.html.twig', [
                'plugin' => $directory->value,
                'token' => self::TOKEN,
            ]), 200, PluginManagementGate::HEADERS);
        }
        $token = $source['_token'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken(self::TOKEN, $token))) {
            return $gate->message('Access denied.', 403);
        }
        try {
            $result = $manage($actor, $operation, $directory);
        } catch (\RuntimeException $error) {
            // After the worker started, the plugin's own code may have run; only
            // the list can show what changed.
            return $gate->workerFailure($error, true);
        }
        if ($result->outcome === PluginActionResult::DONE && $result->messages === []) {
            return new RedirectResponse($urls->generate('extensions_plugins', $result->showInstalled ? ['state' => '5'] : []), 303, PluginManagementGate::HEADERS);
        }
        $status = match ($result->outcome) {
            PluginActionResult::REFUSED, PluginActionResult::FAILED => 422,
            PluginActionResult::NOT_COLLECTOR => 409,
            PluginActionResult::UNKNOWN => 404,
            PluginActionResult::INTEGRATED => 409,
            default => 200,
        };

        return new Response($twig->render('extensions/plugin_result.html.twig', [
            'plugin' => $directory->value,
            'result' => $result,
            'list' => $result->showInstalled ? ['state' => '5'] : [],
        ]), $status, PluginManagementGate::HEADERS);
    }
}
