<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateGraphEdit;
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
 * Compatibility endpoint behind the aggregate_graphs.php shim.
 */
final readonly class LegacyAggregateGraphsController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'aggregate_graph';
    private const array TABS = ['details', 'items', 'preview'];
    private const array ROWS = ['10', '25', '50', '100'];
    private const array SORTS = ['title_cache', 'local_graph_id', 'name', 'height'];

    #[Route('/management/aggregate-graphs/legacy', name: 'aggregate_graph_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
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
            return new Response($translator->trans('Unable to load Aggregate Graphs. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }
        if ($request->isMethod('POST')) {
            return $this->text('This Aggregate Graph form has expired. Open Aggregate Graphs again and use the editor.', 409, $translator);
        }

        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return $this->text('Invalid Aggregate Graph link.', 400, $translator);
        }

        try {
            if ($action === '' || $action === 'list') {
                return new RedirectResponse($urls->generate('aggregate_graph_list', self::listParams($query)), 302, self::HEADERS);
            }
            if ($action === 'edit') {
                $id = LegacyListLinks::id($query['id'] ?? '', AggregateGraphEdit::ID_MAX);
                if ($id < 1) {
                    return $this->text('Invalid Aggregate Graph link.', 400, $translator);
                }
                $params = ['id' => $id];
                if (is_string($query['tab'] ?? null) && in_array($query['tab'], self::TABS, true)) {
                    $params['tab'] = $query['tab'];
                }
                if (in_array($query['debug'] ?? null, ['0', '1'], true)) {
                    $params['debug'] = $query['debug'];
                }

                return new RedirectResponse($urls->generate('aggregate_graph_edit', $params), 302, self::HEADERS);
            }

            return $this->text('Open Aggregate Graphs and use their current forms.', 405, $translator, ['Allow' => 'GET, HEAD']);
        } catch (\InvalidArgumentException) {
            return $this->text('Invalid Aggregate Graph link.', 400, $translator);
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
        if (is_string($query['filter'] ?? null) && $query['filter'] !== '' && !str_contains($query['filter'], "\0") && mb_strlen($query['filter'], 'UTF-8') <= 255) {
            $params['filter'] = $query['filter'];
        }
        if (is_string($query['template_id'] ?? null) && preg_match('/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $query['template_id']) === 1 && $query['template_id'] !== '-1') {
            $params['template_id'] = $query['template_id'];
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

    /** @param array<string, string> $extra */
    private function text(string $message, int $status, TranslatorInterface $translator, array $extra = []): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS + $extra);
    }
}
