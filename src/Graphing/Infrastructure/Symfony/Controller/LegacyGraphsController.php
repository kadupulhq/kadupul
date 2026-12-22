<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\Graphing\Infrastructure\Symfony\LegacyListParams;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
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
    private const string DOMAIN = 'graph';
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
        $page = new ConsolePage($translator, self::DOMAIN, 'Unable to load Graphs. Reload before retrying.');
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }

        return $page->legacy(
            $request,
            static function (string $action, array $query) use ($page, $urls): ?Response {
                if ($action === '' || $action === 'list') {
                    return $page->redirect($urls->generate('graph_list', self::listParams($query)), 302);
                }
                if (in_array($action, ['graph_edit', 'item', 'lock', 'unlock'], true)) {
                    $id = array_key_exists('id', $query) && $query['id'] !== '' ? LegacyListLinks::id($query['id'], GraphEdit::ID_MAX) : 0;
                    if ($id === 0) {
                        $params = LegacyListParams::newRecord($query, GraphEdit::ID_MAX);

                        return $page->redirect($urls->generate('graph_create', $params), 302);
                    }
                    $params = ['id' => $id] + (['lock' => ['locked' => '1'], 'unlock' => ['locked' => '0']][$action] ?? []) + LegacyListParams::oneOf($query, 'debug', ['0', '1']);

                    return $page->redirect($urls->generate('graph_edit', $params), 302);
                }
                if ($action !== 'item_edit') {
                    return null;
                }
                $graphId = LegacyListLinks::id($query['id'] ?? '', GraphEdit::ID_MAX);
                if ($graphId < 1) {
                    throw new \InvalidArgumentException();
                }
                $itemId = array_key_exists('graph_template_item_id', $query) && $query['graph_template_item_id'] !== ''
                    ? LegacyListLinks::id($query['graph_template_item_id'], GraphEdit::ROW_ID_MAX)
                    : 0;

                return $page->redirect($itemId > 0
                    ? $urls->generate('graph_item_edit', ['id' => $graphId, 'item' => $itemId])
                    : $urls->generate('graph_item_create', ['id' => $graphId]), 302);
            },
            expired: 'This Graph form has expired. Open Graphs again and use the editor.',
            invalid: 'Invalid Graph link.',
            unsupported: 'Open Graphs and use their current forms.',
        );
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
        $params = LegacyListParams::ids($query, ['site_id', 'host_id'], GraphEdit::ID_MAX);
        if (is_string($query['template_id'] ?? null) && preg_match('/\A(?:cg_[1-9][0-9]{0,9}|dq_[1-9][0-9]{0,9}|0|[1-9][0-9]{0,9})\z/', $query['template_id']) === 1) {
            $params['template_id'] = $query['template_id'];
        }
        $params += LegacyListParams::oneOf($query, 'source', ['0', '1', '2'])
            + LegacyListParams::orphans($query)
            + LegacyListParams::pattern($query, 'rfilter');
        if (is_string($query['local_graph_ids'] ?? null) && preg_match('/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*\z/', $query['local_graph_ids']) === 1) {
            $params['local_graph_ids'] = $query['local_graph_ids'];
        }

        return $params + LegacyListParams::view($query, self::SORTS);
    }
}
