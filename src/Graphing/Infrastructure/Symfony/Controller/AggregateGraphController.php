<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateGraphEditorGateway;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateGraphEdit;
use Kadupul\Graphing\Domain\AggregateGraphEditorState;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Infrastructure\Symfony\Form\AggregateGraphEditType;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class AggregateGraphController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'aggregate_graph';
    private const array TABS = ['details', 'items', 'preview'];
    private const array ROW_CHOICES = [10, 25, 50, 100];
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
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/aggregate_graph_list.html.twig', [
            'records' => $page['records'],
            'hasNext' => $page['has_next'],
            'templates' => $page['templates'],
            'filters' => $filters,
        ]), 200, self::HEADERS);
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
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > AggregateGraphEdit::ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $query = $request->query->all();
        $tab = $query['tab'] ?? 'details';
        if (!is_string($tab) || !in_array($tab, self::TABS, true)) {
            return $this->text('Invalid Aggregate Graph request.', 400, $translator);
        }
        if ($request->isMethod('POST') && $tab !== 'details') {
            return new Response($translator->trans('Invalid Aggregate Graph request.', [], self::DOMAIN), 405, self::HEADERS + ['Allow' => 'GET, HEAD']);
        }
        $debugRaw = $query['debug'] ?? '0';
        if (!in_array($debugRaw, ['0', '1', 0, 1], true)) {
            return $this->text('Invalid Aggregate Graph request.', 400, $translator);
        }
        $debug = (string) $debugRaw === '1';

        $itemFilters = self::parseItemFilters($query);
        if ($itemFilters === null) {
            return $this->text('Invalid list filters.', 400, $translator);
        }

        try {
            $state = AggregateGraphEditorState::fromArray($gateway->find($actor->id, $id, $tab, $itemFilters, $debug));
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (AggregateTemplateNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        $form = $forms->create(AggregateGraphEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $urls->generate('aggregate_graph_edit', ['id' => $id]),
            'csrf_token_id' => 'aggregate_graph_edit',
        ]);
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($tab === 'details') {
            $form->handleRequest($request);
            if ($form->isSubmitted()) {
                if (TemplateEditorForm::hasExtraData($form)) {
                    $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
                }
                if ($form->isValid()) {
                    $data = $form->getData();
                    try {
                        $revision = is_string($data['revision'] ?? null) ? $data['revision'] : '';
                        $saved = $gateway->save($actor->id, $id, $state->edit($data), $revision);

                        return new RedirectResponse(
                            $urls->generate('aggregate_graph_edit', ['id' => $saved['id'], 'saved' => $saved['changed'] ? '1' : 'unchanged']),
                            303,
                            self::HEADERS,
                        );
                    } catch (AggregateTemplateAccessDenied $error) {
                        return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                    } catch (AggregateTemplateRejected $error) {
                        TemplateEditorForm::target($form, $error->field)->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                    } catch (AggregateTemplateConflict) {
                        $status = 409;
                        $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                    } catch (AggregateTemplateNotFound) {
                        return $this->text(self::NOT_FOUND, 404, $translator);
                    } catch (AggregateTemplateRegenerationFailed) {
                        $status = 502;
                        $form->addError(new FormError($translator->trans('The aggregate graph could not be regenerated, so nothing was saved. Try again.', [], self::DOMAIN)));
                    } catch (\Throwable) {
                        $status = 502;
                        $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                    }
                }
            }
        }

        $savedFlag = $query['saved'] ?? null;

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/aggregate_graph_edit.html.twig', [
            'state' => $state,
            'tab' => $tab,
            'debug' => $debug,
            'itemsFilters' => $itemFilters,
            'form' => $form->createView(),
            'saved' => in_array($savedFlag, ['1', 'unchanged'], true) ? $savedFlag : null,
        ]), $status, self::HEADERS);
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
     * @return array{filter: string, template_id: int, rows: int, page: int, sort_column: string, sort_direction: string}|null
     */
    private static function parseListFilters(array $query): ?array
    {
        $filter = $query['filter'] ?? '';
        if (!is_string($filter) || str_contains($filter, "\0") || !mb_check_encoding($filter, 'UTF-8') || mb_strlen($filter, 'UTF-8') > 255) {
            return null;
        }
        $templateRaw = $query['template_id'] ?? '-1';
        if (is_int($templateRaw)) {
            $templateRaw = (string) $templateRaw;
        }
        if (!is_string($templateRaw) || preg_match('/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $templateRaw) !== 1 || (int) $templateRaw > AggregateGraphEdit::ID_MAX) {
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
            'filter' => $filter,
            'template_id' => (int) $templateRaw,
            'rows' => $rows,
            'page' => $page,
            'sort_column' => $sortCol,
            'sort_direction' => $sortDir,
        ];
    }

    /**
     * @param array<mixed> $query
     * @return array{rfilter: string, matching: bool, rows: int, page: int, sort_column: string, sort_direction: string}|null
     */
    private static function parseItemFilters(array $query): ?array
    {
        $rfilter = $query['rfilter'] ?? '';
        if (!is_string($rfilter) || str_contains($rfilter, "\0") || !mb_check_encoding($rfilter, 'UTF-8') || mb_strlen($rfilter, 'UTF-8') > 255) {
            return null;
        }
        $matchingRaw = $query['matching'] ?? '1';
        if (!in_array($matchingRaw, ['0', '1', 'true', 'false', 'on', ''], true)) {
            return null;
        }
        $matching = in_array($matchingRaw, ['1', 'true', 'on'], true);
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
        if (!is_string($sortCol) || !in_array($sortCol, self::ITEM_SORTS, true)
            || !is_string($sortDir) || !in_array($sortDir, ['ASC', 'DESC'], true)) {
            return null;
        }

        return [
            'rfilter' => $rfilter,
            'matching' => $matching,
            'rows' => $rows,
            'page' => $page,
            'sort_column' => $sortCol,
            'sort_direction' => $sortDir,
        ];
    }

    private static function parsePositiveInt(mixed $raw, int $max): ?int
    {
        if (is_int($raw)) {
            return $raw >= 1 && $raw <= $max ? $raw : null;
        }
        if (!is_string($raw) || preg_match('/\A[1-9][0-9]{0,8}\z/', $raw) !== 1) {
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
