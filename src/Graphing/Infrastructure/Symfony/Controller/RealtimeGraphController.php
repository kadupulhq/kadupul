<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Infrastructure\Legacy\RealtimeGraphRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;

final class RealtimeGraphController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    #[IsGranted('KADUPUL_NATIVE_GRAPH_PAGE', subject: 'request')]
    #[Route('/graphing/viewer/realtime', name: 'graphing_viewer_realtime', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, Environment $twig): Response
    {
        $context = $request->attributes->get(RealtimeGraphRequest::class);
        if (!$context instanceof RealtimeGraphRequest || $context->actorId < 1) {
            return new Response('', 403, self::HEADERS);
        }
        $view = $context->action === 'view';
        if (!$view && !in_array($context->action, ['init', 'interval', 'timespan', 'countdown'], true)) {
            $model = ($context->popup)();
            $template = $twig->load('graphing/realtime_graph.html.twig');
            $header = $model['head'] ?? '';
            unset($model['head']);
            // The native header is markup printed by its own helpers, so it stays outside Twig's escaping.
            return new Response($template->renderBlock('open', $model) . (is_string($header) ? $header : '')
                . $template->renderBlock('body', $model), 200, self::HEADERS);
        }
        $enabled = $context->enabled();
        if ($view && !$enabled) {
            return new Response('', 403, self::HEADERS);
        }
        $id = $context->graphId;
        if ($id === null) {
            return new Response('', 400, self::HEADERS);
        }
        if (!$enabled) {
            return new JsonResponse(\graph_realtime_disabled($id), 200, self::HEADERS);
        }
        if (!$context->allowed($id)) {
            return new Response('', 403, self::HEADERS);
        }
        if ($view) {
            return new Response(\graph_realtime_cached($context->hash, $id), 200, ['Content-Type' => 'text/plain; charset=UTF-8'] + self::HEADERS);
        }

        try {
            return new JsonResponse(\graph_realtime_poll($context->action, $context->hash, $id, $context->pollerScript), 200, self::HEADERS);
        } catch (HttpExceptionInterface $exception) {
            return new Response('', $exception->getStatusCode(), self::HEADERS);
        }
    }
}
