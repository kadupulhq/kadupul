<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Infrastructure\Legacy\GraphMediaRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class GraphMediaController
{
    public function __invoke(Request $request, GraphMediaRequest $graph): Response
    {
        $graphv = $graph->json;
        if ($graph->local) {
            $output = ($graph->renderLocal)();
        } elseif (!($graph->mayForward)()) {
            $output = 'GRAPH ACCESS DENIED';
        } else {
            $graphv = true;
            $output = ($graph->renderRemote)();
            if (is_array($output)) {
                $output = $output['image'] ?? false;
            }
        }

        $format = $graph->format;
        $metadata = [];
        // Local image requests already return raw bytes. The collector and JSON requests use graphv.
        if ($graphv && is_string($output)) {
            $marker = strpos($output, 'image = ');
            $newline = $marker === false ? false : strpos($output, "\n", $marker);
            if ($marker === false || $newline === false) {
                $output = false;
            } else {
                if ($graph->json) {
                    foreach (explode("\n", substr($output, 0, $marker)) as $line) {
                        $parts = explode(' = ', $line, 2);
                        if (count($parts) === 2) {
                            $metadata[$parts[0]] = trim($parts[1]);
                        }
                    }
                }
                $output = substr($output, $newline + 1);
            }
        }

        if (!is_string($output) || $output === '') {
            $fallback = ($graph->errorImage)();
            $output = $fallback['image'];
            unset($fallback['image']);
            $metadata = $fallback;
            $format = 'png';
        }
        if (!$graph->json) {
            return (new Response($output, 200, ['Content-Type' => 'image/' . $format, 'Cache-Control' => 'max-age=15']))->prepare($request);
        }

        $payload = ['type' => $format, 'local_graph_id' => $graph->graphId, 'rra_id' => $graph->archiveId]
            + $metadata + ['image' => base64_encode($output)];
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        return (new Response($json, 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'max-age=15', 'Content-Length' => (string) strlen($json)]))->prepare($request);
    }
}
