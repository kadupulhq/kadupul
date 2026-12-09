<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFilters;
use Kadupul\Platform\Infrastructure\Symfony\RrdCleanerGate;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * rrdcleaner.php lands here. Its GET actions rescanned or queued every file
 * at once; they now open the matching confirmation and change nothing. Its
 * POST list form has expired.
 */
final readonly class LegacyRrdCleanerController
{
    #[Route('/utilities/rrd-cleaner/legacy', name: 'platform_rrd_cleaner_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, RrdCleanerGate $gate, UrlGeneratorInterface $urls): Response
    {
        $actor = $gate->admit();
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($request->isMethod('POST')) {
            return $gate->refuse('This legacy RRD Cleaner form has expired. Open the RRD Cleaner and submit a new form.', 409);
        }
        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return $gate->refuse('Invalid RRD Cleaner filters.', 400);
        }
        if (array_key_exists('rescan', $query) || $action === 'restart') {
            return new RedirectResponse($urls->generate('platform_rrd_cleaner_rescan'), 302, RrdCleanerGate::HEADERS);
        }
        $operations = ['remall' => 'delete', 'arcall' => 'archive'];
        if (isset($operations[$action])) {
            return new RedirectResponse($urls->generate('platform_rrd_cleaner_action', ['operation' => $operations[$action], 'all' => '1']), 302, RrdCleanerGate::HEADERS);
        }
        if ($action !== '' && $action !== 'actions') {
            return $gate->refuse('Invalid RRD Cleaner filters.', 400);
        }
        $context = array_intersect_key($query, array_flip(RrdCleanerFilters::KEYS));
        if (array_key_exists('clear', $query)) {
            $context = ['clear' => '1'];
        }
        return new RedirectResponse($urls->generate('platform_rrd_cleaner', $context), 302, RrdCleanerGate::HEADERS);
    }
}
