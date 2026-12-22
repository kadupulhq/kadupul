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
use Kadupul\Graphing\Domain\GraphEditorState;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphEditType;
use Kadupul\Graphing\Infrastructure\Symfony\ListQuery;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class GraphController
{
    private const string DOMAIN = 'graph';
    private const array LIST_SORTS = ['title_cache', 'local_graph_id', 'graph_source', 'source_name', 'height'];
    private const string UNAVAILABLE = 'Unable to load Graphs. Reload before retrying.';
    private const string NOT_FOUND = 'Graph not found.';
    private const string STALE = 'The Graph changed since you opened this page. Reload before retrying.';

    #[Route('/graphing/graphs', name: 'graph_list', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function list(
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphEditorGateway $gateway,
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
        $records = $page->read(fn(): array => $gateway->list($actor->id, $filters), rejected: 400);
        if ($records instanceof Response) {
            return $records;
        }

        return $page->html($request, fn(): string => $twig->render('graphing/graph_list.html.twig', [
            'header' => $records['header'],
            'canCreate' => $records['can_create'],
            'records' => $records['records'],
            'hasNext' => $records['has_next'],
            'sites' => $records['sites'],
            'devices' => $records['devices'],
            'templates' => $records['templates'],
            'trees' => $records['trees'],
            'filters' => $filters,
        ]));
    }

    #[Route('/graphing/graphs/new', name: 'graph_create', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/graphing/graphs/{id}/edit', name: 'graph_edit', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function edit(
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphEditorGateway $gateway,
        FormFactoryInterface $forms,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
        int $id = 0,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > GraphEdit::ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }
        $query = $request->query->all();
        $hostId = ListQuery::optionalId($query['host_id'] ?? '0', GraphEdit::ID_MAX);
        $untemplatedRaw = $query['untemplated'] ?? $query['new'] ?? '0';
        $lockedRaw = $query['locked'] ?? '0';
        $debugRaw = $query['debug'] ?? '0';
        if ($hostId === null
            || !in_array($untemplatedRaw, ['0', '1', 0, 1], true)
            || !in_array($lockedRaw, ['0', '1', 0, 1], true)
            || !in_array($debugRaw, ['0', '1', 0, 1], true)) {
            return $page->text('Invalid Graph request.', 400);
        }
        $untemplated = (string) $untemplatedRaw === '1';
        $locked = $id > 0 && (string) $lockedRaw === '1';
        $debug = $id > 0 && (string) $debugRaw === '1';

        $state = $page->read(
            fn(): GraphEditorState => GraphEditorState::fromArray($gateway->find($actor->id, $id, $hostId, $untemplated, $locked, $debug)),
            missing: self::NOT_FOUND,
            rejected: 400,
        );
        if ($state instanceof Response) {
            return $state;
        }

        if ($request->isMethod('POST') && $state->locked) {
            return $page->text('Unlock the Graph before editing.', 409);
        }

        $actionParams = $id === 0
            ? array_filter(['host_id' => $hostId > 0 ? $hostId : null, 'untemplated' => $untemplated ? '1' : null], static fn(mixed $v): bool => $v !== null)
            : ['id' => $id];

        $form = $forms->create(GraphEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $urls->generate($id === 0 ? 'graph_create' : 'graph_edit', $actionParams),
            'csrf_token_id' => $id === 0 ? 'graph_create' : 'graph_edit',
        ]);
        $status = $page->edit($request, $form, function () use ($page, $form, $gateway, $actor, $id, $state, $urls): Response|int {
            $data = $form->getData();
            $revision = is_string($data['revision'] ?? null) ? $data['revision'] : '';
            if ($id > 0 && !ConsolePage::isRevision($revision)) {
                $form->addError($page->error('Invalid Graph request.'));

                return 422;
            }
            $saved = $gateway->save($actor->id, $id, $state->edit($data), $revision);

            return $page->redirect($saved['untemplated_step']
                ? $urls->generate('graph_create', array_filter(['host_id' => $saved['host_id'] > 0 ? $saved['host_id'] : null, 'untemplated' => '1'], static fn(mixed $v): bool => $v !== null))
                : $urls->generate('graph_edit', ['id' => $saved['id'], 'saved' => $saved['changed'] ? '1' : 'unchanged']));
        }, self::NOT_FOUND, self::STALE);
        if ($status instanceof Response) {
            return $status;
        }

        $savedFlag = $query['saved'] ?? null;

        return $page->html($request, fn(): string => $twig->render('graphing/graph_edit.html.twig', [
            'state' => $state,
            'debug' => $debug,
            'form' => $form->createView(),
            'saved' => in_array($savedFlag, ['1', 'unchanged', 'item'], true) ? $savedFlag : null,
        ]), $status);
    }

    #[Route('/graphing/graphs/{id}/lock', name: 'graph_lock', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function lock(
        int $id,
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > GraphEdit::ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }
        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        $locked = $post['locked'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('graph_lock', $token))
            || !in_array($locked, ['0', '1'], true)) {
            return $page->text('Invalid Graph request.', 422);
        }

        return $page->redirect($urls->generate('graph_edit', array_filter(['id' => $id, 'locked' => $locked === '1' ? '1' : null], static fn(mixed $v): bool => $v !== null)));
    }

    private function page(TranslatorInterface $translator): ConsolePage
    {
        return new ConsolePage($translator, self::DOMAIN, self::UNAVAILABLE);
    }

    /**
     * @param array<mixed> $query
     * @return array{site_id: int, host_id: int, template_id: string, source: int, orphans: bool, rfilter: string, local_graph_ids: string, rows: int, page: int, sort_column: string, sort_direction: string}|null
     */
    private static function parseListFilters(array $query): ?array
    {
        $rfilter = ListQuery::pattern($query['rfilter'] ?? '');
        $siteId = ListQuery::filterId($query['site_id'] ?? '-1', GraphEdit::ID_MAX);
        $hostId = ListQuery::filterId($query['host_id'] ?? '-1', GraphEdit::ID_MAX);
        $source = ListQuery::filterId($query['source'] ?? '-1', GraphEdit::ID_MAX);
        $orphans = ListQuery::flag($query['orphans'] ?? '');
        $view = ListQuery::view($query, self::LIST_SORTS, 'title_cache');
        if ($rfilter === null || $siteId === null || $hostId === null || !in_array($source, [-1, 0, 1, 2], true) || $orphans === null || $view === null) {
            return null;
        }
        $templateRaw = $query['template_id'] ?? '-1';
        if (is_int($templateRaw)) {
            $templateRaw = (string) $templateRaw;
        }
        if (!is_string($templateRaw) || preg_match('/\A(?:cg_[1-9][0-9]{0,9}|dq_[1-9][0-9]{0,9}|-1|0|[1-9][0-9]{0,9})\z/', $templateRaw) !== 1) {
            return null;
        }
        $localIds = $query['local_graph_ids'] ?? '';
        if (!is_string($localIds) || ($localIds !== '' && preg_match('/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*\z/', $localIds) !== 1)) {
            return null;
        }

        return [
            'site_id' => $siteId,
            'host_id' => $hostId,
            'template_id' => $templateRaw,
            'source' => $source,
            'orphans' => $orphans,
            'rfilter' => $rfilter,
            'local_graph_ids' => $localIds,
        ] + $view;
    }
}
