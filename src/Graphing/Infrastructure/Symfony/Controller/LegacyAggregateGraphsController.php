<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Domain\AggregateGraphEdit;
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
 * Compatibility endpoint behind the aggregate_graphs.php shim.
 */
final readonly class LegacyAggregateGraphsController
{
    private const string DOMAIN = 'aggregate_graph';
    private const array TABS = ['details', 'items', 'preview'];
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
        $page = new ConsolePage($translator, self::DOMAIN, 'Unable to load Aggregate Graphs. Reload before retrying.');
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }

        return $page->legacy(
            $request,
            static function (string $action, array $query) use ($page, $urls): ?Response {
                if ($action === '' || $action === 'list') {
                    return $page->redirect($urls->generate('aggregate_graph_list', self::listParams($query)), 302);
                }
                if ($action !== 'edit') {
                    return null;
                }
                $id = LegacyListLinks::id($query['id'] ?? '', AggregateGraphEdit::ID_MAX);
                if ($id < 1) {
                    throw new \InvalidArgumentException();
                }
                $params = ['id' => $id];
                if (is_string($query['tab'] ?? null) && in_array($query['tab'], self::TABS, true)) {
                    $params['tab'] = $query['tab'];
                }
                if (in_array($query['debug'] ?? null, ['0', '1'], true)) {
                    $params['debug'] = $query['debug'];
                }

                return $page->redirect($urls->generate('aggregate_graph_edit', $params), 302);
            },
            expired: 'This Aggregate Graph form has expired. Open Aggregate Graphs again and use the editor.',
            invalid: 'Invalid Aggregate Graph link.',
            unsupported: 'Open Aggregate Graphs and use their current forms.',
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
        return LegacyListParams::search($query, 'filter')
            + LegacyListParams::ids($query, ['template_id'], null)
            + LegacyListParams::view($query, self::SORTS);
    }
}
