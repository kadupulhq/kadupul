<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Infrastructure\Symfony\Controller;

use Kadupul\Collection\Application\Port\CollectorAccess;
use Kadupul\Collection\Application\Query\CollectorAccessDenied;
use Kadupul\Collection\Infrastructure\Symfony\CollectorSelection;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * pollers.php URLs. A GET opens the matching Symfony page; the old bulk
 * action POST opens its confirmation page, which writes only after its own
 * CSRF-protected POST. An old save or connection test has expired.
 */
final readonly class LegacyCollectorPageController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    /** pollers.php drp_action values. */
    private const array OPERATIONS = ['1' => 'delete', '2' => 'disable', '3' => 'enable', '4' => 'sync', '5' => 'clear-statistics'];

    #[Route('/data-collection/collectors/legacy', name: 'collection_collectors_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, CollectorAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'collector'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (CollectorAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'collector'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Data Collector. Reload before retrying.', [], 'collector'), 502, self::HEADERS);
        }
        $input = $request->isMethod('POST') ? $request->request->all() + $request->query->all() : $request->query->all();
        $action = $input['action'] ?? '';
        if (!is_string($action)) {
            return self::message('Invalid Data Collector selection.', 400, $translator);
        }
        try {
            return match (true) {
                $action === 'actions' && $request->isMethod('POST') => $this->actions($input, $urls),
                $action === 'ajax_tz' => new RedirectResponse($urls->generate('collection_collector_timezones', is_string($input['term'] ?? null) ? ['term' => $input['term']] : []), 302, self::HEADERS),
                $action === 'edit' && !$request->isMethod('POST') => new RedirectResponse($urls->generate('collection_collector_edit', ['id' => CollectorSelection::ids([$input['id'] ?? ''])[0]]), 302, self::HEADERS),
                $request->isMethod('POST') => self::message('This Data Collector form has expired. Open the Data Collector again and use its current form.', 409, $translator),
                $action !== '' => self::message('This Data Collector form has expired. Open the Data Collector again and use its current form.', 400, $translator),
                default => new RedirectResponse($urls->generate('admin_collectors', self::filters($input)), 302, self::HEADERS),
            };
        } catch (\InvalidArgumentException $error) {
            return self::message($error->getMessage(), 400, $translator);
        }
    }

    /** @param array<string, mixed> $input chk_<id> boxes and drp_action, as the list posted them */
    private function actions(array $input, UrlGeneratorInterface $urls): Response
    {
        $operation = self::OPERATIONS[is_string($input['drp_action'] ?? null) ? $input['drp_action'] : ''] ?? null;
        if ($operation === null) {
            throw new \InvalidArgumentException(CollectorSelection::INVALID);
        }
        $ids = [];
        // PHP turns numeric keys into integers, so every key is read as text.
        foreach (array_map('strval', array_keys($input)) as $key) {
            if (preg_match('/\Achk_([0-9]+)\z/D', $key, $match) === 1) {
                $ids[] = $match[1];
            }
        }
        return new RedirectResponse($urls->generate('collection_collector_action', ['operation' => $operation, 'ids' => CollectorSelection::ids($ids)]), 303, self::HEADERS);
    }

    /**
     * The list's filter, rows, page and sort parameters, when they are plain values.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private static function filters(array $input): array
    {
        $filters = [];
        foreach (['filter', 'rows', 'page', 'sort_column', 'sort_direction'] as $key) {
            if (is_string($input[$key] ?? null) && $input[$key] !== '') {
                $filters[$key] = $input[$key];
            }
        }
        return $filters;
    }

    private static function message(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], 'collector'), $status, self::HEADERS);
    }
}
