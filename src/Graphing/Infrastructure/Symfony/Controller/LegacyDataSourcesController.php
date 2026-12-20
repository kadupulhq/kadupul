<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataSourceEditorAccess;
use Kadupul\Graphing\Application\Query\DataSourceAccessDenied;
use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compatibility endpoint behind the data_sources.php shim.
 */
final readonly class LegacyDataSourcesController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'data_source';
    private const array ROWS = ['10', '25', '50', '100'];
    private const array SORTS = ['name_cache', 'local_data_id', 'active', 'data_template_name'];

    #[Route('/management/data-sources/legacy', name: 'data_source_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_3')]
    public function __invoke(
        Request $request,
        ConsoleAccess $console,
        DataSourceEditorAccess $access,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (DataSourceAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load Data Sources. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }
        if ($request->isMethod('POST')) {
            return $this->text('This Data Source form has expired. Open Data Sources again and use the editor.', 409, $translator);
        }

        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return $this->text('Invalid Data Source link.', 400, $translator);
        }

        try {
            if ($action === '' || $action === 'list') {
                return new RedirectResponse($urls->generate('data_source_list', self::listParams($query)), 302, self::HEADERS);
            }
            if ($action === 'ds_edit' || $action === 'data_edit') {
                $id = array_key_exists('id', $query) && $query['id'] !== '' ? LegacyListLinks::id($query['id'], DataSourceEdit::ID_MAX) : 0;
                if ($id === 0) {
                    $params = [];
                    if (is_string($query['host_id'] ?? null) && preg_match('/\A[1-9][0-9]{0,9}\z/', $query['host_id']) === 1 && (int) $query['host_id'] <= DataSourceEdit::ID_MAX) {
                        $params['host_id'] = $query['host_id'];
                    }
                    if (in_array($query['new'] ?? null, ['1', 1], true)) {
                        $params['untemplated'] = '1';
                    }

                    return new RedirectResponse($urls->generate('data_source_create', $params), 302, self::HEADERS);
                }

                $params = ['id' => $id];
                if (is_string($query['view_rrd'] ?? null) && preg_match('/\A[1-9][0-9]{0,9}\z/', $query['view_rrd']) === 1 && (int) $query['view_rrd'] <= DataSourceEdit::ROW_ID_MAX) {
                    $params['view_rrd'] = $query['view_rrd'];
                }
                if (in_array($query['debug'] ?? null, ['0', '1'], true)) {
                    $params['debug'] = $query['debug'];
                }
                if (in_array($query['info'] ?? null, ['0', '1'], true)) {
                    $params['info'] = $query['info'];
                }

                return new RedirectResponse($urls->generate('data_source_edit', $params), 302, self::HEADERS);
            }

            return $this->text('Open Data Sources and use their current forms.', 405, $translator, ['Allow' => 'GET, HEAD']);
        } catch (\InvalidArgumentException) {
            return $this->text('Invalid Data Source link.', 400, $translator);
        }
    }

    /**
     * @param array<mixed> $query
     * @return array<string, string>
     */
    private static function listParams(array $query): array
    {
        if (array_key_exists('clear', $query)) {
            return [];
        }
        $params = [];
        foreach (['site_id', 'host_id', 'template_id', 'profile'] as $key) {
            if (is_string($query[$key] ?? null) && preg_match('/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $query[$key]) === 1 && $query[$key] !== '-1' && (int) $query[$key] <= DataSourceEdit::ID_MAX) {
                $params[$key] = $query[$key];
            }
        }
        if (is_string($query['status'] ?? null) && in_array($query['status'], ['1', '2', '3'], true)) {
            $params['status'] = $query['status'];
        }
        if (in_array($query['orphans'] ?? null, ['1', 'true', 'on'], true)) {
            $params['orphans'] = '1';
        }
        if (is_string($query['rfilter'] ?? null) && $query['rfilter'] !== '' && !str_contains($query['rfilter'], "\0") && mb_strlen($query['rfilter'], 'UTF-8') <= 255) {
            $params['rfilter'] = $query['rfilter'];
        }
        if (is_string($query['rows'] ?? null) && in_array($query['rows'], self::ROWS, true)) {
            $params['rows'] = $query['rows'];
        }
        if (is_string($query['page'] ?? null) && preg_match('/\A[1-9][0-9]{0,4}\z/', $query['page']) === 1 && $query['page'] !== '1') {
            $params['page'] = $query['page'];
        }
        if (is_string($query['sort_column'] ?? null) && in_array($query['sort_column'], self::SORTS, true)) {
            $params['sort_column'] = $query['sort_column'];
        }
        if (is_string($query['sort_direction'] ?? null) && in_array($query['sort_direction'], ['ASC', 'DESC'], true)) {
            $params['sort_direction'] = $query['sort_direction'];
        }

        return $params;
    }

    /** @param array<string, string> $headers */
    private function text(string $message, int $status, TranslatorInterface $translator, array $headers = []): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS + $headers);
    }
}
