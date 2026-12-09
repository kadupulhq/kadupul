<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Query\FindDataSourceDebugReport;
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

/**
 * One data source's check. Unlike data_debug.php's view, opening it never
 * starts a check: a data source without one offers a Run Check button.
 */
final readonly class DataSourceDebugViewController
{
    public const array DONE = ['started', 'repaired', 'repair_failed'];

    #[Route('/graphing/data-source-debug/{id}', name: 'data_source_debug_view', requirements: ['id' => '[1-9][0-9]{0,7}'], methods: ['GET', 'HEAD'], defaults: ['_native_session' => 'console'])]
    #[IsGranted('KADUPUL_REALM_15')]
    public function __invoke(int $id, Request $request, #[CurrentUser] ActorIdentity $user, FindDataSourceDebugReport $find, FormFactoryInterface $forms, Environment $twig, TranslatorInterface $translator): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $done = $request->query->all()['done'] ?? null;
        if ($request->query->count() > ($done === null ? 0 : 1) || ($done !== null && !in_array($done, self::DONE, true))) {
            return new Response($translator->trans('Invalid troubleshooter filters.', [], 'data_source_debug'), 400, $headers);
        }
        $report = $find($user->actor, $id);
        if ($report === null) {
            return new Response($translator->trans('The requested Data Source is not available.', [], 'data_source_debug'), 404, $headers);
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/data_source_debug_view.html.twig', [
            'report' => $report,
            'done' => $done,
            'form' => $forms->create(DataSourceDebugActionType::class)->createView(),
        ]), 200, $headers);
    }
}
