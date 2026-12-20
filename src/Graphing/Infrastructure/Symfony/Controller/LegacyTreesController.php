<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Infrastructure\Symfony\TreeResponses;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compatibility endpoint behind the tree.php shim.
 */
final readonly class LegacyTreesController
{
    private const array LIST_KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction'];
    private const array EXPIRED_ACTIONS = ['save', 'actions', 'sortasc', 'sortdesc', 'tree_up', 'tree_down', 'ajax_dnd', 'lock', 'unlock'];
    private const array NODE_READ_ACTIONS = ['get_node', 'get_host_sort', 'get_branch_sort'];
    private const array AVAILABLE_ACTIONS = ['sites', 'hosts', 'graphs'];

    #[Route('/graphing/trees/legacy', name: 'graph_tree_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_4')]
    public function __invoke(Request $request, ConsoleAccess $console, TreeAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (TreeAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the tree. Reload before retrying.', [], 'tree'), 503, TreeResponses::HEADERS + ['Retry-After' => '30']);
        }
        if ($request->isMethod('POST')) {
            return $this->text('This Tree form has expired. Open the tree again and use its current form.', 409, $translator);
        }

        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return $this->text('Invalid Tree link.', 400, $translator);
        }
        if (in_array($action, self::EXPIRED_ACTIONS, true)) {
            return $this->text('This Tree form has expired. Open the tree again and use its current form.', 409, $translator);
        }
        try {
            if ($action === '' || $action === 'list') {
                $listParams = array_key_exists('clear', $query) ? [] : LegacyListLinks::listQuery(ListScreen::Trees, $query, self::LIST_KEYS);

                return new RedirectResponse($urls->generate('admin_trees', $listParams), 302, TreeResponses::HEADERS);
            }
            if ($action === 'edit') {
                $id = LegacyListLinks::id($query['id'] ?? '', 65535);

                return new RedirectResponse($id === 0 ? $urls->generate('graph_tree_create') : $urls->generate('graph_tree_items', ['id' => $id]), 302, TreeResponses::HEADERS);
            }
            if (in_array($action, self::NODE_READ_ACTIONS, true)) {
                $params = ['action' => $action];
                foreach (['tree_id', 'id', 'nodeid'] as $key) {
                    if (is_string($query[$key] ?? null)) {
                        $params[$key] = $query[$key];
                    }
                }

                return new RedirectResponse($urls->generate('graph_tree_node', $params), 302, TreeResponses::HEADERS);
            }
            if (in_array($action, self::AVAILABLE_ACTIONS, true)) {
                $params = ['kind' => $action];
                foreach (['filter', 'site_id', 'host_id'] as $key) {
                    if (is_string($query[$key] ?? null) && $query[$key] !== '') {
                        $params[$key] = $query[$key];
                    }
                }

                return new RedirectResponse($urls->generate('graph_tree_available', $params), 302, TreeResponses::HEADERS);
            }

            return $this->text('Open Trees and use their current forms.', 405, $translator, ['Allow' => 'GET, HEAD']);
        } catch (\InvalidArgumentException) {
            return $this->text('Invalid Tree link.', 400, $translator);
        }
    }

    /** @param array<string, string> $extra */
    private function text(string $message, int $status, TranslatorInterface $translator, array $extra = []): Response
    {
        return new Response($translator->trans($message, [], 'tree'), $status, TreeResponses::HEADERS + $extra);
    }
}
