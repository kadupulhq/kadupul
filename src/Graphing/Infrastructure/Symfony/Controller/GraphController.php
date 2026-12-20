<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\GraphEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphConflict;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Domain\GraphEditorState;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphEditType;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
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
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph';
    private const array ROW_CHOICES = [10, 25, 50, 100];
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
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        $filters = self::parseListFilters($request->query->all());
        if ($filters === null) {
            return $this->text('Invalid list filters.', 400, $translator);
        }
        try {
            $page = $gateway->list($actor->id, $filters);
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (GraphRejected $error) {
            return $this->text($error->getMessage(), 400, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/graph_list.html.twig', [
            'header' => $page['header'],
            'canCreate' => $page['can_create'],
            'records' => $page['records'],
            'hasNext' => $page['has_next'],
            'sites' => $page['sites'],
            'devices' => $page['devices'],
            'templates' => $page['templates'],
            'trees' => $page['trees'],
            'filters' => $filters,
        ]), 200, self::HEADERS);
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
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > GraphEdit::ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $query = $request->query->all();
        $hostId = self::parseOptionalId($query['host_id'] ?? '0', GraphEdit::ID_MAX);
        $untemplatedRaw = $query['untemplated'] ?? $query['new'] ?? '0';
        $lockedRaw = $query['locked'] ?? '0';
        $debugRaw = $query['debug'] ?? '0';
        if ($hostId === null
            || !in_array($untemplatedRaw, ['0', '1', 0, 1], true)
            || !in_array($lockedRaw, ['0', '1', 0, 1], true)
            || !in_array($debugRaw, ['0', '1', 0, 1], true)) {
            return $this->text('Invalid Graph request.', 400, $translator);
        }
        $untemplated = (string) $untemplatedRaw === '1';
        $locked = $id > 0 && (string) $lockedRaw === '1';
        $debug = $id > 0 && (string) $debugRaw === '1';

        try {
            $state = GraphEditorState::fromArray($gateway->find($actor->id, $id, $hostId, $untemplated, $locked, $debug));
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (GraphNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (GraphRejected $error) {
            return $this->text($error->getMessage(), 400, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        if ($request->isMethod('POST') && $state->locked) {
            return $this->text('Unlock the Graph before editing.', 409, $translator);
        }

        $actionParams = $id === 0
            ? array_filter(['host_id' => $hostId > 0 ? $hostId : null, 'untemplated' => $untemplated ? '1' : null], static fn(mixed $v): bool => $v !== null)
            : ['id' => $id];

        $form = $forms->create(GraphEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $urls->generate($id === 0 ? 'graph_create' : 'graph_edit', $actionParams),
            'csrf_token_id' => $id === 0 ? 'graph_create' : 'graph_edit',
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($form->isSubmitted()) {
            if (TemplateEditorForm::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                $data = $form->getData();
                $revision = is_string($data['revision'] ?? null) ? $data['revision'] : '';
                if ($id > 0 && preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
                    $form->addError(new FormError($translator->trans('Invalid Graph request.', [], self::DOMAIN)));
                } else {
                    try {
                        $saved = $gateway->save($actor->id, $id, $state->edit($data), $revision);
                        if ($saved['untemplated_step']) {
                            return new RedirectResponse(
                                $urls->generate('graph_create', array_filter(['host_id' => $saved['host_id'] > 0 ? $saved['host_id'] : null, 'untemplated' => '1'], static fn(mixed $v): bool => $v !== null)),
                                303,
                                self::HEADERS,
                            );
                        }

                        return new RedirectResponse(
                            $urls->generate('graph_edit', ['id' => $saved['id'], 'saved' => $saved['changed'] ? '1' : 'unchanged']),
                            303,
                            self::HEADERS,
                        );
                    } catch (AggregateTemplateAccessDenied $error) {
                        return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                    } catch (GraphRejected $error) {
                        TemplateEditorForm::target($form, $error->field)->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                    } catch (GraphConflict) {
                        $status = 409;
                        $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                    } catch (GraphNotFound) {
                        return $this->text(self::NOT_FOUND, 404, $translator);
                    } catch (\Throwable) {
                        $status = 502;
                        $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                    }
                }
            }
        }

        $savedFlag = $query['saved'] ?? null;

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/graph_edit.html.twig', [
            'state' => $state,
            'debug' => $debug,
            'form' => $form->createView(),
            'saved' => in_array($savedFlag, ['1', 'unchanged', 'item'], true) ? $savedFlag : null,
        ]), $status, self::HEADERS);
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
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > GraphEdit::ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        $locked = $post['locked'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('graph_lock', $token))
            || !in_array($locked, ['0', '1'], true)) {
            return $this->text('Invalid Graph request.', 422, $translator);
        }

        return new RedirectResponse(
            $urls->generate('graph_edit', array_filter(['id' => $id, 'locked' => $locked === '1' ? '1' : null], static fn(mixed $v): bool => $v !== null)),
            303,
            self::HEADERS,
        );
    }

    private function authorize(ConsoleAccess $console, AggregateTemplateEditorAccess $access, TranslatorInterface $translator): Actor|Response
    {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            return $access->authorize();
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
    }

    /**
     * @param array<mixed> $query
     * @return array{site_id: int, host_id: int, template_id: string, source: int, orphans: bool, rfilter: string, local_graph_ids: string, rows: int, page: int, sort_column: string, sort_direction: string}|null
     */
    private static function parseListFilters(array $query): ?array
    {
        $rfilter = $query['rfilter'] ?? '';
        if (!is_string($rfilter) || str_contains($rfilter, "\0") || !mb_check_encoding($rfilter, 'UTF-8') || mb_strlen($rfilter, 'UTF-8') > 255) {
            return null;
        }
        if ($rfilter !== '' && @preg_match('/' . str_replace('/', '\/', $rfilter) . '/', '') === false) {
            return null;
        }
        $siteId = self::parseFilterId($query['site_id'] ?? '-1');
        $hostId = self::parseFilterId($query['host_id'] ?? '-1');
        $source = self::parseFilterId($query['source'] ?? '-1');
        if ($siteId === null || $hostId === null || $source === null || !in_array($source, [-1, 0, 1, 2], true)) {
            return null;
        }
        $templateRaw = $query['template_id'] ?? '-1';
        if (is_int($templateRaw)) {
            $templateRaw = (string) $templateRaw;
        }
        if (!is_string($templateRaw) || preg_match('/\A(?:cg_[1-9][0-9]{0,9}|dq_[1-9][0-9]{0,9}|-1|0|[1-9][0-9]{0,9})\z/', $templateRaw) !== 1) {
            return null;
        }
        $orphansRaw = $query['orphans'] ?? '';
        if (!in_array($orphansRaw, ['', '0', '1', 'true', 'false', 'on'], true)) {
            return null;
        }
        $localIds = $query['local_graph_ids'] ?? '';
        if (!is_string($localIds) || ($localIds !== '' && preg_match('/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*\z/', $localIds) !== 1)) {
            return null;
        }
        $rows = self::parsePositiveInt($query['rows'] ?? '25', 100);
        if ($rows === null || !in_array($rows, self::ROW_CHOICES, true)) {
            return null;
        }
        $page = self::parsePositiveInt($query['page'] ?? '1', 99999);
        if ($page === null) {
            return null;
        }
        $sortCol = $query['sort_column'] ?? 'title_cache';
        $sortDir = $query['sort_direction'] ?? 'ASC';
        if (!is_string($sortCol) || !in_array($sortCol, self::LIST_SORTS, true)
            || !is_string($sortDir) || !in_array($sortDir, ['ASC', 'DESC'], true)) {
            return null;
        }

        return [
            'site_id' => $siteId,
            'host_id' => $hostId,
            'template_id' => $templateRaw,
            'source' => $source,
            'orphans' => in_array($orphansRaw, ['1', 'true', 'on'], true),
            'rfilter' => $rfilter,
            'local_graph_ids' => $localIds,
            'rows' => $rows,
            'page' => $page,
            'sort_column' => $sortCol,
            'sort_direction' => $sortDir,
        ];
    }

    private static function parseFilterId(mixed $raw): ?int
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        }
        if (!is_string($raw) || preg_match('/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $raw) !== 1 || (int) $raw > GraphEdit::ID_MAX) {
            return null;
        }

        return (int) $raw;
    }

    private static function parseOptionalId(mixed $raw, int $max): ?int
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        }
        if (!is_string($raw) || preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $raw) !== 1 || (int) $raw > $max) {
            return null;
        }

        return (int) $raw;
    }

    private static function parsePositiveInt(mixed $raw, int $max): ?int
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        }
        if (!is_string($raw) || preg_match('/\A[1-9][0-9]{0,5}\z/', $raw) !== 1) {
            return null;
        }
        $val = (int) $raw;

        return $val >= 1 && $val <= $max ? $val : null;
    }

    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }

    private function text(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }
}
