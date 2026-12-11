<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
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
 * Compatibility endpoint behind the graph_templates.php shim. It maps the old list, editor
 * and graph item input links to the current routes and never replays a mutation: a posted
 * form gets 409 and a changing action given in the URL 405. The graph item editor
 * (graph_templates_items.php) is not forwarded; it is its own page.
 */
final readonly class LegacyGraphTemplatesController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph_template';
    private const array LIST_KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction', 'has_graphs'];
    /** The old list named its sortable columns by table prefix or column. */
    private const array SORT_ALIASES = ['gt.id' => 'id', 'image_format_id' => 'image_format'];
    /** The old links to a graph item input name only these; the input routes validate them. */
    private const array INPUT_KEYS = ['action', 'graph_template_id', 'id'];

    #[Route('/templates/graphs/legacy', name: 'graph_template_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, GraphTemplateAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (GraphTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Graph Template. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }
        // Never replay a legacy mutation or interpret a serialized selection.
        if ($request->isMethod('POST')) {
            return $this->text('This Graph Template form has expired. Open Graph Templates again and use the editor.', 409, $translator);
        }
        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return $this->text('Invalid Graph Template link.', 400, $translator);
        }
        try {
            return match ($action) {
                '', 'list' => new RedirectResponse($urls->generate('admin_graph_templates', LegacyListLinks::listQuery(ListScreen::GraphTemplates, $query, self::LIST_KEYS, self::SORT_ALIASES)), 302, self::HEADERS),
                'template_edit' => $this->editor($urls, $query),
                'input_edit', 'input_remove' => $this->input($urls, $query),
                default => $this->text('Open Graph Templates and use their current forms.', 405, $translator, ['Allow' => 'GET, HEAD']),
            };
        } catch (\InvalidArgumentException) {
            return $this->text('Invalid Graph Template link.', 400, $translator);
        }
    }

    /**
     * An old editor link: a template to edit, or a new one when it names none.
     *
     * @param array<mixed> $query
     * @throws \InvalidArgumentException for an id that is not an id of the column
     */
    private function editor(UrlGeneratorInterface $urls, array $query): Response
    {
        $id = LegacyListLinks::id($query['id'] ?? '', GraphTemplateSelection::ID_MAX);

        return new RedirectResponse($id > 0 ? $urls->generate('graph_template_edit', ['id' => $id]) : $urls->generate('graph_template_create'), 302, self::HEADERS);
    }

    /**
     * An old graph item input link, which graph_templates_inputs.php forwards: only the parameters it reads
     * are carried over, and the route it lands on validates them.
     *
     * @param array<mixed> $query
     */
    private function input(UrlGeneratorInterface $urls, array $query): Response
    {
        return new RedirectResponse($urls->generate('graph_template_input_legacy', array_intersect_key($query, array_flip(self::INPUT_KEYS))), 302, self::HEADERS);
    }

    /** @param array<string, string> $extra */
    private function text(string $message, int $status, TranslatorInterface $translator, array $extra = []): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS + $extra);
    }
}
