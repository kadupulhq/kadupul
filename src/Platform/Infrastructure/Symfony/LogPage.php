<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony;

use Kadupul\IdentityAccess\Contract\AccessAttribute;
use Kadupul\IdentityAccess\Contract\SecurityActor;
use Kadupul\Platform\Application\Command\PurgeLog;
use Kadupul\Platform\Application\Query\ViewLog;
use Kadupul\Platform\Domain\Log\LogFilters;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The log viewer page both log routes render. Log Administration sees every
 * line; Log Viewing, on the user route only, sees lines after the
 * administrator's exclusion filter. Guest sessions are served when the guest
 * account holds either realm.
 */
final readonly class LogPage
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private SecurityActor $security,
        private AuthorizationCheckerInterface $authorization,
        private ViewLog $view,
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {}

    public function render(Request $request, string $route, bool $viewing): Response
    {
        $viewer = $this->security->current();
        if ($viewer === null) {
            return $this->refuse(401);
        }
        $administrator = $this->authorization->isGranted(AccessAttribute::LOG_ADMINISTRATION);
        if (!$administrator && (!$viewing || !$this->authorization->isGranted(AccessAttribute::LOG_VIEWING))) {
            return $this->refuse(403);
        }
        $query = $request->query->all();
        $purged = $query['purged'] ?? null;
        unset($query['purged']);
        if ($purged !== null && (!is_string($purged) || !in_array($purged, PurgeLog::OUTCOMES, true))) {
            return new Response($this->translator->trans('Invalid log filters.', [], 'logs'), 400, self::HEADERS);
        }
        try {
            $filters = LogFilters::fromQuery($query);
        } catch (\InvalidArgumentException) {
            return new Response($this->translator->trans('Invalid log filters.', [], 'logs'), 400, self::HEADERS);
        }
        try {
            $log = ($this->view)($viewer, $administrator, $filters);
        } catch (\RuntimeException) {
            return new Response($this->translator->trans('The log request could not be completed. Reload the log before retrying.', [], 'logs'), 502, self::HEADERS);
        }

        return new Response($this->twig->render('platform/logs.html.twig', [
            'log' => $log,
            'route' => $route,
            'administrator' => $administrator,
            'purged' => $purged,
            'pattern' => $filters->values['rfilter'] ?? '',
        ]), 200, self::HEADERS);
    }

    public function refuse(int $status): Response
    {
        return new Response($this->translator->trans('Access denied.', [], 'logs'), $status, self::HEADERS);
    }
}
