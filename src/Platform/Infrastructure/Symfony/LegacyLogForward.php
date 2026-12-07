<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony;

use Kadupul\IdentityAccess\Contract\AccessAttribute;
use Kadupul\IdentityAccess\Contract\SecurityActor;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Where clog.php and clog_user.php land. Old links navigate to the log
 * viewer; the purge prompt opens its confirmation, and nothing here changes
 * a file. A refused viewer gets clog.php's answers: the hidden AJAX marker
 * when the request named header, the remote-collector logout prompt on a
 * remote collector, or the permission-denied page.
 */
final readonly class LegacyLogForward
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const array FILTERS = ['page', 'tail_lines', 'message_type', 'filename', 'refresh', 'reverse', 'matches', 'rfilter', 'clear'];

    public function __construct(
        private SecurityActor $security,
        private AuthorizationCheckerInterface $authorization,
        private LegacyConfiguration $configuration,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {}

    public function forward(Request $request, string $route, bool $viewing): Response
    {
        if ($this->security->current() === null) {
            return new Response($this->translator->trans('Access denied.', [], 'logs'), 401, self::HEADERS);
        }
        $administrator = $this->authorization->isGranted(AccessAttribute::LOG_ADMINISTRATION);
        if (!$administrator && (!$viewing || !$this->authorization->isGranted(AccessAttribute::LOG_VIEWING))) {
            return $this->refuse($request);
        }
        $query = $request->query->all();
        if ($request->isMethod('POST')) {
            // clog.php's purge prompt posted purge_continue; that form has expired.
            return $request->request->has('purge_continue') || array_key_exists('purge_continue', $query)
                ? new Response($this->translator->trans('This purge form has expired. Open the log and purge it again.', [], 'logs'), 409, self::HEADERS)
                : new Response($this->translator->trans('Open the log viewer and use its current forms.', [], 'logs'), 405, self::HEADERS + ['Allow' => 'GET, HEAD']);
        }
        if (array_key_exists('purge_continue', $query)) {
            return new Response($this->translator->trans('Open the log viewer and use its current forms.', [], 'logs'), 405, self::HEADERS + ['Allow' => 'GET, HEAD']);
        }
        $parameters = [];
        foreach (self::FILTERS as $key) {
            if (isset($query[$key]) && is_string($query[$key])) {
                $parameters[$key] = $query[$key];
            }
        }
        if (isset($parameters['rfilter'])) {
            $parameters['rfilter'] = self::decode($parameters['rfilter']);
        }
        if (array_key_exists('purge', $query) && $administrator) {
            $file = $parameters['filename'] ?? null;
            if (is_string($file) && $file !== '') {
                return new RedirectResponse($this->urls->generate('platform_log_purge', ['filename' => basename($file)]), 302, self::HEADERS);
            }
        }

        return new RedirectResponse($this->urls->generate($route, $parameters), 302, self::HEADERS);
    }

    private function refuse(Request $request): Response
    {
        $remote = ($this->configuration->values()['collector_id'] ?? 1) > 1;
        if ($request->query->has('header') || $request->request->has('header')) {
            // layout.js reads these markers from AJAX replies.
            return new Response('<div style="display:none">' . ($remote ? 'cactiRemoteState' : 'cactiPermissionDenied') . '</div>', 200, self::HEADERS);
        }
        $path = $this->configuration->values()['url_path'] ?? '/';
        $base = rtrim(is_string($path) ? $path : '/', '/');

        // clog.php ended a remote collector session on a same-site request.
        // Ending it is a state change, so a GET only reaches logout.php's
        // CSRF-bound prompt.
        return new RedirectResponse($base . ($remote ? '/logout.php?action=remote' : '/permission_denied.php'), 302, self::HEADERS);
    }

    /** layout.js sent rfilter base64 encoded; validate_store_request_vars() decoded any strict base64 value. */
    private static function decode(string $value): string
    {
        if (preg_match('/^[a-zA-Z0-9\/\r\n+]*={0,2}$/', $value) !== 1) {
            return $value;
        }
        $decoded = base64_decode($value, true);

        return $decoded !== false && base64_encode($decoded) === $value ? mb_convert_encoding($decoded, 'UTF-8') : $value;
    }
}
