<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateTemplateEdit;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compatibility endpoint behind the aggregate_templates.php shim. It maps the old
 * list and editor links to the current routes and never replays a mutation: a
 * posted form gets 409 and a changing action given in the URL 405.
 */
final readonly class LegacyAggregateTemplatesController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'aggregate_template';
    private const array LIST_KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction', 'has_graphs'];
    /** The old list named its sortable columns by table prefix. */
    private const array SORT_ALIASES = ['pgt.name' => 'name', 'graphs.graphs' => 'graphs'];

    #[Route('/templates/aggregates/legacy', name: 'aggregate_template_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, AggregateTemplateEditorAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Aggregate Template. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }
        // Never replay a legacy mutation or interpret a serialized selection.
        if ($request->isMethod('POST')) {
            return $this->text('This Aggregate Template form has expired. Open Aggregate Templates again and use their current forms.', 409, $translator);
        }
        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return $this->text('Invalid Aggregate Template link.', 400, $translator);
        }
        try {
            return match ($action) {
                '', 'list' => new RedirectResponse($urls->generate('admin_aggregate_templates', LegacyListLinks::listQuery(ListScreen::AggregateTemplates, $query, self::LIST_KEYS, self::SORT_ALIASES)), 302, self::HEADERS),
                'edit' => $this->editor($urls, $query),
                default => $this->text('Open Aggregate Templates and use their current forms.', 405, $translator, ['Allow' => 'GET, HEAD']),
            };
        } catch (\InvalidArgumentException) {
            return $this->text('Invalid Aggregate Template link.', 400, $translator);
        }
    }

    /**
     * An old editor link: a template to edit, or a new template, which names its graph template once it has chosen one.
     *
     * @param array<mixed> $query
     * @throws \InvalidArgumentException for an id that is not an id of the column
     */
    private function editor(UrlGeneratorInterface $urls, array $query): Response
    {
        $id = LegacyListLinks::id($query['id'] ?? '', AggregateTemplateEdit::ID_MAX);
        if ($id > 0) {
            return new RedirectResponse($urls->generate('aggregate_template_edit', ['id' => $id]), 302, self::HEADERS);
        }
        $graphTemplate = LegacyListLinks::id($query['graph_template_id'] ?? '', AggregateTemplateEdit::ID_MAX);

        return new RedirectResponse($graphTemplate > 0 ? $urls->generate('aggregate_template_create_for', ['graphTemplateId' => $graphTemplate]) : $urls->generate('aggregate_template_create'), 302, self::HEADERS);
    }

    /** @param array<string, string> $extra */
    private function text(string $message, int $status, TranslatorInterface $translator, array $extra = []): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS + $extra);
    }
}
