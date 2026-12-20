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
 * Compatibility endpoint behind the graphs_items.php shim.
 */
final readonly class LegacyGraphItemsController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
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
        $action = $query['action'] ?? 'item_edit';
        if (!is_string($action)) {
            return $this->text('Invalid Graph item link.', 400, $translator);
        }

        try {
            if ($action === 'ajax_graph_items') {
                $params = [];
                foreach (['host_id', 'data_template_id'] as $k) {
                    if (is_string($query[$k] ?? null) && preg_match('/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $query[$k]) === 1 && (int) $query[$k] <= GraphEdit::ID_MAX) {
                        $params[$k] = $query[$k];
                    }
                }

                return new RedirectResponse($urls->generate('graph_item_data_sources', $params), 302, self::HEADERS);
            }
            if ($action === 'item_edit') {
                $graphId = LegacyListLinks::id($query['local_graph_id'] ?? '', GraphEdit::ID_MAX);
                if ($graphId < 1) {
                    return $this->text('Invalid Graph item link.', 400, $translator);
                }
                $itemId = array_key_exists('id', $query) && $query['id'] !== ''
                    ? LegacyListLinks::id($query['id'], GraphEdit::ROW_ID_MAX)
                    : 0;
                $params = ['id' => $graphId];
                if (is_string($query['host_id'] ?? null) && preg_match('/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $query['host_id']) === 1 && (int) $query['host_id'] <= GraphEdit::ID_MAX) {
                    $params['host_id'] = $query['host_id'];
                }
                if (is_string($query['data_template_id'] ?? null) && preg_match('/\A(?:-1|0|[1-9][0-9]{0,9})\z/', $query['data_template_id']) === 1 && (int) $query['data_template_id'] <= GraphEdit::ID_MAX) {
                    $params['data_template_id'] = $query['data_template_id'];
                }
                if ($itemId > 0) {
                    $params['item'] = $itemId;

                    return new RedirectResponse($urls->generate('graph_item_edit', $params), 302, self::HEADERS);
                }

                return new RedirectResponse($urls->generate('graph_item_create', $params), 302, self::HEADERS);
            }

            return $this->text('Open Graphs and use their current forms.', 405, $translator, ['Allow' => 'GET, HEAD']);
        } catch (\InvalidArgumentException) {
            return $this->text('Invalid Graph item link.', 400, $translator);
        }
    }

    /** @param array<string, string> $headers */
    private function text(string $message, int $status, TranslatorInterface $translator, array $headers = []): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS + $headers);
    }
}
