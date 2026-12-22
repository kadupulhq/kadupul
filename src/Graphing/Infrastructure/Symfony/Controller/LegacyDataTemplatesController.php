<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataTemplateAccess;
use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\LegacyListLinks;
use Kadupul\Navigation\Contract\Administration\ListScreen;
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
    private const string DOMAIN = 'data_template';
    private const array LIST_KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction'];
    private const array SORT_ALIASES = ['dt.id' => 'id', 'data_input_name' => 'data_input_method'];

    #[Route('/templates/data-sources/legacy', name: 'data_template_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_11')]
    public function __invoke(Request $request, ConsoleAccess $console, DataTemplateAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $page = new ConsolePage($translator, self::DOMAIN, 'Unable to load the Data Template. Reload before retrying.');
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }

        return $page->legacy(
            $request,
            fn(string $action, array $query): ?Response => match ($action) {
                '', 'list' => $page->redirect($urls->generate('admin_data_templates', LegacyListLinks::listQuery(ListScreen::DataTemplates, $query, self::LIST_KEYS, self::SORT_ALIASES)), 302),
                'template_edit' => $this->editor($page, $urls, $query),
                default => null,
            },
            expired: 'This Data Template form has expired. Open Data Templates again and use the editor.',
            invalid: 'Invalid Data Template link.',
            unsupported: 'Open Data Templates and use their current forms.',
        );
    }

    /** @param array<mixed> $query */
    private function editor(ConsolePage $page, UrlGeneratorInterface $urls, array $query): Response
    {
        $id = LegacyListLinks::id($query['id'] ?? '', DataTemplateSelection::ID_MAX);
        if ($id === 0) {
            return $page->redirect($urls->generate('data_template_create'), 302);
        }
        $params = ['id' => $id];
        if (array_key_exists('view_rrd', $query) && $query['view_rrd'] !== '') {
            $viewRrd = LegacyListLinks::id($query['view_rrd'], DataTemplateEdit::ROW_ID_MAX);
            if ($viewRrd > 0) {
                $params['view_rrd'] = $viewRrd;
            }
        }

        return $page->redirect($urls->generate('data_template_edit', $params), 302);
    }
}
