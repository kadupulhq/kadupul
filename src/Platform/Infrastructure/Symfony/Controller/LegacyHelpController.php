<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\SecurityActor;
use Kadupul\Platform\Application\Command\ReportPageError;
use Kadupul\Platform\Application\Query\LocateHelpPage;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * help.php lands here. layout.js asks it where a page's documentation opens
 * (page=) and reports failed requests (page= with error=); a plain visit goes
 * to the Help page. Signed-in accounts and established guest sessions only.
 */
final readonly class LegacyHelpController
{
    private const int PAGE_LIMIT = 16384;

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/help/legacy', name: 'platform_help_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, SecurityActor $security, LocateHelpPage $locate, ReportPageError $report, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $viewer = $security->current();
        if ($viewer === null) {
            return new Response($translator->trans('Access denied.', [], 'help'), 401, $headers);
        }
        if ($request->isMethod('POST')) {
            return new Response($translator->trans('Open Help to view the documentation.', [], 'help'), 405, $headers + ['Allow' => 'GET, HEAD']);
        }
        $query = $request->query->all();
        if (array_key_exists('error', $query)) {
            $page = $query['page'] ?? null;
            $status = self::status($query['error']);
            if (!is_string($page) || strlen($page) > self::PAGE_LIMIT || $status === null) {
                return new Response($translator->trans('Invalid help request.', [], 'help'), 400, $headers);
            }
            try {
                $report($viewer, $page, $status);
            } catch (\RuntimeException) {
                return new Response('', 502, $headers);
            }

            return new Response('', 200, $headers);
        }
        if (array_key_exists('page', $query)) {
            if (!is_string($query['page']) || strlen($query['page']) > self::PAGE_LIMIT) {
                return new Response($translator->trans('Invalid help request.', [], 'help'), 400, $headers);
            }
            $location = $locate($query['page']);
            // The same envelope layout.js reads from help.php.
            return new JsonResponse($location->location !== null
                ? ['status' => 'Success', 'location' => $location->location]
                : ['status' => 'Not Reachable', 'message' => $translator->trans('The document page \'%page%\' could not be reached locally.', ['%page%' => $location->page], 'help')], 200, $headers);
        }

        return new RedirectResponse($urls->generate('platform_help'), 302, $headers);
    }

    /** FILTER_VALIDATE_INT, as get_filter_request_var() applied it; an empty value was 0. */
    private static function status(mixed $value): ?int
    {
        if ($value === '') {
            return 0;
        }
        $status = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;

        return $status === false ? null : $status;
    }
}
