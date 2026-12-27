<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Platform\Infrastructure\Legacy\LegacyDatabaseFailureScope;
use Kadupul\Platform\Infrastructure\Legacy\LegacyKernelBootstrap;
use Kadupul\Platform\Infrastructure\Symfony\ConsoleTranslations;
use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\TerminableInterface;

/** Continue the guest-capable native request with its original session and plugin nonce. */
final class NativeGraphDisplay
{
    public static function forward(GraphDisplayPage|GraphViewRequest $page, string $baseUrl = '', bool $primaryCollector = false): void
    {
        $actorId = filter_var($_SESSION['sess_user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($actorId)) {
            http_response_code(403);
            return;
        }
        $browser = $page instanceof GraphViewRequest;
        $path = $browser ? '/graphing/browser' : '/graphing/display/' . $page->value;
        $request = LegacyPageForwarder::request(Request::createFromGlobals(), dirname(__DIR__, 4), $path);
        $request->attributes->set($page::class, $page);
        if ($browser && defined('CACTI_LOCALE') && is_string(CACTI_LOCALE)) {
            $request->attributes->set('_locale', ConsoleTranslations::normalize(CACTI_LOCALE, dirname(__DIR__, 4)) ?? 'en');
        }
        if (!$browser) {
            $request->attributes->set('graph_display_actor', $actorId);
            if ($page === GraphDisplayPage::Detail) {
                $request->attributes->set('graph_display_base_url', $baseUrl);
                $request->attributes->set('graph_display_primary_collector', $primaryCollector);
            }
        }
        $kernel = LegacyKernelBootstrap::create();
        $response = $browser
            ? LegacyDatabaseFailureScope::run(static fn() => $kernel->handle($request))
            : $kernel->handle($request);

        if (!$response instanceof Response) {
            throw new \LogicException('The graph page did not return a response.');
        }

        // Keep the cookies, CSP nonce and plugin headers already issued by the native bootstrap.
        // Only the response fields owned by this controller replace corresponding native fields.
        http_response_code($response->getStatusCode());
        foreach (['Content-Type', 'Content-Disposition', 'Content-Transfer-Encoding', 'Cache-Control', 'Pragma', 'Location', 'Allow'] as $name) {
            $value = $response->headers->get($name);
            if ($value !== null) {
                header($name . ': ' . $value);
            }
        }
        if (!$request->isMethod('HEAD')) {
            $response->sendContent();
        }
        if ($kernel instanceof TerminableInterface) {
            $kernel->terminate($request, $response);
        }
    }
}
