<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\Platform\Infrastructure\Symfony\LegacyLogForward;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** clog_user.php lands here; nothing here changes a file. */
final readonly class LegacyUserLogController
{
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/logs/user/legacy', name: 'platform_logs_user_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, LegacyLogForward $forward): Response
    {
        return $forward->forward($request, 'platform_logs_user', true);
    }
}
