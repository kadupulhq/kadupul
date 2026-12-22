<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataSourceEditorAccess;
use Kadupul\Graphing\Application\Port\DataSourceEditorGateway;
use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Domain\DataSourceEditorState;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataSourceEditType;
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

final readonly class DataSourceController
{
    private const string DOMAIN = 'data_source';
    private const array LIST_SORTS = ['name_cache', 'local_data_id', 'active', 'data_template_name'];
    private const string UNAVAILABLE = 'Unable to load Data Sources. Reload before retrying.';
    private const string NOT_FOUND = 'Data Source not found.';
    private const string STALE = 'The Data Source changed since you opened this page. Reload before retrying.';

    #[Route('/graphing/data-sources', name: 'data_source_list', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD'])]
    #[IsGranted('KADUPUL_REALM_3')]
    public function list(
        Request $request,
        ConsoleAccess $console,
        DataSourceEditorAccess $access,
        DataSourceEditorGateway $gateway,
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

        return $page->html($request, fn(): string => $twig->render('graphing/data_source_list.html.twig', [
            'header' => $records['header'],
            'canCreate' => $records['can_create'],
            'records' => $records['records'],
            'hasNext' => $records['has_next'],
            'sites' => $records['sites'],
            'devices' => $records['devices'],
            'templates' => $records['templates'],
            'profiles' => $records['profiles'],
            'filters' => $filters,
        ]));
    }

    #[Route('/graphing/data-sources/new', name: 'data_source_create', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/graphing/data-sources/{id}/edit', name: 'data_source_edit', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_3')]
    public function edit(
        Request $request,
        ConsoleAccess $console,
        DataSourceEditorAccess $access,
        DataSourceEditorGateway $gateway,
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
        if ($id > DataSourceEdit::ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }
        $query = $request->query->all();
        $hostId = ListQuery::optionalId($query['host_id'] ?? '0', DataSourceEdit::ID_MAX);
        $viewRrd = ListQuery::optionalId($query['view_rrd'] ?? '0', DataSourceEdit::ROW_ID_MAX);
        $untemplatedRaw = $query['untemplated'] ?? $query['new'] ?? '0';
        $debugRaw = $query['debug'] ?? '0';
        $infoRaw = $query['info'] ?? '0';
        if ($hostId === null || $viewRrd === null
            || !in_array($untemplatedRaw, ['0', '1', 0, 1], true)
            || !in_array($debugRaw, ['0', '1', 0, 1], true)
            || !in_array($infoRaw, ['0', '1', 0, 1], true)) {
            return $page->text('Invalid Data Source request.', 400);
        }
        $untemplated = (string) $untemplatedRaw === '1';
        $debug = $id > 0 && (string) $debugRaw === '1';
        $info = $id > 0 && (string) $infoRaw === '1';

        $state = $page->read(
            fn(): DataSourceEditorState => DataSourceEditorState::fromArray($gateway->find($actor->id, $id, $hostId, $viewRrd, $untemplated, $debug, $info)),
            missing: self::NOT_FOUND,
            rejected: 400,
        );
        if ($state instanceof Response) {
            return $state;
        }

        $actionParams = $id === 0
            ? array_filter(['host_id' => $hostId > 0 ? $hostId : null, 'untemplated' => $untemplated ? '1' : null], static fn(mixed $v): bool => $v !== null)
            : array_filter(['id' => $id, 'view_rrd' => $state->viewRrd > 0 ? $state->viewRrd : null], static fn(mixed $v): bool => $v !== null);

        $form = $forms->create(DataSourceEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $urls->generate($id === 0 ? 'data_source_create' : 'data_source_edit', $actionParams),
            'csrf_token_id' => $id === 0 ? 'data_source_create' : 'data_source_edit',
        ]);
        $status = $page->edit($request, $form, function () use ($page, $form, $gateway, $actor, $id, $state, $urls): Response|int {
            $data = $form->getData();
            $revision = is_string($data['revision'] ?? null) ? $data['revision'] : '';
            if ($id > 0 && !ConsolePage::isRevision($revision)) {
                $form->addError($page->error('Invalid Data Source request.'));

                return 422;
            }
            $saved = $gateway->save($actor->id, $id, $state->edit($data), $revision);

            return $page->redirect($saved['untemplated_step']
                ? $urls->generate('data_source_create', array_filter(['host_id' => $saved['host_id'] > 0 ? $saved['host_id'] : null, 'untemplated' => '1'], static fn(mixed $v): bool => $v !== null))
                : $urls->generate('data_source_edit', ['id' => $saved['id'], 'saved' => $saved['changed'] ? '1' : 'unchanged']));
        }, self::NOT_FOUND, self::STALE);
        if ($status instanceof Response) {
            return $status;
        }

        $savedFlag = $query['saved'] ?? null;

        return $page->html($request, fn(): string => $twig->render('graphing/data_source_edit.html.twig', [
            'state' => $state,
            'debug' => $debug,
            'info' => $info,
            'form' => $form->createView(),
            'saved' => in_array($savedFlag, ['1', 'unchanged'], true) ? $savedFlag : null,
        ]), $status);
    }

    #[Route('/graphing/data-sources/{id}/rrd/add', name: 'data_source_rrd_add', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_3')]
    public function addRrd(
        int $id,
        Request $request,
        ConsoleAccess $console,
        DataSourceEditorAccess $access,
        DataSourceEditorGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataSourceEdit::ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }
        $revision = $page->postedRevision($request, $csrf, 'data_source_rrd_add');
        if ($revision === null) {
            return $page->text('Invalid Data Source request.', 422);
        }

        return $page->act(function () use ($page, $gateway, $actor, $id, $revision, $urls): Response {
            $rrdId = $gateway->addRrdItem($actor->id, $id, $revision);

            return $page->redirect($urls->generate('data_source_edit', ['id' => $id, 'view_rrd' => $rrdId]));
        }, self::NOT_FOUND, self::STALE, rejected: 422);
    }

    #[Route('/graphing/data-sources/{id}/rrd/{rrdId}/remove', name: 'data_source_rrd_remove', requirements: ['id' => '[1-9][0-9]{0,9}', 'rrdId' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_3')]
    public function removeRrd(
        int $id,
        int $rrdId,
        Request $request,
        ConsoleAccess $console,
        DataSourceEditorAccess $access,
        DataSourceEditorGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataSourceEdit::ID_MAX || $rrdId > DataSourceEdit::ROW_ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }
        $revision = $page->postedRevision($request, $csrf, 'data_source_rrd_remove');
        if ($revision === null) {
            return $page->text('Invalid Data Source request.', 422);
        }

        return $page->act(function () use ($page, $gateway, $actor, $id, $rrdId, $revision, $urls): Response {
            $gateway->removeRrdItem($actor->id, $id, $rrdId, $revision);

            return $page->redirect($urls->generate('data_source_edit', ['id' => $id]));
        }, self::NOT_FOUND, self::STALE, rejected: 422);
    }

    #[Route('/graphing/data-sources/{id}/toggle', name: 'data_source_toggle', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_3')]
    public function toggle(
        int $id,
        Request $request,
        ConsoleAccess $console,
        DataSourceEditorAccess $access,
        DataSourceEditorGateway $gateway,
        CsrfTokenManagerInterface $csrf,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataSourceEdit::ID_MAX) {
            return $page->text(self::NOT_FOUND, 404);
        }
        $revision = $page->postedRevision($request, $csrf, 'data_source_toggle');
        $enable = $request->request->all()['enable'] ?? null;
        if ($revision === null || !in_array($enable, ['0', '1'], true)) {
            return $page->text('Invalid Data Source request.', 422);
        }

        return $page->act(function () use ($page, $gateway, $actor, $id, $enable, $revision, $urls): Response {
            $gateway->toggleActive($actor->id, $id, $enable === '1', $revision);

            return $page->redirect($urls->generate('data_source_edit', ['id' => $id, 'saved' => '1']));
        }, self::NOT_FOUND, self::STALE);
    }

    private function page(TranslatorInterface $translator): ConsolePage
    {
        return new ConsolePage($translator, self::DOMAIN, self::UNAVAILABLE);
    }

    /**
     * @param array<mixed> $query
     * @return array{site_id: int, host_id: int, template_id: int, profile: int, status: int, orphans: bool, rfilter: string, rows: int, page: int, sort_column: string, sort_direction: string}|null
     */
    private static function parseListFilters(array $query): ?array
    {
        $rfilter = ListQuery::pattern($query['rfilter'] ?? '');
        $siteId = ListQuery::filterId($query['site_id'] ?? '-1', DataSourceEdit::ID_MAX);
        $hostId = ListQuery::filterId($query['host_id'] ?? '-1', DataSourceEdit::ID_MAX);
        $templateId = ListQuery::filterId($query['template_id'] ?? '-1', DataSourceEdit::ID_MAX);
        $profile = ListQuery::filterId($query['profile'] ?? '-1', DataSourceEdit::ID_MAX);
        $status = ListQuery::filterId($query['status'] ?? '-1', DataSourceEdit::ID_MAX);
        $orphans = ListQuery::flag($query['orphans'] ?? '');
        $view = ListQuery::view($query, self::LIST_SORTS, 'name_cache');
        if ($rfilter === null || $siteId === null || $hostId === null || $templateId === null || $profile === null
            || !in_array($status, [-1, 1, 2, 3], true) || $orphans === null || $view === null) {
            return null;
        }

        return [
            'site_id' => $siteId,
            'host_id' => $hostId,
            'template_id' => $templateId,
            'profile' => $profile,
            'status' => $status,
            'orphans' => $orphans,
            'rfilter' => $rfilter,
        ] + $view;
    }
}
