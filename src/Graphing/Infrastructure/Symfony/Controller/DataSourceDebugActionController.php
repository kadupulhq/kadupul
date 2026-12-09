<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Command\DeleteDataSourceDebug;
use Kadupul\Graphing\Application\Command\RepairDataSource;
use Kadupul\Graphing\Application\Command\StartDataSourceDebug;
use Kadupul\Graphing\Application\Port\DataSourceDebugStore;
use Kadupul\Graphing\Application\Query\DataSourceDebugAccessDenied;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugFilters;
use Kadupul\Graphing\Domain\ManagedObjectKind;
use Kadupul\Graphing\Domain\ManagedObjects;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataSourceDebugActionType;
use Kadupul\IdentityAccess\Contract\ActorIdentity;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every Troubleshooter state change, POST only with a CSRF token:
 * run or delete the selected checks, rerun or repair one check, purge every
 * permitted check, and run checks for every data source the list's filters
 * select. A selection is refused whole unless every data source in it
 * exists and has a device the account may manage.
 */
final readonly class DataSourceDebugActionController
{
    #[Route('/graphing/data-source-debug/actions/{operation}', name: 'data_source_debug_action', requirements: ['operation' => 'run|rerun|delete|repair|purge|run-all'], methods: ['POST'], defaults: ['_native_session' => 'console'])]
    #[IsGranted('KADUPUL_REALM_15')]
    public function __invoke(
        string $operation,
        Request $request,
        #[CurrentUser]
        ActorIdentity $user,
        AuthorizationCheckerInterface $authorization,
        StartDataSourceDebug $start,
        DeleteDataSourceDebug $delete,
        RepairDataSource $repair,
        DataSourceDebugStore $store,
        FormFactoryInterface $forms,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $headers = ['Cache-Control' => 'private, no-store'];
        $refuse = static fn(string $message, int $status): Response => new Response($translator->trans($message, [], 'data_source_debug'), $status, $headers + ['Content-Type' => 'text/plain; charset=UTF-8']);
        $form = $forms->create(DataSourceDebugActionType::class);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $refuse('The form expired or was not complete. Reload the page and try again.', 422);
        }
        try {
            // Run All keeps the list's filters in the query string; the other operations take none.
            $filters = DebugFilters::fromQuery($request->query->all(), $store->defaultRows());
            if ($operation !== 'run-all' && $request->query->count() > 0) {
                throw new \InvalidArgumentException('Invalid Data Source selection.');
            }
            // The form's constraint has checked each id's grammar.
            $ids = [];
            $submitted = $form->get('ids')->getData();
            foreach (is_array($submitted) ? $submitted : [] as $id) {
                $ids[] = is_string($id) ? (int) $id : throw new \InvalidArgumentException('Invalid Data Source selection.');
            }
            $selected = in_array($operation, ['purge', 'run-all'], true) ? null : ManagedObjects::of(ManagedObjectKind::DebugDataSource, $ids);
            if (($selected === null && $ids !== []) || (in_array($operation, ['rerun', 'repair'], true) && count($ids) !== 1)) {
                throw new \InvalidArgumentException('Invalid Data Source selection.');
            }
        } catch (\InvalidArgumentException) {
            return $refuse('Invalid Data Source selection.', 400);
        }
        if ($selected !== null && !$authorization->isGranted(ManagedObjectKind::DebugDataSource->securityAttribute(), $selected)) {
            return $refuse('The requested Data Source is not available.', 403);
        }
        $list = static fn(string $done): RedirectResponse => new RedirectResponse($urls->generate('data_source_debug_list', ['done' => $done] + $filters->query()), 303, $headers);
        $view = static fn(int $id, string $done): RedirectResponse => new RedirectResponse($urls->generate('data_source_debug_view', ['id' => $id, 'done' => $done]), 303, $headers);
        try {
            if ($selected === null) {
                if ($operation === 'purge') {
                    $delete($user->actor, null);
                    return $list('purged');
                }
                $start($user->actor, $filters);
                return $list('started');
            }
            switch ($operation) {
                case 'rerun':
                    $start($user->actor, $selected->ids);
                    return $view($selected->ids[0], 'started');
                case 'repair':
                    return $view($selected->ids[0], $repair($user->actor, $selected->ids[0]) ? 'repaired' : 'repair_failed');
                case 'delete':
                    $delete($user->actor, $selected->ids);
                    return $list('deleted');
                default:
                    $start($user->actor, $selected->ids);
                    return $list('started');
            }
        } catch (DataSourceDebugAccessDenied) {
            return $refuse('The requested Data Source is not available.', 403);
        } catch (\Throwable) {
            return $refuse('The outcome is uncertain. Check the Data Source Troubleshooter before retrying.', 502);
        }
    }
}
