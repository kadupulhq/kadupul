<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Infrastructure\Legacy\GraphViewRequest;
use Kadupul\Graphing\Infrastructure\Legacy\NativeGraphPageResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;

final class GraphViewController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    #[IsGranted('KADUPUL_NATIVE_GRAPH_PAGE', subject: 'request')]
    #[Route('/graphing/browser', name: 'graphing_browser', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, Environment $twig): Response
    {
        $context = $request->attributes->get(GraphViewRequest::class);
        if (!$context instanceof GraphViewRequest || $context->actorId < 1) {
            return new Response('', 403, self::HEADERS);
        }
        return NativeGraphPageResponse::capture(static function () use ($context, $twig): void {
            html_spikekill_actions();
            process_tree_settings();
            initialize_realtime_step_and_window();
            match ($context->action) {
                'ajax_hosts' => get_allowed_ajax_hosts(),
                'ajax_search' => get_matching_nodes(),
                'ajax_reports' => graph_view_ajax_reports(),
                'update_timespan' => graph_view_update_timespan(),
                'save' => graph_view_save(),
                'tree' => graph_view_tree($twig),
                'get_node' => graph_view_get_node(),
                'tree_content' => graph_view_tree_content($twig),
                'preview' => graph_view_preview(),
                'list' => graph_view_list($twig, $context->itemRows),
                default => null,
            };
        });
    }
}
