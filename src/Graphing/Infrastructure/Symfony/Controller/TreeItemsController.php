<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Command\TreeNodeOperation;
use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeNodeEditor;
use Kadupul\Graphing\Application\Port\TreeStore;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Domain\Tree\TreeNodeAction;
use Kadupul\Graphing\Infrastructure\Symfony\TreeResponses;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The tree item editor for one tree, replacing tree_edit() of tree.php.
 */
final readonly class TreeItemsController
{
    private const string CSRF_ID = 'graph_tree_node';

    #[Route('/graphing/trees/{id}/items', name: 'graph_tree_items', requirements: ['id' => '[1-9][0-9]{0,4}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_4')]
    public function __invoke(
        int $id,
        Request $request,
        ConsoleAccess $console,
        TreeAccess $access,
        TreeStore $store,
        TreeNodeEditor $editor,
        CsrfTokenManagerInterface $csrf,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
        TreeResponses $responses,
    ): Response {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'tree'), 401, TreeResponses::HEADERS);
        }
        if ($id > 65535) {
            return $responses->text('Tree not found.', 404);
        }
        try {
            $actor = $access->authorize();
            if (!$access->allowsTree($actor->id, $id)) {
                throw new TreeAccessDenied(false);
            }
            $tree = $store->find($id);
        } catch (TreeAccessDenied $error) {
            return $responses->denied($error);
        } catch (\Throwable) {
            return $responses->text('Unable to load the tree. Reload before retrying.', 502);
        }
        if ($tree === null) {
            return $responses->text('Tree not found.', 404);
        }

        $query = $request->query->all();
        $filters = self::parseFilters($query);
        if ($filters === null) {
            return $responses->text('Invalid tree item filter.', 400);
        }

        $manages = $store->canManage($actor->id, $tree);
        $editable = $manages && $tree->lockedBy($actor->id);
        $status = 200;
        $error = null;

        if ($request->isMethod('POST')) {
            $posted = $request->request->all();
            $token = $posted['_token'] ?? null;
            $operationRaw = $posted['operation'] ?? null;
            $nodeAction = is_string($operationRaw) ? TreeNodeAction::tryFrom($operationRaw) : null;

            if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken(self::CSRF_ID, $token))) {
                $status = 422;
                $error = $translator->trans('The form token is invalid. Reload the page and try again.', [], 'tree');
            } elseif ($nodeAction === null || !$nodeAction->writes()) {
                $status = 422;
                $error = $translator->trans('Choose a valid tree item action.', [], 'tree');
            } elseif (!$manages) {
                return $responses->text('Access denied.', 403);
            } elseif (!$tree->lockedBy($actor->id)) {
                $status = 409;
                $error = $translator->trans($tree->locked
                    ? 'Another user has locked this tree. Unlock it before editing.'
                    : 'Lock the tree with Edit Tree before changing it.', [], 'tree');
            } else {
                try {
                    TreeNodeOperation::execute($actor->id, $nodeAction, ['tree_id' => $id] + $posted, $editor, $id);

                    return $responses->redirect($urls->generate('graph_tree_items', ['id' => $id, 'saved' => 1] + array_filter($filters, static fn(string $v): bool => $v !== '')));
                } catch (TreeAccessDenied $denied) {
                    return $responses->denied($denied);
                } catch (\InvalidArgumentException $invalid) {
                    $status = 422;
                    $error = $translator->trans($invalid->getMessage() !== '' ? $invalid->getMessage() : 'Invalid tree item request.', [], 'tree');
                } catch (\Throwable) {
                    $status = 502;
                    $error = $translator->trans('Save outcome is uncertain. Reload before retrying.', [], 'tree');
                }
            }
        }

        try {
            $items = $editor->items($actor->id, $id);
            $sites = $editor->available($actor->id, 'sites', $filters['sfilter'])['items'];
            $hosts = $editor->available($actor->id, 'hosts', $filters['hfilter'], $filters['site_id'])['items'];
            $graphs = $editor->available($actor->id, 'graphs', $filters['gfilter'], $filters['site_id'], $filters['host_id'])['items'];
        } catch (TreeAccessDenied $denied) {
            return $responses->denied($denied);
        } catch (\InvalidArgumentException) {
            return $responses->text('Invalid tree item filter.', 400);
        } catch (\Throwable) {
            return $responses->text('Unable to load the tree. Reload before retrying.', 502);
        }

        $parentByNodeId = [];
        foreach ($items as $item) {
            if ($item['kind'] === 'branch') {
                $parentByNodeId[$item['node_id']] = $item['parent'];
            }
        }
        $branches = [];
        foreach ($items as $item) {
            if ($item['kind'] === 'branch' && trim($item['label']) !== '') {
                $ancestors = [];
                $cursor = $item['parent'];
                while ($cursor !== '#' && isset($parentByNodeId[$cursor]) && !in_array($cursor, $ancestors, true)) {
                    $ancestors[] = $cursor;
                    $cursor = $parentByNodeId[$cursor];
                }
                $branches[] = [
                    'node_id' => $item['node_id'],
                    'label' => str_repeat('- ', $item['depth']) . $item['label'],
                    'ancestors' => $ancestors,
                ];
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/tree_items.html.twig', [
            'tree' => $tree,
            'manages' => $manages,
            'editable' => $editable,
            'lockedByOther' => $tree->locked && !$tree->lockedBy($actor->id),
            'items' => $items,
            'branches' => $branches,
            'sites' => $sites,
            'hosts' => $hosts,
            'graphs' => $graphs,
            'filters' => $filters,
            'saved' => ($query['saved'] ?? null) === '1',
            'error' => $error,
        ]), $status, TreeResponses::HEADERS);
    }

    /**
     * @param array<mixed> $query
     * @return array{sfilter: string, hfilter: string, gfilter: string, site_id: string, host_id: string}|null
     */
    private static function parseFilters(array $query): ?array
    {
        $filters = ['sfilter' => '', 'hfilter' => '', 'gfilter' => '', 'site_id' => '', 'host_id' => ''];
        foreach (['sfilter', 'hfilter', 'gfilter'] as $key) {
            if (!array_key_exists($key, $query)) {
                continue;
            }
            $value = $query[$key];
            if (!is_string($value) || str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > 255) {
                return null;
            }
            $filters[$key] = $value;
        }
        foreach (['site_id' => 4294967295, 'host_id' => 16777215] as $key => $max) {
            if (!array_key_exists($key, $query) || $query[$key] === '') {
                continue;
            }
            $value = $query[$key];
            if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*\z/', $value) !== 1) {
                return null;
            }
            foreach (explode(',', $value) as $part) {
                if ((int) $part > $max) {
                    return null;
                }
            }
            $filters[$key] = $value;
        }

        return $filters;
    }
}
