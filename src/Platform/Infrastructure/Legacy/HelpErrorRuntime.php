<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/**
 * help.php's error report, moved unchanged into the isolated browser worker
 * so the session debounce, cacti_log() line and admin_email() keep their
 * native behavior. Called only by bin/legacy-help-error.php.
 */
final class HelpErrorRuntime
{
    /** @return array{reported: bool} reported is false while the session's ten-second window is open */
    public function report(string $requested, int $status, string $basePath): array
    {
        $page = basename($requested);
        $rawUserId = $_SESSION['sess_user_id'] ?? 0;
        $userId = is_numeric($rawUserId) ? (int) $rawUserId : 0;
        $rawUsername = \get_username($userId);
        $username = is_scalar($rawUsername) ? (string) $rawUsername : '';
        // The browser reports every failed request, so a session may log one
        // report every 10 seconds.
        $lastErrorTime = $_SESSION['sess_help_error_time'] ?? null;
        if (is_numeric($lastErrorTime) && time() - (int) $lastErrorTime < 10) {
            return ['reported' => false];
        }
        $_SESSION['sess_help_error_time'] = time();
        \cacti_log(sprintf('WARNING: Kadupul Page:%s for User:%s Generated a Fatal Error:%d', $page, $username, $status), false);
        // Each debounce key is a settings row, so key on a script that exists in
        // Kadupul or a plugin rather than on the request value, and on the user
        // so one account cannot mail the admin for every page in turn.
        $script = basename(explode('?', $requested)[0]);
        if (preg_match('/^[a-z0-9_.-]+\.php$/i', $script) !== 1
            || (!file_exists($basePath . '/' . $script) && \cacti_sizeof(glob($basePath . '/plugins/*/' . $script)) === 0)) {
            $script = 'unknown';
        }
        if (\debounce_claim_notification('page_error_user_' . $userId, 300) && \debounce_claim_notification('page_error_' . $script)) {
            // The notice is HTML mail and the page is the request's own value.
            // Only angle brackets are escaped, so a page query string reads as before.
            $tags = ['<' => '&lt;', '>' => '&gt;'];
            \admin_email(\__('Kadupul System Warning'), \__('WARNING: Kadupul Page:%s for User:%s Generated a Fatal Error %d!', strtr($page, $tags), strtr($username, $tags), $status));
        }

        return ['reported' => true];
    }
}
