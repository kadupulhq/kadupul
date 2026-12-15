<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\AccessAttribute;
use Kadupul\IdentityAccess\Contract\SecurityActor;
use Kadupul\Platform\Application\Command\PurgeLog;
use Kadupul\Platform\Infrastructure\Symfony\LogPage;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** Confirms, then purges one log or archive. Log Administration only; only a POST carrying the form's token changes a file. */
final readonly class LogPurgeController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/logs/purge', name: 'platform_log_purge', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, SecurityActor $security, AuthorizationCheckerInterface $authorization, LogPage $page, PurgeLog $purge, CsrfTokenManagerInterface $csrf, UrlGeneratorInterface $urls, Environment $twig, TranslatorInterface $translator): Response
    {
        $viewer = $security->current();
        if ($viewer === null) {
            return $page->refuse(401);
        }
        if (!$authorization->isGranted(AccessAttribute::LOG_ADMINISTRATION)) {
            return $page->refuse(403);
        }
        $source = $request->isMethod('POST') ? $request->request->all() : $request->query->all();
        $filename = $source['filename'] ?? null;
        if (!is_string($filename) || $filename === '' || strlen($filename) > 255 || $filename !== basename($filename) || preg_match('/[\x00-\x1f\x7f]/', $filename) === 1) {
            return new Response($translator->trans('Invalid log filters.', [], 'logs'), 400, self::HEADERS);
        }
        if (!$request->isMethod('POST')) {
            return new Response($twig->render('platform/log_purge.html.twig', ['filename' => $filename]), 200, self::HEADERS);
        }
        $token = $source['_token'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('platform_log_purge', $token))) {
            return new Response($translator->trans('This purge form has expired. Open the log and purge it again.', [], 'logs'), 403, self::HEADERS);
        }
        try {
            $outcome = $purge($viewer, $filename);
        } catch (\RuntimeException) {
            return new Response($translator->trans('The log request could not be completed. Reload the log before retrying.', [], 'logs'), 502, self::HEADERS);
        }

        // After a purge the viewer returns to the current log, as clog.php did.
        return new RedirectResponse($urls->generate('platform_logs', ['purged' => $outcome]), 303, self::HEADERS);
    }
}
