<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\Platform\Infrastructure\Symfony\LogPage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** clog.php's log viewer: Log Administration (realm 18) only. */
final readonly class LogController
{
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/logs', name: 'platform_logs', methods: ['GET', 'HEAD'])]
    public function __invoke(Request $request, LogPage $page): Response
    {
        return $page->render($request, 'platform_logs', false);
    }
}
