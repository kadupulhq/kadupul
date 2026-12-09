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
use Kadupul\Graphing\Infrastructure\Symfony\Form\TreeLockType;
use Kadupul\Graphing\Infrastructure\Symfony\TreeResponses;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Edit Tree and Finish Editing Tree: take or release the lock, then return to the editor. */
final readonly class TreeLockController
{
    #[Route('/graphing/trees/{id}/{operation}', name: 'graph_tree_lock', requirements: ['id' => '[1-9][0-9]{0,4}', 'operation' => 'lock|unlock'], methods: ['POST'])]
    public function __invoke(int $id, string $operation, Request $request, ConsoleAccess $console, TreeAccess $access, TreeStore $store, FormFactoryInterface $forms, UrlGeneratorInterface $urls, TranslatorInterface $translator, TreeResponses $responses): Response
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
        try {
            $form = $forms->createNamed('graph_tree_lock', TreeLockType::class);
            $form->handleRequest($request);
            if (!$form->isSubmitted() || !$form->isValid()) {
                return $responses->text('The form could not be verified. Reload it and try again.', 422);
            }
            $operation === 'lock' ? $store->lock($actor->id, $id) : $store->unlock($actor->id, $id);
            return $responses->redirect($urls->generate('graph_tree_edit', ['id' => $id]));
        } catch (TreeAccessDenied $error) {
            return $responses->denied($error);
        } catch (\InvalidArgumentException $error) {
            return $responses->text($error->getMessage(), TreeResponses::refusalStatus($error));
        } catch (\Throwable) {
            return $responses->text('Lock outcome is uncertain. Reload before retrying.', 502);
        }
    }
}
