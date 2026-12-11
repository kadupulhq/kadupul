<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Application\Query\ViewUtilities;
use Kadupul\Platform\Contract\InstallationUpgradeRequired;
use Kadupul\Platform\Infrastructure\Symfony\UtilityPageResponder;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The System Utilities menu utilities.php printed, with its plugin entries. Nothing here changes data. */
final readonly class UtilitiesController
{
    #[Route('/utilities', name: 'platform_utilities', methods: ['GET', 'HEAD'])]
    public function __invoke(Request $request, ConsoleAccess $console, RrdCheckAccess $access, ViewUtilities $utilities, UtilityPageResponder $responder, TranslatorInterface $translator): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'diagnostics'), 401, $headers);
        }
        try {
            $actor = $access->authorize();
            // The query is not read: the menu takes no input.
            $page = $utilities->page();
        } catch (RrdCheckAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'diagnostics'), $error->unauthenticated ? 401 : 403, $headers);
        } catch (InstallationUpgradeRequired $upgrade) {
            // The worker found an outstanding upgrade; open the installer as the legacy page did.
            return new RedirectResponse($upgrade->location(), 302, $headers);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load diagnostics. Reload before retrying.', [], 'diagnostics'), 502, $headers);
        }

        return $responder->respond($page, $request->isMethod('HEAD'));
    }
}
