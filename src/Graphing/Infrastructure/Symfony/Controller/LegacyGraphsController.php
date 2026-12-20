<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphEdit;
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
 * Compatibility endpoint behind the graphs.php shim.
 */
final readonly class LegacyGraphsController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph';
    private const array ROWS = ['10', '25', '50', '100'];
    private const array SORTS = ['title_cache', 'local_graph_id', 'graph_source', 'source_name', 'height'];

    #[Route('/management/graphs/legacy', name: 'graph_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function __invoke(
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load Graphs. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }
        if ($request->isMethod('POST')) {
            return $this->text('This Graph form has expired. Open Graphs again and use the editor.', 409, $translator);
        }

        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return $this->text('Invalid Graph link.', 400, $translator);
        }

        try {
            if ($action === '' || $action === 'list') {
                return new RedirectResponse($urls->generate('graph_list', self::listParams($query)), 302, self::HEADERS);
            }
            if (in_array($action, ['graph_edit', 'item', 'lock', 'unlock'], true)) {
                $id = array_key_exists('id', $query) && $query['id'] !== '' ? LegacyListLinks::id($query['id'], GraphEdit::ID_MAX) : 0;
                if ($id === 0) {
                    $params = [];
                    if (is_string($query['host_id'] ?? null) && preg_match('/\A[1-9][0-9]{0,9}\z/', $query['host_id']) === 1 && (int) $query['host_id'] <= GraphEdit::ID_MAX) {
                        $params['host_id'] = $query['host_id'];
                    }
                    if (in_array($query['new'] ?? null, ['1', 1], true)) {
                        $params['untemplated'] = '1';
                    }

                    return new RedirectResponse($urls->generate('graph_create', $params), 302, self::HEADERS);
                }
                $params = ['id' => $id];
                if ($action === 'lock') {
                    $params['locked'] = '1';
                }
                if (in_array($query['debug'] ?? null, ['0', '1'], true)) {
                    $params['debug'] = $query['debug'];
                }

                return new RedirectResponse($urls->generate('graph_edit', $params), 302, self::HEADERS);
            }
            if ($action === 'item_edit') {
                $graphId = LegacyListLinks::id($query['id'] ?? '', GraphEdit::ID_MAX);
                if ($graphId < 1) {
                    return $this->text('Invalid Graph link.', 400, $translator);
                }
                $itemId = array_key_exists('graph_template_item_id', $query) && $query['graph_template_item_id'] !== ''
                    ? LegacyListLinks::id($query['graph_template_item_id'], GraphEdit::ROW_ID_MAX)
                    : 0;

                return new RedirectResponse(
                    $itemId > 0
                        ? $urls->generate('graph_item_edit', ['id' => $graphId, 'item' => $itemId])
                        : $urls->generate('graph_item_create', ['id' => $graphId]),
                    302,
                    self::HEADERS,
                );
            }

            return $this->text('Open Graphs and use their current forms.', 405, $translator, ['Allow' => 'GET, HEAD']);
        } catch (\InvalidArgumentException) {
            return $this->text('Invalid Graph link.', 400, $translator);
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
        foreach (['site_id', 'host_id'] as $key) {
            if (is_string($query[$key] ?? null) && preg_match('/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $query[$key]) === 1 && $query[$key] !== '-1' && (int) $query[$key] <= GraphEdit::ID_MAX) {
                $params[$key] = $query[$key];
            }
        }
        if (is_string($query['template_id'] ?? null) && preg_match('/\A(?:cg_[1-9][0-9]{0,9}|dq_[1-9][0-9]{0,9}|0|[1-9][0-9]{0,9})\z/', $query['template_id']) === 1) {
            $params['template_id'] = $query['template_id'];
        }
        if (is_string($query['source'] ?? null) && in_array($query['source'], ['0', '1', '2'], true)) {
            $params['source'] = $query['source'];
        }
        if (in_array($query['orphans'] ?? null, ['1', 'true', 'on'], true)) {
            $params['orphans'] = '1';
        }
        if (is_string($query['rfilter'] ?? null) && $query['rfilter'] !== '' && !str_contains($query['rfilter'], "\0") && mb_strlen($query['rfilter'], 'UTF-8') <= 255) {
            $params['rfilter'] = $query['rfilter'];
        }
        if (is_string($query['local_graph_ids'] ?? null) && preg_match('/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*\z/', $query['local_graph_ids']) === 1) {
            $params['local_graph_ids'] = $query['local_graph_ids'];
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
