<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataSourceEditorAccess;
use Kadupul\Graphing\Domain\DataSourceEdit;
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
 * Compatibility endpoint behind the data_sources.php shim.
 */
final readonly class LegacyDataSourcesController
{
    private const string DOMAIN = 'data_source';
    private const array SORTS = ['name_cache', 'local_data_id', 'active', 'data_template_name'];

    #[Route('/management/data-sources/legacy', name: 'data_source_legacy', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_3')]
    public function __invoke(
        Request $request,
        ConsoleAccess $console,
        DataSourceEditorAccess $access,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $page = new ConsolePage($translator, self::DOMAIN, 'Unable to load Data Sources. Reload before retrying.');
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }

        return $page->legacy(
            $request,
            static function (string $action, array $query) use ($page, $urls): ?Response {
                if ($action === '' || $action === 'list') {
                    return $page->redirect($urls->generate('data_source_list', self::listParams($query)), 302);
                }
                if ($action !== 'ds_edit' && $action !== 'data_edit') {
                    return null;
                }
                $id = array_key_exists('id', $query) && $query['id'] !== '' ? LegacyListLinks::id($query['id'], DataSourceEdit::ID_MAX) : 0;
                if ($id === 0) {
                    $params = LegacyListParams::newRecord($query, DataSourceEdit::ID_MAX);

                    return $page->redirect($urls->generate('data_source_create', $params), 302);
                }

                $params = ['id' => $id];
                if (is_string($query['view_rrd'] ?? null) && preg_match('/\A[1-9][0-9]{0,9}\z/', $query['view_rrd']) === 1 && (int) $query['view_rrd'] <= DataSourceEdit::ROW_ID_MAX) {
                    $params['view_rrd'] = $query['view_rrd'];
                }
                $params += LegacyListParams::oneOf($query, 'debug', ['0', '1']) + LegacyListParams::oneOf($query, 'info', ['0', '1']);

                return $page->redirect($urls->generate('data_source_edit', $params), 302);
            },
            expired: 'This Data Source form has expired. Open Data Sources again and use the editor.',
            invalid: 'Invalid Data Source link.',
            unsupported: 'Open Data Sources and use their current forms.',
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
        return LegacyListParams::ids($query, ['site_id', 'host_id', 'template_id', 'profile'], DataSourceEdit::ID_MAX)
            + LegacyListParams::oneOf($query, 'status', ['1', '2', '3'])
            + LegacyListParams::orphans($query)
            + LegacyListParams::pattern($query, 'rfilter')
            + LegacyListParams::view($query, self::SORTS);
    }
}
