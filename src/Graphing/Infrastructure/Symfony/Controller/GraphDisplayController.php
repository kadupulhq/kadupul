<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Infrastructure\Legacy\GraphDisplayPage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;

final class GraphDisplayController
{
    private const array PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store'];

    #[IsGranted('KADUPUL_NATIVE_GRAPH_PAGE', subject: 'request')]
    #[Route('/graphing/display/detail', name: 'graphing_display_detail', methods: ['GET', 'HEAD', 'POST'])]
    public function detail(Request $request, Environment $twig): Response
    {
        $actorId = $request->attributes->get('graph_display_actor');
        if ($request->attributes->get(GraphDisplayPage::class) !== GraphDisplayPage::Detail || !is_int($actorId) || $actorId < 1) {
            return new Response('', 403, self::PRIVATE_HEADERS);
        }
        $action = get_request_var('action');
        if (!graph_detail_exists()) {
            return $this->render(static fn() => graph_detail_missing($twig));
        }
        if (!is_graph_allowed(get_request_var('local_graph_id'), $actorId)) {
            return new Response('', 302, self::PRIVATE_HEADERS + ['Location' => 'permission_denied.php']);
        }

        $archives = graph_detail_archives();
        $archive = [];
        if ($action === 'zoom') {
            try {
                $archive = graph_detail_zoom_archive($archives);
            } catch (\UnderflowException) {
                return $this->backToGraphs($request);
            }
        }
        $graph = [];
        if ($action === 'view' || $action === 'zoom') {
            $graph = graph_detail_row();
            if ($graph === []) {
                return $this->backToGraphs($request);
            }
        }
        $baseUrl = $request->attributes->getString('graph_display_base_url');
        $primaryCollector = $request->attributes->getBoolean('graph_display_primary_collector');
        return $this->render(static function () use ($action, $graph, $archives, $archive, $actorId, $twig, $baseUrl, $primaryCollector): void {
            top_graph_header();
            $title = get_graph_title(get_request_var('local_graph_id'));
            if ($action === 'properties') {
                graph_detail_render_properties($twig, graph_detail_properties($actorId, $primaryCollector));
                return;
            }
            if ($action === 'view' || $action === 'zoom') {
                graph_detail_render($twig, graph_detail_model($graph, $archives, $archive, $title, $baseUrl));
            } else {
                print $twig->load('graphing/display/detail.html.twig')->renderBlock('empty');
            }
            bottom_footer();
        });
    }

    #[IsGranted('KADUPUL_NATIVE_GRAPH_PAGE', subject: 'request')]
    #[Route('/graphing/display/export', name: 'graphing_display_export', methods: ['GET', 'HEAD', 'POST'])]
    public function export(Request $request, Environment $twig): Response
    {
        $actorId = $request->attributes->get('graph_display_actor');
        if ($request->attributes->get(GraphDisplayPage::class) !== GraphDisplayPage::Export || !is_int($actorId) || $actorId < 1) {
            return new Response('', 403, self::PRIVATE_HEADERS);
        }
        // The native reader passes this admitted actor to RRDtool's per-graph ACL.
        [$result, $metadata, $graph] = graph_export_read($actorId);
        $headers = ['Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Transfer-Encoding' => 'binary', 'Cache-Control' => 'private, max-age=15'];
        if ($request->isSecure()) {
            $headers['Pragma'] = 'cache';
        }
        if (!isset_request_var('stdout')) {
            $headers['Content-Disposition'] = 'attachment; filename="' . graph_export_filename($result) . '"';
        }
        $table = isset_request_var('format') && get_nfilter_request_var('format') === 'table';
        return $this->render(static fn() => graph_export_render($result, $metadata, $graph, $table, $twig), $headers);
    }

    private function backToGraphs(Request $request): Response
    {
        return new Response('', 302, self::PRIVATE_HEADERS + ['Location' => validate_redirect_url($request->headers->get('referer', 'graph_view.php'), 'graph_view.php')]);
    }

    /** @param callable(): void $render
     * @param array<string, string> $headers
     */
    private function render(callable $render, array $headers = self::PRIVATE_HEADERS): Response
    {
        $level = ob_get_level();
        ob_start();
        try {
            $render();
            $body = ob_get_contents();
            return new Response($body === false ? '' : $body, 200, $headers);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
