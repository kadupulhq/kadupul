<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateInputCatalog;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyRequestId;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class GraphTemplateItemDataSourcesController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph_template';

    #[Route('/templates/graphs/items/data-sources', name: 'graph_template_item_data_sources', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD'])]
    #[IsGranted('KADUPUL_REALM_10')]
    public function __invoke(Request $request, ConsoleAccess $console, GraphTemplateAccess $access, GraphTemplateInputCatalog $catalog, Environment $twig, TranslatorInterface $translator): Response
    {
        if ($console->consoleActor() === null) {
            return new Response($translator->trans('Access denied.', [], self::DOMAIN), 401, self::HEADERS);
        }
        try {
            $access->authorize();
        } catch (GraphTemplateAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], self::DOMAIN), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Graph Template. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }
        $query = $request->query->all();
        $ids = [];
        try {
            foreach (['data_template_id', 'task_item_id', '_task_item_id'] as $key) {
                $value = $query[$key] ?? '';
                $id = LegacyRequestId::parse($value === 'undefined' ? '' : $value, 'Invalid Graph Template item request.', 10);
                if ($id > ($key === 'data_template_id' ? 16777215 : 4294967295)) {
                    throw new \InvalidArgumentException();
                }
                $ids[$key] = $id;
            }
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans('Invalid Graph Template item request.', [], self::DOMAIN), 400, self::HEADERS);
        }

        try {
            $sources = $catalog->dataSources($ids['data_template_id'], $ids['task_item_id']);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Graph Template. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/graph_template_item_data_sources.html.twig', [
            'sources' => $sources,
            'selected' => [$ids['task_item_id'], $ids['_task_item_id']],
            'include_none' => $sources !== [],
        ]), 200, self::HEADERS);
    }
}
