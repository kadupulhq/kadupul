<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeBranchSorter;
use Kadupul\Graphing\Application\Port\TreeStore;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Domain\Tree\GraphTree;
use Kadupul\Graphing\Domain\Tree\TreeSorting;
use Kadupul\Graphing\Infrastructure\Symfony\Form\TreeLockType;
use Kadupul\Graphing\Infrastructure\Symfony\Form\TreeType;
use Kadupul\Graphing\Infrastructure\Symfony\TreeResponses;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** The tree.php edit screen's settings: name, sorting type, publishing and the editing lock. */
final readonly class TreeEditController
{
    public function __construct(
        private TreeStore $store,
        private TreeBranchSorter $sorter,
        private FormFactoryInterface $forms,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private TreeResponses $responses,
    ) {}

    #[Route('/graphing/trees/new', name: 'graph_tree_create', methods: ['GET', 'HEAD', 'POST'])]
    public function create(Request $request, ConsoleAccess $console, TreeAccess $access, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'tree'), 401, TreeResponses::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (TreeAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'tree'), $error->unauthenticated ? 401 : 403, TreeResponses::HEADERS);
        }
        return $this->edit($actor, null, $request);
    }

    #[Route('/graphing/trees/{id}/edit', name: 'graph_tree_edit', requirements: ['id' => '[1-9][0-9]{0,4}'], methods: ['GET', 'HEAD', 'POST'])]
    public function update(int $id, Request $request, ConsoleAccess $console, TreeAccess $access, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'tree'), 401, TreeResponses::HEADERS);
        }
        try {
            $actor = $access->authorize();
            // A tree the account may not see is refused before it is read, whether or not it exists.
            if (!$access->allowsTree($actor->id, $id)) {
                throw new TreeAccessDenied(false);
            }
            $tree = $this->store->find($id);
        } catch (TreeAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'tree'), $error->unauthenticated ? 401 : 403, TreeResponses::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the tree. Reload before retrying.', [], 'tree'), 502, TreeResponses::HEADERS);
        }
        if ($tree === null) {
            return $this->responses->text('Tree not found.', 404);
        }
        return $this->edit($actor, $tree, $request);
    }

    private function edit(Actor $actor, ?GraphTree $tree, Request $request): Response
    {
        // The lock controls and the settings follow the store's rule for changing one tree.
        $manages = $tree !== null && $this->store->canManage($actor->id, $tree);
        $editable = $tree === null || ($manages && $tree->lockedBy($actor->id));
        $form = $this->forms->create(TreeType::class, $tree === null
            ? ['name' => '', 'sort_type' => TreeSorting::Manual->value, 'enabled' => false, 'revision' => '']
            : ['name' => $tree->name, 'sort_type' => $tree->sortType, 'enabled' => $tree->published, 'revision' => $tree->revision], [
                'existing' => $tree !== null,
                'action' => $tree === null ? $this->urls->generate('graph_tree_create') : $this->urls->generate('graph_tree_edit', ['id' => $tree->id]),
                'csrf_token_id' => $tree === null ? 'graph_tree_create' : 'graph_tree_edit',
                // Read-only until the actor holds the lock, as the legacy editor showed it; the store refuses a save regardless.
                'disabled' => !$editable && !$request->isMethod('POST'),
            ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($this->translator->trans('Unexpected fields were submitted.', [], 'tree')));
            }
            if ($form->isValid()) {
                $data = $form->getData();
                $saved = null;
                try {
                    $saved = $this->store->save(
                        $actor->id,
                        $tree?->id,
                        is_string($data['name'] ?? null) ? $data['name'] : '',
                        is_int($data['sort_type'] ?? null) ? $data['sort_type'] : 0,
                        ($data['enabled'] ?? false) === true,
                        $tree === null ? null : (is_string($data['revision'] ?? null) ? $data['revision'] : ''),
                    );
                    if ($saved->resort) {
                        $this->sorter->resort($saved->id);
                    }
                    return $this->responses->redirect($this->urls->generate('graph_tree_edit', ['id' => $saved->id, 'saved' => 1]));
                } catch (TreeAccessDenied $error) {
                    return $this->responses->denied($error);
                } catch (\InvalidArgumentException $error) {
                    $status = TreeResponses::refusalStatus($error);
                    $form->addError(new FormError($this->translator->trans($error->getMessage(), [], 'tree')));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($this->translator->trans($saved === null
                        ? 'Save outcome is uncertain. Reload before retrying.'
                        : 'The tree was saved, but its branches could not be sorted again.', [], 'tree')));
                }
            }
        }
        $flag = $request->query->all()['saved'] ?? null;
        return new Response($request->isMethod('HEAD') ? '' : $this->twig->render('graphing/tree_edit.html.twig', [
            'tree' => $tree,
            'form' => $form->createView(),
            'lock' => $manages ? $this->forms->createNamed('graph_tree_lock', TreeLockType::class)->createView() : null,
            'lockedByOther' => $tree !== null && $tree->locked && !$tree->lockedBy($actor->id),
            'editable' => $editable,
            'saved' => $flag === '1',
        ]), $status, TreeResponses::HEADERS);
    }
}
