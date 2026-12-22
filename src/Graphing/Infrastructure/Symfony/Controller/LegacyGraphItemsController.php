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
 * Compatibility endpoint behind the graphs_items.php shim.
 */
final readonly class LegacyGraphItemsController
{
    private const string DOMAIN = 'graph';

    #[Route('/management/graphs/items/legacy', name: 'graph_items_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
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
                if ($action === 'ajax_graph_items') {
                    return $page->redirect($urls->generate('graph_item_data_sources', LegacyListParams::filters($query, ['host_id', 'data_template_id'], GraphEdit::ID_MAX)), 302);
                }
                if ($action !== 'item_edit') {
                    return null;
                }
                $graphId = LegacyListLinks::id($query['local_graph_id'] ?? '', GraphEdit::ID_MAX);
                if ($graphId < 1) {
                    throw new \InvalidArgumentException();
                }
                $itemId = array_key_exists('id', $query) && $query['id'] !== ''
                    ? LegacyListLinks::id($query['id'], GraphEdit::ROW_ID_MAX)
                    : 0;
                $params = ['id' => $graphId] + LegacyListParams::filters($query, ['host_id', 'data_template_id'], GraphEdit::ID_MAX);
                if ($itemId > 0) {
                    $params['item'] = $itemId;

                    return $page->redirect($urls->generate('graph_item_edit', $params), 302);
                }

                return $page->redirect($urls->generate('graph_item_create', $params), 302);
            },
            expired: 'This Graph form has expired. Open Graphs again and use the editor.',
            invalid: 'Invalid Graph item link.',
            unsupported: 'Open Graphs and use their current forms.',
            default: 'item_edit',
        );
    }
}
