<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/**
 * Runs clog_purge_logfile() in the isolated, authenticated browser worker and
 * returns the message it raised instead of leaving it for the next page.
 */
final class LogPurgeRuntime
{
    private const array OUTCOMES = ['clog_remove', 'clog_purged', 'clog_permissions', 'clog_missing'];

    /** @return array{outcome: string} */
    public function purge(string $filename): array
    {
        if (!\is_realm_allowed(18)) {
            throw new \RuntimeException('Log administration was revoked.');
        }
        require_once __DIR__ . '/../../../../lib/clog_webapi.php';
        // clog_purge_logfile() answers an invalid name with a redirect and exit;
        // check it first so the worker always returns its outcome.
        $candidate = $filename;
        if (!\clog_validate_filename($candidate, $path, $name)) {
            return ['outcome' => 'clog_invalid'];
        }
        // Set aside messages another page left, so only this purge's is read.
        $existingMessages = is_array($_SESSION['sess_messages'] ?? null) ? $_SESSION['sess_messages'] : [];
        $before = array_intersect_key($existingMessages, array_flip(self::OUTCOMES));
        foreach (self::OUTCOMES as $key) {
            unset($existingMessages[$key]);
        }
        $_SESSION['sess_messages'] = $existingMessages;
        \set_request_var('filename', $filename);
        \clog_purge_logfile();
        $afterMessages = is_array($_SESSION['sess_messages'] ?? null) ? $_SESSION['sess_messages'] : [];
        $raised = array_values(array_filter(self::OUTCOMES, static fn(string $key): bool => isset($afterMessages[$key])));
        foreach (self::OUTCOMES as $key) {
            unset($afterMessages[$key]);
        }
        $_SESSION['sess_messages'] = $before + $afterMessages;
        if (count($raised) !== 1) {
            throw new \RuntimeException('The log purge outcome could not be confirmed.');
        }

        return ['outcome' => $raised[0]];
    }
}
