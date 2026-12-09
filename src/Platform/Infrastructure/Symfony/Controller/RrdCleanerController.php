<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\Platform\Application\Port\RrdCleanerPreferences;
use Kadupul\Platform\Application\Port\RrdCleanerStore;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFilters;
use Kadupul\Platform\Infrastructure\Symfony\RrdCleanerGate;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/** The RRD Cleaner list: unused RRD files from the last scan, with the actions that queue them. */
final readonly class RrdCleanerController
{
    private const array FLAGS = ['clear', 'queued', 'scanned'];

    #[Route('/utilities/rrd-cleaner', name: 'platform_rrd_cleaner', methods: ['GET', 'HEAD'])]
    public function __invoke(Request $request, RrdCleanerGate $gate, RrdCleanerStore $store, RrdCleanerPreferences $preferences, Environment $twig): Response
    {
        $actor = $gate->admit();
        if ($actor instanceof Response) {
            return $actor;
        }
        try {
            $query = $request->query->all();
            $flags = array_intersect_key($query, array_flip(self::FLAGS));
            $query = array_diff_key($query, $flags);
            foreach ($flags as $name => $value) {
                if (!is_string($value) || preg_match($name === 'clear' ? '/\A1\z/D' : '/\A(0|[1-9][0-9]{0,9})\z/D', $value) !== 1) {
                    throw new \InvalidArgumentException('Invalid RRD Cleaner filters.');
                }
            }
            // A plain visit restores the filters this account last used, as the session did.
            if ($query === [] && !isset($flags['clear'])) {
                $query = $preferences->load($actor) ?? [];
            }
            $filters = RrdCleanerFilters::fromQuery($query, $store->defaultRows());
            if (isset($flags['clear']) || array_intersect(array_keys($request->query->all()), RrdCleanerFilters::KEYS) !== []) {
                $preferences->save($actor, $filters->query());
            }
            $page = $store->list($filters);
            $supported = $store->cleanupSupported();
            $defaultRows = $store->defaultRows();
        } catch (\InvalidArgumentException) {
            return $gate->refuse('Invalid RRD Cleaner filters.', 400);
        } catch (\Throwable) {
            return $gate->refuse('Unable to load the RRD Cleaner. Reload before retrying.', 502);
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('platform/rrd_cleaner.html.twig', [
            'page' => $page,
            'filters' => $filters->query(),
            'defaultRows' => $defaultRows,
            'supported' => $supported,
            'queued' => isset($flags['queued']) ? (int) $flags['queued'] : null,
            'scanned' => isset($flags['scanned']) ? (int) $flags['scanned'] : null,
            'maxSelection' => RrdCleanerStore::MAX_SELECTION,
        ]), 200, RrdCleanerGate::HEADERS);
    }
}
