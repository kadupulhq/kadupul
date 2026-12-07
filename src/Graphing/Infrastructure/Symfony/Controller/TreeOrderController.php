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
use Kadupul\Graphing\Infrastructure\Symfony\Form\TreeOrderType;
use Kadupul\Graphing\Infrastructure\Symfony\TreeResponses;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The tree list's Order arrows and the Sort Trees Ascending and Descending buttons. */
final readonly class TreeOrderController
{
    public function __construct(
        private TreeStore $store,
        private FormFactoryInterface $forms,
        private UrlGeneratorInterface $urls,
        private TreeResponses $responses,
    ) {}

    #[Route('/graphing/trees/{id}/move/{direction}', name: 'graph_tree_move', requirements: ['id' => '[1-9][0-9]{0,4}', 'direction' => 'up|down'], methods: ['POST'])]
    public function move(int $id, string $direction, Request $request, ConsoleAccess $console, TreeAccess $access, TranslatorInterface $translator): Response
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
        return $this->change($request, function (mixed $sequence) use ($actor, $id, $direction): void {
            if (!is_string($sequence) || preg_match('/\A[0-9]{1,10}\z/D', $sequence) !== 1) {
                throw new \InvalidArgumentException('Invalid tree order.');
            }
            $this->store->move($actor->id, $id, $direction === 'up' ? -1 : 1, (int) $sequence);
        });
    }

    #[Route('/graphing/trees/sort/{direction}', name: 'graph_tree_sort', requirements: ['direction' => 'asc|desc'], methods: ['POST'])]
    public function sort(string $direction, Request $request, ConsoleAccess $console, TreeAccess $access, TranslatorInterface $translator): Response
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
        return $this->change($request, function () use ($actor, $direction): void {
            $this->store->sortByName($actor->id, $direction === 'desc');
        });
    }

    /** @param \Closure(mixed): void $change receives the submitted list position */
    private function change(Request $request, \Closure $change): Response
    {
        try {
            $form = $this->forms->createNamed('graph_tree_order', TreeOrderType::class);
            $form->handleRequest($request);
            if (!$form->isSubmitted() || !$form->isValid()) {
                return $this->responses->text('The form could not be verified. Reload it and try again.', 422);
            }
            $change($form->get('sequence')->getData());
            // Back to the list in display order, where the arrows are shown.
            return $this->responses->redirect($this->urls->generate('admin_trees', ['sort_column' => 'sequence', 'sort_direction' => 'ASC']));
        } catch (TreeAccessDenied $error) {
            return $this->responses->denied($error);
        } catch (\InvalidArgumentException $error) {
            return $this->responses->text($error->getMessage(), TreeResponses::refusalStatus($error));
        } catch (\Throwable) {
            return $this->responses->text('Move outcome is uncertain. Reload before retrying.', 502);
        }
    }
}
