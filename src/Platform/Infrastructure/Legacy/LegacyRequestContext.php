<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Symfony\Component\HttpFoundation\Request;

/**
 * Reads the server values used by legacy page and browser URL helpers.
 */
final readonly class LegacyRequestContext
{
    public function currentPage(Request $request, bool $basename = true): string|false
    {
        $scriptName = $request->server->get('SCRIPT_NAME');

        if (is_string($scriptName) && $scriptName !== '') {
            return $basename ? basename($scriptName) : $scriptName;
        }

        $scriptFilename = $request->server->get('SCRIPT_FILENAME');

        if (is_string($scriptFilename) && $scriptFilename !== '') {
            return $basename ? basename($scriptFilename) : $scriptFilename;
        }

        return false;
    }

    public function browserQueryString(Request $request): string
    {
        // The legacy wrapper owns fallback selection and missing-page logging.
        $uri = $request->server->get('REQUEST_URI', '');

        return is_scalar($uri) ? (string) $uri : '';
    }
}
