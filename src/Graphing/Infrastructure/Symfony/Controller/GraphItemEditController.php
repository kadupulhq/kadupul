<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\GraphEditorGateway;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Domain\GraphItemEditorState;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphItemEditType;
use Kadupul\Graphing\Infrastructure\Symfony\ListQuery;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class GraphItemEditController
{
    private const string DOMAIN = 'graph';
    private const string UNAVAILABLE = 'Unable to load Graphs. Reload before retrying.';
    private const string NOT_FOUND = 'Graph item not found.';
    private const string GRAPH_NOT_FOUND = 'Graph not found.';
    private const string STALE = 'The Graph changed since you opened this page. Reload before retrying.';

    #[Route('/graphing/graphs/{id}/items/new', name: 'graph_item_create', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/graphing/graphs/{id}/items/{item}/edit', name: 'graph_item_edit', requirements: ['id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function edit(
        int $id,
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphEditorGateway $gateway,
        FormFactoryInterface $forms,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
        int $item = 0,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > GraphEdit::ID_MAX) {
            return $page->text(self::GRAPH_NOT_FOUND, 404);
        }
        if ($item > GraphEdit::ROW_ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }
        $query = $request->query->all();
        $hostFilter = ListQuery::filterId($query['host_id'] ?? '-1', GraphEdit::ID_MAX);
        $dtFilter = ListQuery::filterId($query['data_template_id'] ?? '-1', GraphEdit::ID_MAX);
        if ($hostFilter === null || $dtFilter === null) {
            return $page->text('Invalid Graph item request.', 400);
        }
        if ($request->isMethod('POST')) {
            $hostFilter = -1;
            $dtFilter = -1;
        }

        $state = $page->read(
            fn(): GraphItemEditorState => GraphItemEditorState::fromArray($gateway->findItem($actor->id, $id, $item, $hostFilter, $dtFilter)),
            missing: self::NOT_FOUND,
            also: self::GRAPH_NOT_FOUND,
        );
        if ($state instanceof Response) {
            return $state;
        }

        $actionUrl = $item === 0
            ? $urls->generate('graph_item_create', ['id' => $id])
            : $urls->generate('graph_item_edit', ['id' => $id, 'item' => $item]);
        $form = $forms->create(GraphItemEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $actionUrl,
        ]);
        $status = $page->edit($request, $form, function () use ($page, $form, $gateway, $actor, $id, $item, $state, $urls): Response|int {
            $data = $form->getData();
            $revision = $data['revision'] ?? null;
            if (!ConsolePage::isRevision($revision)) {
                $form->addError($page->error('Invalid Graph item request.'));

                return 422;
            }
            $gateway->saveItem($actor->id, $id, $item, $state->payload($data), $revision);

            return $page->redirect($urls->generate('graph_edit', ['id' => $id, 'saved' => 'item']));
        }, self::NOT_FOUND, self::STALE, also: self::GRAPH_NOT_FOUND);
        if ($status instanceof Response) {
            return $status;
        }

        return $page->html($request, fn(): string => $twig->render('graphing/graph_item_edit.html.twig', [
            'state' => $state,
            'form' => $form->createView(),
        ]), $status);
    }

    #[Route('/graphing/graphs/{id}/items/{item}/move/{direction}', name: 'graph_item_move', requirements: ['id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}', 'direction' => 'up|down'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function move(
        int $id,
        int $item,
        string $direction,
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphEditorGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        return $this->changeItem($page, $request, $csrf, 'graph_item_move', $urls, $id, $item, fn(string $revision) => $gateway->moveItem($actor->id, $id, $item, $direction, $revision));
    }

    #[Route('/graphing/graphs/{id}/items/{item}/remove', name: 'graph_item_remove', requirements: ['id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function remove(
        int $id,
        int $item,
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphEditorGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        return $this->changeItem($page, $request, $csrf, 'graph_item_remove', $urls, $id, $item, fn(string $revision) => $gateway->removeItem($actor->id, $id, $item, $revision));
    }

    #[Route('/graphing/graphs/items/data-sources', name: 'graph_item_data_sources', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function dataSources(
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphEditorGateway $gateway,
        TranslatorInterface $translator,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        $query = $request->query->all();
        $hostFilter = ListQuery::filterId($query['host_id'] ?? '-1', GraphEdit::ID_MAX);
        $dtFilter = ListQuery::filterId($query['data_template_id'] ?? '-1', GraphEdit::ID_MAX);
        $currentTask = ListQuery::optionalId($query['task_item_id'] ?? '0', GraphEdit::ROW_ID_MAX);
        $origTask = ListQuery::optionalId($query['_task_item_id'] ?? '0', GraphEdit::ROW_ID_MAX);
        if ($hostFilter === null || $dtFilter === null || $currentTask === null || $origTask === null) {
            return $page->text('Invalid Graph item request.', 400);
        }
        $options = $page->read(fn(): array => $gateway->itemDataSources($actor->id, $hostFilter, $dtFilter, $currentTask > 0 ? $currentTask : $origTask));
        if ($options instanceof Response) {
            return $options;
        }

        $selected = $currentTask > 0 ? $currentTask : $origTask;
        $html = '';
        foreach ($options as $opt) {
            $sel = $opt['id'] === $selected ? ' selected' : '';
            $html .= '<option value="' . $opt['id'] . '"' . $sel . '>' . htmlspecialchars($opt['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</option>\n";
        }

        return new Response($request->isMethod('HEAD') ? '' : $html, 200, ConsolePage::HEADERS + ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * A posted change to one item of an admitted Graph editor.
     *
     * @param \Closure(string): void $change takes the posted revision
     */
    private function changeItem(ConsolePage $page, Request $request, CsrfTokenManagerInterface $csrf, string $tokenId, UrlGeneratorInterface $urls, int $id, int $item, \Closure $change): Response
    {
        if ($id > GraphEdit::ID_MAX || $item > GraphEdit::ROW_ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }
        $revision = $page->postedRevision($request, $csrf, $tokenId);
        if ($revision === null) {
            return $page->text('Invalid Graph item request.', 422);
        }

        return $page->act(function () use ($page, $change, $revision, $urls, $id): Response {
            $change($revision);

            return $page->redirect($urls->generate('graph_edit', ['id' => $id]));
        }, self::NOT_FOUND, self::STALE);
    }

    private function page(TranslatorInterface $translator): ConsolePage
    {
        return new ConsolePage($translator, self::DOMAIN, self::UNAVAILABLE);
    }
}
