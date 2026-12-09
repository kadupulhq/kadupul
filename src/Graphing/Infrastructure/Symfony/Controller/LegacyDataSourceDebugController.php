<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Domain\DataSourceDebug\DebugFilters;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * data_debug.php's URLs. Filters and the view link redirect to the Symfony
 * pages. No legacy mutation is replayed: the Purge and Run All links open
 * the list, whose buttons post a CSRF-protected form, and a form posted to
 * the old page answers 409.
 */
final readonly class LegacyDataSourceDebugController
{
    /** Parameters the legacy page read that the new list has no use for. */
    private const array IGNORED = ['header', 'clear', 'reset', 'purge', 'drp_action', '__csrf_magic'];

    #[Route('/graphing/data-source-debug/legacy', name: 'data_source_debug_legacy', methods: ['GET', 'HEAD', 'POST'], defaults: ['_native_session' => 'console'])]
    #[IsGranted('KADUPUL_REALM_15')]
    public function __invoke(Request $request, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $refuse = static fn(string $message, int $status, array $extra = []): Response => new Response($translator->trans($message, [], 'data_source_debug'), $status, $headers + ['Content-Type' => 'text/plain; charset=UTF-8'] + $extra);
        if ($request->isMethod('POST')) {
            return $refuse('This legacy form has expired. Open the Data Source Troubleshooter and submit a new form.', 409);
        }
        $query = $request->query->all();
        if (array_any($query, static fn(mixed $value): bool => !is_string($value))) {
            return $refuse('Invalid troubleshooter filters.', 400);
        }
        /** @var array<string, string> $query */
        $action = $query['action'] ?? '';
        if ($action === 'view') {
            $id = $query['id'] ?? '';
            if (preg_match('/\A[1-9][0-9]{0,7}\z/D', $id) !== 1) {
                return $refuse('The requested Data Source is not available.', 404);
            }
            return new RedirectResponse($urls->generate('data_source_debug_view', ['id' => (int) $id]), 302, $headers);
        }
        if (!in_array($action, ['', 'runall'], true)) {
            return $refuse('Open the Data Source Troubleshooter and use its current forms.', 405, ['Allow' => 'GET, HEAD']);
        }
        $filters = [];
        if (!isset($query['clear'])) {
            foreach (DebugFilters::KEYS as $key) {
                if (isset($query[$key]) && $query[$key] !== '' && $query[$key] !== 'undefined') {
                    $filters[$key] = $query[$key];
                }
            }
            if (isset($filters['rfilter'])) {
                $filters['rfilter'] = self::decodeSearch($filters['rfilter']);
            }
            // The legacy table offered unsortable headers; they sorted by name.
            if (isset($filters['sort_column']) && !in_array($filters['sort_column'], DebugFilters::SORTS, true)) {
                unset($filters['sort_column']);
            }
        }
        if (array_diff(array_keys($query), [...DebugFilters::KEYS, ...self::IGNORED, 'action', 'id']) !== []) {
            return $refuse('Invalid troubleshooter filters.', 400);
        }
        try {
            $filters = DebugFilters::fromQuery($filters, 1)->query();
        } catch (\InvalidArgumentException) {
            return $refuse('Invalid troubleshooter filters.', 400);
        }

        return new RedirectResponse($urls->generate('data_source_debug_list', $filters), 302, $headers);
    }

    /** The legacy filter script base64-encoded the search; a plain value passes through. */
    private static function decodeSearch(string $search): string
    {
        if (preg_match('/\A[a-zA-Z0-9\/+]*={0,2}\z/D', $search) !== 1) {
            return $search;
        }
        $decoded = base64_decode($search, true);
        if ($decoded === false || base64_encode($decoded) !== $search || preg_match('//u', $decoded) !== 1) {
            return $search;
        }

        return $decoded;
    }
}
