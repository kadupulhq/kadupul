<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Platform\Contract\NativePageRequest;

/** Only the physical graph pages may supply the actor and page attributes. */
final class NativeGraphDisplay
{
    public static function request(GraphDisplayPage|GraphViewRequest $page, string $baseUrl = '', bool $primaryCollector = false): ?NativePageRequest
    {
        $actorId = filter_var($_SESSION['sess_user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($actorId)) {
            return null;
        }
        $locale = defined('CACTI_LOCALE') && is_string(CACTI_LOCALE) ? CACTI_LOCALE : null;
        if ($page instanceof GraphViewRequest) {
            return new NativePageRequest(
                '/graphing/browser',
                [GraphViewRequest::class => $page],
                $locale,
                throwOnDatabaseError: true,
            );
        }

        $attributes = [GraphDisplayPage::class => $page, 'graph_display_actor' => $actorId];
        if ($page === GraphDisplayPage::Detail) {
            $attributes['graph_display_base_url'] = $baseUrl;
            $attributes['graph_display_primary_collector'] = $primaryCollector;
        }

        return new NativePageRequest('/graphing/display/' . $page->value, $attributes, $page === GraphDisplayPage::Detail ? $locale : null);
    }
}
