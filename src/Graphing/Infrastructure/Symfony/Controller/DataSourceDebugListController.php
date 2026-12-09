<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Query\ListDataSourceDebugChecks;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataSourceDebugActionType;
use Kadupul\IdentityAccess\Contract\ActorIdentity;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** The Data Source Troubleshooter list, data_debug.php's default screen. GET never writes. */
final readonly class DataSourceDebugListController
{
    public const array DONE = ['started', 'deleted', 'purged'];

    #[Route('/graphing/data-source-debug', name: 'data_source_debug_list', methods: ['GET', 'HEAD'], defaults: ['_native_session' => 'console'])]
    #[IsGranted('KADUPUL_REALM_15')]
    public function __invoke(Request $request, #[CurrentUser] ActorIdentity $user, ListDataSourceDebugChecks $list, FormFactoryInterface $forms, Environment $twig, TranslatorInterface $translator): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $query = $request->query->all();
        $done = $query['done'] ?? null;
        unset($query['done']);
        if ($done !== null && !in_array($done, self::DONE, true)) {
            return new Response($translator->trans('Invalid troubleshooter filters.', [], 'data_source_debug'), 400, $headers);
        }
        try {
            $page = $list($user->actor, $query);
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans('Invalid troubleshooter filters.', [], 'data_source_debug'), 400, $headers);
        }
        $form = $forms->create(DataSourceDebugActionType::class);

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/data_source_debug_list.html.twig', [
            'page' => $page,
            'filters' => $page->filters->query(),
            'done' => $done,
            'form' => $form->createView(),
        ]), 200, $headers);
    }
}
