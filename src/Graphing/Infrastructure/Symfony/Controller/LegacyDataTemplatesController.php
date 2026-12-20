<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataTemplateAccess;
use Kadupul\Graphing\Application\Query\DataTemplateAccessDenied;
use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compatibility endpoint behind the data_templates.php shim.
 */
final readonly class LegacyDataTemplatesController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'data_template';
    private const array LIST_KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction'];
    private const array SORT_ALIASES = ['dt.id' => 'id', 'data_input_name' => 'data_input_method'];

    #[Route('/templates/data-sources/legacy', name: 'data_template_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_11')]
    public function __invoke(Request $request, ConsoleAccess $console, DataTemplateAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $access->authorize();
        } catch (DataTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Data Template. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }
        if ($request->isMethod('POST')) {
            return $this->text('This Data Template form has expired. Open Data Templates again and use the editor.', 409, $translator);
        }
        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if (!is_string($action)) {
            return $this->text('Invalid Data Template link.', 400, $translator);
        }
        try {
            return match ($action) {
                '', 'list' => new RedirectResponse($urls->generate('admin_data_templates', LegacyListLinks::listQuery(ListScreen::DataTemplates, $query, self::LIST_KEYS, self::SORT_ALIASES)), 302, self::HEADERS),
                'template_edit' => $this->editor($urls, $query),
                default => $this->text('Open Data Templates and use their current forms.', 405, $translator, ['Allow' => 'GET, HEAD']),
            };
        } catch (\InvalidArgumentException) {
            return $this->text('Invalid Data Template link.', 400, $translator);
        }
    }

    /** @param array<mixed> $query */
    private function editor(UrlGeneratorInterface $urls, array $query): Response
    {
        $id = LegacyListLinks::id($query['id'] ?? '', DataTemplateSelection::ID_MAX);
        if ($id === 0) {
            return new RedirectResponse($urls->generate('data_template_create'), 302, self::HEADERS);
        }
        $params = ['id' => $id];
        if (array_key_exists('view_rrd', $query) && $query['view_rrd'] !== '') {
            $viewRrd = LegacyListLinks::id($query['view_rrd'], DataTemplateEdit::ROW_ID_MAX);
            if ($viewRrd > 0) {
                $params['view_rrd'] = $viewRrd;
            }
        }

        return new RedirectResponse($urls->generate('data_template_edit', $params), 302, self::HEADERS);
    }

    /** @param array<string, string> $extra */
    private function text(string $message, int $status, TranslatorInterface $translator, array $extra = []): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS + $extra);
    }
}
