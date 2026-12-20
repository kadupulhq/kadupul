<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataSourceEditorAccess;
use Kadupul\Graphing\Application\Port\DataSourceEditorGateway;
use Kadupul\Graphing\Application\Query\DataSourceAccessDenied;
use Kadupul\Graphing\Domain\DataSourceConflict;
use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Domain\DataSourceEditorState;
use Kadupul\Graphing\Domain\DataSourceNotFound;
use Kadupul\Graphing\Domain\DataSourceRejected;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataSourceEditType;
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

final readonly class DataSourceController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'data_source';
    private const array ROW_CHOICES = [10, 25, 50, 100];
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
        } catch (DataSourceAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DataSourceRejected $error) {
            return $this->text($error->getMessage(), 400, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/data_source_list.html.twig', [
            'header' => $page['header'],
            'canCreate' => $page['can_create'],
            'records' => $page['records'],
            'hasNext' => $page['has_next'],
            'sites' => $page['sites'],
            'devices' => $page['devices'],
            'templates' => $page['templates'],
            'profiles' => $page['profiles'],
            'filters' => $filters,
        ]), 200, self::HEADERS);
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
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataSourceEdit::ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $query = $request->query->all();
        $hostId = self::parseOptionalId($query['host_id'] ?? '0', DataSourceEdit::ID_MAX);
        $viewRrd = self::parseOptionalId($query['view_rrd'] ?? '0', DataSourceEdit::ROW_ID_MAX);
        $untemplatedRaw = $query['untemplated'] ?? $query['new'] ?? '0';
        $debugRaw = $query['debug'] ?? '0';
        $infoRaw = $query['info'] ?? '0';
        if ($hostId === null || $viewRrd === null
            || !in_array($untemplatedRaw, ['0', '1', 0, 1], true)
            || !in_array($debugRaw, ['0', '1', 0, 1], true)
            || !in_array($infoRaw, ['0', '1', 0, 1], true)) {
            return $this->text('Invalid Data Source request.', 400, $translator);
        }
        $untemplated = (string) $untemplatedRaw === '1';
        $debug = $id > 0 && (string) $debugRaw === '1';
        $info = $id > 0 && (string) $infoRaw === '1';

        try {
            $state = DataSourceEditorState::fromArray($gateway->find($actor->id, $id, $hostId, $viewRrd, $untemplated, $debug, $info));
        } catch (DataSourceAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DataSourceNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (DataSourceRejected $error) {
            return $this->text($error->getMessage(), 400, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        $actionParams = $id === 0
            ? array_filter(['host_id' => $hostId > 0 ? $hostId : null, 'untemplated' => $untemplated ? '1' : null], static fn(mixed $v): bool => $v !== null)
            : array_filter(['id' => $id, 'view_rrd' => $state->viewRrd > 0 ? $state->viewRrd : null], static fn(mixed $v): bool => $v !== null);

        $form = $forms->create(DataSourceEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $urls->generate($id === 0 ? 'data_source_create' : 'data_source_edit', $actionParams),
            'csrf_token_id' => $id === 0 ? 'data_source_create' : 'data_source_edit',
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
                    $form->addError(new FormError($translator->trans('Invalid Data Source request.', [], self::DOMAIN)));
                } else {
                    try {
                        $saved = $gateway->save($actor->id, $id, $state->edit($data), $revision);
                        if ($saved['untemplated_step']) {
                            return new RedirectResponse(
                                $urls->generate('data_source_create', array_filter(['host_id' => $saved['host_id'] > 0 ? $saved['host_id'] : null, 'untemplated' => '1'], static fn(mixed $v): bool => $v !== null)),
                                303,
                                self::HEADERS,
                            );
                        }

                        return new RedirectResponse(
                            $urls->generate('data_source_edit', ['id' => $saved['id'], 'saved' => $saved['changed'] ? '1' : 'unchanged']),
                            303,
                            self::HEADERS,
                        );
                    } catch (DataSourceAccessDenied $error) {
                        return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                    } catch (DataSourceRejected $error) {
                        TemplateEditorForm::target($form, $error->field)->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                    } catch (DataSourceConflict) {
                        $status = 409;
                        $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                    } catch (DataSourceNotFound) {
                        return $this->text(self::NOT_FOUND, 404, $translator);
                    } catch (\Throwable) {
                        $status = 502;
                        $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                    }
                }
            }
        }

        $savedFlag = $query['saved'] ?? null;

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/data_source_edit.html.twig', [
            'state' => $state,
            'debug' => $debug,
            'info' => $info,
            'form' => $form->createView(),
            'saved' => in_array($savedFlag, ['1', 'unchanged'], true) ? $savedFlag : null,
        ]), $status, self::HEADERS);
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
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataSourceEdit::ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        $revision = $post['revision'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('data_source_rrd_add', $token))
            || !is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
            return $this->text('Invalid Data Source request.', 422, $translator);
        }
        try {
            $rrdId = $gateway->addRrdItem($actor->id, $id, $revision);

            return new RedirectResponse($urls->generate('data_source_edit', ['id' => $id, 'view_rrd' => $rrdId]), 303, self::HEADERS);
        } catch (DataSourceAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DataSourceNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (DataSourceConflict) {
            return $this->text(self::STALE, 409, $translator);
        } catch (DataSourceRejected $error) {
            return $this->text($error->getMessage(), 422, $translator);
        } catch (\Throwable) {
            return $this->text('Action outcome is uncertain. Reload before retrying.', 502, $translator);
        }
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
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataSourceEdit::ID_MAX || $rrdId > DataSourceEdit::ROW_ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        $revision = $post['revision'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('data_source_rrd_remove', $token))
            || !is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
            return $this->text('Invalid Data Source request.', 422, $translator);
        }
        try {
            $gateway->removeRrdItem($actor->id, $id, $rrdId, $revision);

            return new RedirectResponse($urls->generate('data_source_edit', ['id' => $id]), 303, self::HEADERS);
        } catch (DataSourceAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DataSourceNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (DataSourceConflict) {
            return $this->text(self::STALE, 409, $translator);
        } catch (DataSourceRejected $error) {
            return $this->text($error->getMessage(), 422, $translator);
        } catch (\Throwable) {
            return $this->text('Action outcome is uncertain. Reload before retrying.', 502, $translator);
        }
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
        $actor = $this->authorize($console, $access, $translator);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($id > DataSourceEdit::ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }
        $post = $request->request->all();
        $token = $post['_token'] ?? null;
        $revision = $post['revision'] ?? null;
        $enableRaw = $post['enable'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('data_source_toggle', $token))
            || !is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1
            || !in_array($enableRaw, ['0', '1'], true)) {
            return $this->text('Invalid Data Source request.', 422, $translator);
        }
        try {
            $gateway->toggleActive($actor->id, $id, $enableRaw === '1', $revision);

            return new RedirectResponse($urls->generate('data_source_edit', ['id' => $id, 'saved' => '1']), 303, self::HEADERS);
        } catch (DataSourceAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (DataSourceNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (DataSourceConflict) {
            return $this->text(self::STALE, 409, $translator);
        } catch (\Throwable) {
            return $this->text('Action outcome is uncertain. Reload before retrying.', 502, $translator);
        }
    }

    private function authorize(ConsoleAccess $console, DataSourceEditorAccess $access, TranslatorInterface $translator): Actor|Response
    {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            return $access->authorize();
        } catch (DataSourceAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
    }

    /**
     * @param array<mixed> $query
     * @return array{site_id: int, host_id: int, template_id: int, profile: int, status: int, orphans: bool, rfilter: string, rows: int, page: int, sort_column: string, sort_direction: string}|null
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
        $templateId = self::parseFilterId($query['template_id'] ?? '-1');
        $profile = self::parseFilterId($query['profile'] ?? '-1');
        $status = self::parseFilterId($query['status'] ?? '-1');
        if ($siteId === null || $hostId === null || $templateId === null || $profile === null || $status === null
            || !in_array($status, [-1, 1, 2, 3], true)) {
            return null;
        }
        $orphansRaw = $query['orphans'] ?? '';
        if (!in_array($orphansRaw, ['', '0', '1', 'true', 'false', 'on'], true)) {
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
        $sortCol = $query['sort_column'] ?? 'name_cache';
        $sortDir = $query['sort_direction'] ?? 'ASC';
        if (!is_string($sortCol) || !in_array($sortCol, self::LIST_SORTS, true)
            || !is_string($sortDir) || !in_array($sortDir, ['ASC', 'DESC'], true)) {
            return null;
        }

        return [
            'site_id' => $siteId,
            'host_id' => $hostId,
            'template_id' => $templateId,
            'profile' => $profile,
            'status' => $status,
            'orphans' => in_array($orphansRaw, ['1', 'true', 'on'], true),
            'rfilter' => $rfilter,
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
        if (!is_string($raw) || preg_match('/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $raw) !== 1 || (int) $raw > DataSourceEdit::ID_MAX) {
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
