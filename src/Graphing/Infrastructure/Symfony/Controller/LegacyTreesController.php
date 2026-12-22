<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
use Kadupul\Navigation\Contract\Administration\ListScreen;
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
    private const string EXPIRED = 'This Tree form has expired. Open the tree again and use its current form.';
    private const array LIST_KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction'];
    private const array EXPIRED_ACTIONS = ['save', 'actions', 'sortasc', 'sortdesc', 'tree_up', 'tree_down', 'ajax_dnd', 'lock', 'unlock'];
    private const array NODE_READ_ACTIONS = ['get_node', 'get_host_sort', 'get_branch_sort'];
    private const array AVAILABLE_ACTIONS = ['sites', 'hosts', 'graphs'];

    #[Route('/graphing/trees/legacy', name: 'graph_tree_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_4')]
    public function __invoke(Request $request, ConsoleAccess $console, TreeAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $page = new ConsolePage($translator, 'tree', 'Unable to load the tree. Reload before retrying.');
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }

        return $page->legacy(
            $request,
            static function (string $action, array $query) use ($page, $urls): ?Response {
                if (in_array($action, self::EXPIRED_ACTIONS, true)) {
                    return $page->text(self::EXPIRED, 409);
                }
                if ($action === '' || $action === 'list') {
                    $listParams = array_key_exists('clear', $query) ? [] : LegacyListLinks::listQuery(ListScreen::Trees, $query, self::LIST_KEYS);

                    return $page->redirect($urls->generate('admin_trees', $listParams), 302);
                }
                if ($action === 'edit') {
                    $id = LegacyListLinks::id($query['id'] ?? '', 65535);

                    return $page->redirect($id === 0 ? $urls->generate('graph_tree_create') : $urls->generate('graph_tree_items', ['id' => $id]), 302);
                }
                if (in_array($action, self::NODE_READ_ACTIONS, true)) {
                    $params = ['action' => $action];
                    foreach (['tree_id', 'id', 'nodeid'] as $key) {
                        if (is_string($query[$key] ?? null)) {
                            $params[$key] = $query[$key];
                        }
                    }

                    return $page->redirect($urls->generate('graph_tree_node', $params), 302);
                }
                if (!in_array($action, self::AVAILABLE_ACTIONS, true)) {
                    return null;
                }
                $params = ['kind' => $action];
                foreach (['filter', 'site_id', 'host_id'] as $key) {
                    if (is_string($query[$key] ?? null) && $query[$key] !== '') {
                        $params[$key] = $query[$key];
                    }
                }

                return $page->redirect($urls->generate('graph_tree_available', $params), 302);
            },
            expired: self::EXPIRED,
            invalid: 'Invalid Tree link.',
            unsupported: 'Open Trees and use their current forms.',
        );
    }
}
