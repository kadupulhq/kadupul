<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compatibility endpoint behind the graph_templates_items.php shim.
 * Maps legacy GET links to the Symfony Graph Template and Graph Template Item editors
 * and refuses all POST requests with 409 Conflict.
 */
final readonly class LegacyGraphTemplateItemsController
{
    private const string DOMAIN = 'graph_template';
    private const array AJAX_KEYS = ['data_template_id', 'task_item_id', '_task_item_id'];

    #[Route('/templates/graphs/items/legacy', name: 'graph_template_item_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_10')]
    public function __invoke(Request $request, ConsoleAccess $console, GraphTemplateAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $page = new ConsolePage($translator, self::DOMAIN, 'Unable to load the Graph Template. Reload before retrying.');
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }

        return $page->legacy(
            $request,
            fn(string $action, array $query): ?Response => match ($action) {
                '', 'item_edit' => $this->itemEdit($page, $urls, $query),
                'item' => $this->templateEdit($page, $urls, $query),
                'ajax_data_sources' => $this->ajaxDataSources($page, $urls, $query),
                'save', 'item_remove', 'item_moveup', 'item_movedown' => null,
                default => throw new \InvalidArgumentException(),
            },
            expired: 'This Graph Template form has expired. Open Graph Templates again and use the editor.',
            invalid: 'Invalid Graph Template item request.',
            unsupported: 'Open Graph Templates and use their current forms.',
            default: 'item_edit',
        );
    }

    /** @param array<mixed> $query */
    private function itemEdit(ConsolePage $page, UrlGeneratorInterface $urls, array $query): Response
    {
        $templateId = LegacyListLinks::id($query['graph_template_id'] ?? '', GraphTemplateSelection::ID_MAX);
        if ($templateId < 1) {
            throw new \InvalidArgumentException();
        }
        $itemId = LegacyListLinks::id($query['id'] ?? '', GraphTemplateEdit::ROW_ID_MAX);
        $params = ['id' => $templateId];
        if ($itemId > 0) {
            $params['item'] = $itemId;
        }
        if (array_key_exists('data_template_id', $query)) {
            $params['data_template_id'] = LegacyListLinks::id($query['data_template_id'], GraphTemplateSelection::ID_MAX);
        }
        $route = $itemId > 0 ? 'graph_template_item_edit' : 'graph_template_item_create';

        return $page->redirect($urls->generate($route, $params), 302);
    }

    /** @param array<mixed> $query */
    private function templateEdit(ConsolePage $page, UrlGeneratorInterface $urls, array $query): Response
    {
        $templateId = LegacyListLinks::id($query['graph_template_id'] ?? ($query['id'] ?? ''), GraphTemplateSelection::ID_MAX);
        if ($templateId < 1) {
            throw new \InvalidArgumentException();
        }

        return $page->redirect($urls->generate('graph_template_edit', ['id' => $templateId]), 302);
    }

    /** @param array<mixed> $query */
    private function ajaxDataSources(ConsolePage $page, UrlGeneratorInterface $urls, array $query): Response
    {
        $params = [];
        foreach (self::AJAX_KEYS as $key) {
            if (array_key_exists($key, $query)) {
                if (!is_string($query[$key])) {
                    throw new \InvalidArgumentException();
                }
                $params[$key] = $query[$key];
            }
        }

        return $page->redirect($urls->generate('graph_template_item_data_sources', $params), 302);
    }
}
