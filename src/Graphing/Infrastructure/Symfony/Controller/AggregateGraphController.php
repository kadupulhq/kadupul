<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateGraphEditorGateway;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Domain\AggregateGraphEdit;
use Kadupul\Graphing\Domain\AggregateGraphEditorState;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\Graphing\Infrastructure\Symfony\Form\AggregateGraphEditType;
use Kadupul\Graphing\Infrastructure\Symfony\ListQuery;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class AggregateGraphController
{
    private const string DOMAIN = 'aggregate_graph';
    private const array TABS = ['details', 'items', 'preview'];
    private const array LIST_SORTS = ['title_cache', 'local_graph_id', 'name', 'height'];
    private const array ITEM_SORTS = ['title_cache', 'local_graph_id', 'agg_graph_id', 'height'];
    private const string UNAVAILABLE = 'Unable to load Aggregate Graphs. Reload before retrying.';
    private const string NOT_FOUND = 'Aggregate Graph not found.';
    private const string STALE = 'The Aggregate Graph changed since you opened this page. Reload before retrying.';

    #[Route('/graphing/aggregates', name: 'aggregate_graph_list', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function list(
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        AggregateGraphEditorGateway $gateway,
        Environment $twig,
        TranslatorInterface $translator,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        $filters = self::parseListFilters($request->query->all());
        if ($filters === null) {
            return $page->text('Invalid list filters.', 400);
        }
        $records = $page->read(fn(): array => $gateway->list($actor->id, $filters));
        if ($records instanceof Response) {
            return $records;
        }

        return $page->html($request, fn(): string => $twig->render('graphing/aggregate_graph_list.html.twig', [
            'records' => $records['records'],
            'hasNext' => $records['has_next'],
            'templates' => $records['templates'],
            'filters' => $filters,
        ]));
    }

    #[Route('/graphing/aggregates/{id}/edit', name: 'aggregate_graph_edit', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function edit(
        int $id,
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        AggregateGraphEditorGateway $gateway,
        FormFactoryInterface $forms,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > AggregateGraphEdit::ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }
        $query = $request->query->all();
        $tab = $query['tab'] ?? 'details';
        if (!is_string($tab) || !in_array($tab, self::TABS, true)) {
            return $page->text('Invalid Aggregate Graph request.', 400);
        }
        if ($request->isMethod('POST') && $tab !== 'details') {
            return $page->text('Invalid Aggregate Graph request.', 405, headers: ['Allow' => 'GET, HEAD']);
        }
        $debugRaw = $query['debug'] ?? '0';
        if (!in_array($debugRaw, ['0', '1', 0, 1], true)) {
            return $page->text('Invalid Aggregate Graph request.', 400);
        }
        $debug = (string) $debugRaw === '1';

        $itemFilters = self::parseItemFilters($query);
        if ($itemFilters === null) {
            return $page->text('Invalid list filters.', 400);
        }

        $state = $page->read(
            fn(): AggregateGraphEditorState => AggregateGraphEditorState::fromArray($gateway->find($actor->id, $id, $tab, $itemFilters, $debug)),
            missing: self::NOT_FOUND,
            rejected: 400,
        );
        if ($state instanceof Response) {
            return $state;
        }

        $form = $forms->create(AggregateGraphEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $urls->generate('aggregate_graph_edit', ['id' => $id]),
            'csrf_token_id' => 'aggregate_graph_edit',
        ]);
        // A POST to another tab was refused above.
        $status = $tab !== 'details' ? 200 : $page->edit($request, $form, function () use ($page, $form, $gateway, $actor, $id, $state, $urls): Response|int {
            $data = $form->getData();
            try {
                $revision = is_string($data['revision'] ?? null) ? $data['revision'] : '';
                $saved = $gateway->save($actor->id, $id, $state->edit($data), $revision);
            } catch (AggregateTemplateRegenerationFailed) {
                $form->addError($page->error('The aggregate graph could not be regenerated, so nothing was saved. Try again.'));

                return 502;
            }

            return $page->redirect($urls->generate('aggregate_graph_edit', ['id' => $saved['id'], 'saved' => $saved['changed'] ? '1' : 'unchanged']));
        }, self::NOT_FOUND, self::STALE);
        if ($status instanceof Response) {
            return $status;
        }

        $savedFlag = $query['saved'] ?? null;

        return $page->html($request, fn(): string => $twig->render('graphing/aggregate_graph_edit.html.twig', [
            'state' => $state,
            'tab' => $tab,
            'debug' => $debug,
            'itemsFilters' => $itemFilters,
            'form' => $form->createView(),
            'saved' => in_array($savedFlag, ['1', 'unchanged'], true) ? $savedFlag : null,
        ]), $status);
    }

    private function page(TranslatorInterface $translator): ConsolePage
    {
        return new ConsolePage($translator, self::DOMAIN, self::UNAVAILABLE);
    }

    /**
     * @param array<mixed> $query
     * @return array{filter: string, template_id: int, rows: int, page: int, sort_column: string, sort_direction: string}|null
     */
    private static function parseListFilters(array $query): ?array
    {
        $filter = ListQuery::search($query['filter'] ?? '');
        $templateId = ListQuery::filterId($query['template_id'] ?? '-1', AggregateGraphEdit::ID_MAX);
        $view = ListQuery::view($query, self::LIST_SORTS, 'title_cache');

        return $filter === null || $templateId === null || $view === null ? null : ['filter' => $filter, 'template_id' => $templateId] + $view;
    }

    /**
     * @param array<mixed> $query
     * @return array{rfilter: string, matching: bool, rows: int, page: int, sort_column: string, sort_direction: string}|null
     */
    private static function parseItemFilters(array $query): ?array
    {
        $rfilter = ListQuery::pattern($query['rfilter'] ?? '');
        $matching = ListQuery::flag($query['matching'] ?? '1');
        $view = ListQuery::view($query, self::ITEM_SORTS, 'title_cache');

        return $rfilter === null || $matching === null || $view === null ? null : ['rfilter' => $rfilter, 'matching' => $matching] + $view;
    }
}
