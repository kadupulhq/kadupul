<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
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
 * Compatibility endpoint behind the graph_templates_items.php shim.
 * Maps legacy GET links to the Symfony Graph Template and Graph Template Item editors
 * and refuses all POST requests with 409 Conflict.
 */
final readonly class LegacyGraphTemplateItemsController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph_template';
    private const array AJAX_KEYS = ['data_template_id', 'task_item_id', '_task_item_id'];

    #[Route('/templates/graphs/items/legacy', name: 'graph_template_item_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_10')]
    public function __invoke(Request $request, ConsoleAccess $console, GraphTemplateAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (GraphTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Graph Template. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }
        if ($request->isMethod('POST')) {
            return $this->text('This Graph Template form has expired. Open Graph Templates again and use the editor.', 409, $translator);
        }
        $query = $request->query->all();
        $action = $query['action'] ?? 'item_edit';
        if (!is_string($action)) {
            return $this->text('Invalid Graph Template item request.', 400, $translator);
        }
        try {
            return match ($action) {
                '', 'item_edit' => $this->itemEdit($urls, $query),
                'item' => $this->templateEdit($urls, $query),
                'ajax_data_sources' => $this->ajaxDataSources($urls, $query),
                'save', 'item_remove', 'item_moveup', 'item_movedown' => $this->text('Open Graph Templates and use their current forms.', 405, $translator, ['Allow' => 'GET, HEAD']),
                default => throw new \InvalidArgumentException(),
            };
        } catch (\InvalidArgumentException) {
            return $this->text('Invalid Graph Template item request.', 400, $translator);
        }
    }

    /** @param array<mixed> $query */
    private function itemEdit(UrlGeneratorInterface $urls, array $query): Response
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

        return new RedirectResponse($urls->generate($route, $params), 302, self::HEADERS);
    }

    /** @param array<mixed> $query */
    private function templateEdit(UrlGeneratorInterface $urls, array $query): Response
    {
        $templateId = LegacyListLinks::id($query['graph_template_id'] ?? ($query['id'] ?? ''), GraphTemplateSelection::ID_MAX);
        if ($templateId < 1) {
            throw new \InvalidArgumentException();
        }

        return new RedirectResponse($urls->generate('graph_template_edit', ['id' => $templateId]), 302, self::HEADERS);
    }

    /** @param array<mixed> $query */
    private function ajaxDataSources(UrlGeneratorInterface $urls, array $query): Response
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

        return new RedirectResponse($urls->generate('graph_template_item_data_sources', $params), 302, self::HEADERS);
    }

    /** @param array<string, string> $extra */
    private function text(string $message, int $status, TranslatorInterface $translator, array $extra = []): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS + $extra);
    }
}
