<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataQueryTemplateAccess;
use Kadupul\Graphing\Application\Query\DataQueryTemplateAccessDenied;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * data_queries.php forwards here. Old links and bookmarks redirect to the
 * Symfony screens; a form posted to the old page writes nothing.
 */
final readonly class LegacyDataQueriesController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'data_query';
    private const string ID = '/\A[0-9]{1,8}\z/D';

    #[Route('/data-collection/queries/legacy', name: 'data_query_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, DataQueryTemplateAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], self::DOMAIN), 401, self::HEADERS);
        }
        try {
            $access->authorize();
        } catch (DataQueryTemplateAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], self::DOMAIN), $error->unauthenticated ? 401 : 403, self::HEADERS);
        }
        if ($request->isMethod('POST')) {
            return new Response($translator->trans('This Data Query form has expired. Open the data query again and use its current form.', [], self::DOMAIN), 409, self::HEADERS);
        }
        $query = $request->query->all();
        try {
            $action = self::value($query, 'action', '');
            $id = (int) self::id($query, 'id');
            $parent = (int) self::id($query, 'snmp_query_id');
            [$route, $parameters] = match ($action) {
                'edit' => $id > 0 ? ['data_query_graphs', ['id' => $id]] : ['data_query_create', []],
                'item_edit' => $parent < 1 ? throw new \InvalidArgumentException()
                    : ($id > 0 ? ['data_query_graph_edit', ['id' => $parent, 'graphId' => $id]] : ['data_query_graph_create', ['id' => $parent]]),
                'item_remove_confirm' => $parent < 1 || $id < 1 ? throw new \InvalidArgumentException() : ['data_query_graph_delete', ['id' => $parent, 'graphId' => $id]],
                // The bulk form without a selection returned to the list.
                '', 'actions' => ['admin_data_queries', self::filters($query)],
                default => [null, []],
            };
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans('Invalid data query request.', [], self::DOMAIN), 400, self::HEADERS);
        }
        if ($route === null) {
            return new Response($translator->trans('Use the current Data Query forms.', [], self::DOMAIN), 405, self::HEADERS + ['Allow' => 'GET, HEAD']);
        }
        return new RedirectResponse($urls->generate($route, $parameters), 302, self::HEADERS);
    }

    /**
     * The list's old filter parameters under their new names.
     *
     * @param array<mixed> $query
     * @return array<string, string>
     */
    private static function filters(array $query): array
    {
        $filters = [];
        foreach (['filter' => 'filter', 'rows' => 'rows', 'page' => 'page', 'sort_column' => 'sort_column', 'sort_direction' => 'sort_direction'] as $old => $new) {
            if (isset($query[$old])) {
                $filters[$new] = self::value($query, $old, '');
            }
        }
        return $filters;
    }

    /** @param array<mixed> $query */
    private static function id(array $query, string $name): string
    {
        $value = self::value($query, $name, '0');
        if ($value !== '' && preg_match(self::ID, $value) !== 1) {
            throw new \InvalidArgumentException();
        }
        return $value;
    }

    /** @param array<mixed> $query */
    private static function value(array $query, string $name, string $default): string
    {
        $value = $query[$name] ?? $default;
        if (!is_string($value) || strlen($value) > 255) {
            throw new \InvalidArgumentException();
        }
        return $value;
    }
}
