<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\SpikeRemovalDenied;
use Kadupul\Graphing\Application\Port\SpikeRemovalNotStarted;
use Kadupul\Graphing\Application\Port\SpikeRemover;
use Kadupul\Graphing\Domain\SpikeRemovalRequest;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The graph view's Remove Spikes request, which spikekill.php served. The
 * graph page posts its parameters in the query string; the response is the
 * JSON the page reads, or spikekill.php's plain refusals.
 */
final readonly class SpikeRemovalController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    // Voter attributes: realm 1043 (Spike Handling) and is_graph_allowed().
    private const string SPIKE_HANDLING = 'KADUPUL_REALM_1043';
    private const string VIEW_GRAPH = 'KADUPUL_VIEW_GRAPH';
    private const string CSRF_ID = 'graphing_spike_removal';

    #[Route('/graphing/spike-removal', name: 'graphing_spike_removal', methods: ['POST'])]
    #[Route('/graphing/spike-removal/legacy', name: 'graphing_spike_removal_legacy', methods: ['POST'])]
    public function __invoke(Request $request, Security $security, CsrfTokenManagerInterface $csrf, SpikeRemover $remover, TranslatorInterface $translator): Response
    {
        $actor = $security->getUser();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'spike_removal'), 401, self::HEADERS);
        }
        // As include/auth.php did, the Spike Handling realm is decided before anything else.
        if (!$security->isGranted(self::SPIKE_HANDLING)) {
            return new Response($translator->trans('Access denied.', [], 'spike_removal'), 403, self::HEADERS);
        }
        // A stateless token: the request must come from this application's own origin.
        if (!$csrf->isTokenValid(new CsrfToken(self::CSRF_ID, $csrf->getToken(self::CSRF_ID)->getValue()))) {
            return new Response('', 403, self::HEADERS);
        }
        $query = $request->query;
        $method = $query->all()['method'] ?? '';
        if (!is_string($method)) {
            return new Response('', 400, self::HEADERS);
        }
        // As spikekill.php did, a method that is present must name one; an empty one is invalid too.
        if ($query->has('method') && !in_array($method, SpikeRemovalRequest::METHODS, true)) {
            return new Response($translator->trans("FATAL: Spike Kill method '%method%' is Invalid", ['%method%' => htmlspecialchars($method, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8')], 'spike_removal') . PHP_EOL, 200, [...self::HEADERS, 'Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $graph = $query->all()['local_graph_id'] ?? '';
        if (!is_string($graph) || ($graph !== '' && preg_match('/\A-?[0-9]{1,10}\z/D', $graph) !== 1)) {
            return new Response('', 400, self::HEADERS);
        }
        $graphId = (int) $graph;
        if ($graphId <= 0 || $graphId > 4294967295 || !$security->isGranted(self::VIEW_GRAPH, $graphId)) {
            return self::graphDenied($graphId, $translator);
        }
        try {
            $parameters = [];
            foreach (['avgnan', 'outlier-start', 'outlier-end'] as $name) {
                $value = $query->all()[$name] ?? '';
                if (!is_string($value)) {
                    throw new \InvalidArgumentException('Invalid spike removal request.');
                }
                $parameters[] = $value;
            }
            $spikes = new SpikeRemovalRequest($graphId, $method, $query->has('dryrun'), ...$parameters);
        } catch (\InvalidArgumentException) {
            return new Response('', 400, self::HEADERS);
        }
        try {
            $results = $remover->remove(self::actorId($actor->getUserIdentifier()), $spikes);
        } catch (SpikeRemovalDenied) {
            return self::graphDenied($graphId, $translator);
        } catch (SpikeRemovalNotStarted) {
            return new Response($translator->trans('Spike removal did not run. Check the PHP binary path setting.', [], 'spike_removal'), 503, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Spike removal outcome is unknown. Check the graph before retrying.', [], 'spike_removal'), 502, self::HEADERS);
        }
        return new JsonResponse(['local_graph_id' => $graphId, 'results' => $results], 200, self::HEADERS);
    }

    private static function graphDenied(int $graphId, TranslatorInterface $translator): JsonResponse
    {
        return new JsonResponse(['local_graph_id' => $graphId, 'results' => $translator->trans('Graph access denied', [], 'spike_removal')], 403, self::HEADERS);
    }

    private static function actorId(string $identifier): int
    {
        if (preg_match('/\A[1-9][0-9]{0,18}\z/D', $identifier) !== 1) {
            throw new \RuntimeException('Invalid session identity.');
        }
        return (int) $identifier;
    }
}
