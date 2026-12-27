<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Contract\NativePageRequest;
use Kadupul\Platform\Infrastructure\Symfony\ConsoleTranslations;
use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\TerminableInterface;

final class NativePageForwarder
{
    public static function forward(?NativePageRequest $page): void
    {
        if ($page === null) {
            http_response_code(403);
            return;
        }

        $root = dirname(__DIR__, 4);
        $request = LegacyPageForwarder::request(Request::createFromGlobals(), $root, $page->path);
        $request->attributes->add($page->attributes);
        if ($page->locale !== null) {
            $request->attributes->set('_locale', ConsoleTranslations::normalize($page->locale, $root) ?? 'en');
        }
        $kernel = LegacyKernelBootstrap::create();
        $response = $page->throwOnDatabaseError
            ? LegacyDatabaseFailureScope::run(static fn() => $kernel->handle($request))
            : $kernel->handle($request);

        if (!$response instanceof Response) {
            throw new \LogicException('The native page did not return a response.');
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
