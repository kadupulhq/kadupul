<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeStore;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Domain\Tree\GraphTree;
use Kadupul\Graphing\Domain\Tree\TreeBulkOperation;
use Kadupul\Graphing\Infrastructure\Symfony\Form\TreeActionType;
use Kadupul\Graphing\Infrastructure\Symfony\TreeResponses;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** Delete, Publish, Un-publish and Un-lock for the trees selected on the list. */
final readonly class TreeActionController
{
    #[Route('/graphing/trees/actions/{operation}', name: 'graph_tree_action', requirements: ['operation' => 'delete|publish|unpublish|unlock'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, TreeAccess $access, TreeStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator, TreeResponses $responses): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'tree'), 401, TreeResponses::HEADERS);
        }
        try {
            $actor = $access->authorize();
            $ids = self::ids($request->query->all()['ids'] ?? null);
            // Names of trees the account may not see or change are not disclosed; legacy dropped them from the list.
            foreach ($ids as $id) {
                if (!$access->allowsTree($actor->id, $id)) {
                    throw new TreeAccessDenied(false);
                }
            }
            $selected = $store->findMany($ids);
            foreach ($selected as $tree) {
                if (!$store->canManage($actor->id, $tree)) {
                    throw new TreeAccessDenied(false);
                }
            }
        } catch (TreeAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'tree'), $error->unauthenticated ? 401 : 403, TreeResponses::HEADERS);
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans('Invalid tree selection.', [], 'tree'), 400, TreeResponses::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the tree. Reload before retrying.', [], 'tree'), 502, TreeResponses::HEADERS);
        }
        $action = TreeBulkOperation::from($operation);
        if (count($selected) !== count($ids)) {
            return $responses->text('One or more selected trees no longer exist.', 404);
        }
        $form = $forms->create(TreeActionType::class, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_map(static fn(GraphTree $tree): string => $tree->revision, $selected), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ], ['action' => $urls->generate('graph_tree_action', ['operation' => $operation, 'ids' => $ids])]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], 'tree')));
            }
            if ($form->isValid()) {
                try {
                    $data = $form->getData();
                    $selection = is_string($data['selection'] ?? null) ? $data['selection'] : '';
                    $digests = is_string($data['revisions'] ?? null) ? $data['revisions'] : '';
                    $submitted = json_decode($selection, false, 8, JSON_THROW_ON_ERROR);
                    $revisions = json_decode($digests, true, 8, JSON_THROW_ON_ERROR);
                    if ($submitted !== $ids || !is_array($revisions)) {
                        throw new \InvalidArgumentException('Invalid tree selection.');
                    }
                    $expected = [];
                    foreach ($revisions as $id => $revision) {
                        if (!is_string($revision)) {
                            throw new \InvalidArgumentException('Invalid tree selection.');
                        }
                        $expected[(int) $id] = $revision;
                    }
                    $store->apply($actor->id, $action, $ids, $expected);
                    return $responses->redirect($urls->generate('admin_trees'));
                } catch (TreeAccessDenied $error) {
                    return $responses->denied($error);
                } catch (\InvalidArgumentException | \JsonException $error) {
                    $message = $error instanceof \JsonException ? 'Invalid tree selection.' : $error->getMessage();
                    $status = $error instanceof \InvalidArgumentException ? TreeResponses::refusalStatus($error) : 422;
                    $form->addError(new FormError($translator->trans($message, [], 'tree')));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Action outcome is uncertain. Check the tree list before retrying.', [], 'tree')));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/tree_action.html.twig', [
            'operation' => $action,
            'trees' => array_values($selected),
            'form' => $form->createView(),
        ]), $status, TreeResponses::HEADERS);
    }

    /** @return non-empty-list<int> */
    private static function ids(mixed $raw): array
    {
        if (!is_array($raw) || $raw === [] || count($raw) > TreeStore::MAX_SELECTION || !array_is_list($raw)) {
            throw new \InvalidArgumentException('Invalid tree selection.');
        }
        $ids = [];
        foreach ($raw as $id) {
            if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,4}\z/D', $id) !== 1 || (int) $id > 65535) {
                throw new \InvalidArgumentException('Invalid tree selection.');
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
}
