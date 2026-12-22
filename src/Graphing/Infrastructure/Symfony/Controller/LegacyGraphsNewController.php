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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compatibility endpoint behind the graphs_new.php shim.
 */
final readonly class LegacyGraphsNewController
{
    private const string DOMAIN = 'graph';
    /** The row choices a link carries; -1 is the default and is left out. */
    private const array ROWS = ['10', '15', '20', '25', '30', '50', '100'];

    #[Route('/graphing/create/legacy', name: 'graph_creation_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_5')]
    public function __invoke(
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $page = new ConsolePage($translator, self::DOMAIN, 'Unable to load New Graphs. Reload before retrying.');
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }

        return $page->legacy(
            $request,
            static function (string $action, array $query) use ($page, $urls): ?Response {
                if ($action !== '') {
                    return null;
                }
                $params = [];
                if (!array_key_exists('clear', $query)) {
                    if (is_string($query['host_id'] ?? null) && preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $query['host_id']) === 1 && (int) $query['host_id'] <= GraphEdit::ID_MAX) {
                        $params['host_id'] = $query['host_id'];
                    }
                    if (is_string($query['graph_type'] ?? null) && preg_match('/\A(?:-2|-1|[1-9][0-9]{0,9})\z/', $query['graph_type']) === 1 && (int) $query['graph_type'] <= GraphEdit::ID_MAX) {
                        $params['graph_type'] = $query['graph_type'];
                    }
                    $params += LegacyListParams::search($query, 'filter') + LegacyListParams::oneOf($query, 'rows', self::ROWS);
                }

                return $page->redirect($urls->generate('graph_creation', $params), 302);
            },
            expired: 'This New Graphs form has expired. Open New Graphs again and use the form.',
            invalid: 'Invalid New Graphs link.',
            unsupported: 'Open New Graphs and use its current form.',
        );
    }
}
