<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewQueueInspection;
use Kadupul\Navigation\Application\Port\QueueInspectionAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\QueueInspectionView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class QueueInspectionController
{
    #[Route('/queue-inspection/collector-polling-cache/{id}', name: 'queue_collector_polling_cache', defaults: ['screen' => 'collector-polling-cache'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/queue-inspection/collector-polling-schedules/{id}', name: 'queue_collector_polling_schedules', defaults: ['screen' => 'collector-polling-schedules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/queue-inspection/collector-pending-samples/{id}', name: 'queue_collector_pending_samples', defaults: ['screen' => 'collector-pending-samples'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/queue-inspection/collector-rejected-samples/{id}', name: 'queue_collector_rejected_samples', defaults: ['screen' => 'collector-rejected-samples'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/queue-inspection/collector-boost-backlog/{id}', name: 'queue_collector_boost_backlog', defaults: ['screen' => 'collector-boost-backlog'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/queue-inspection/data-template-polling-cache/{id}', name: 'queue_data_template_polling_cache', defaults: ['screen' => 'data-template-polling-cache'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/queue-inspection/data-template-polling-schedules/{id}', name: 'queue_data_template_polling_schedules', defaults: ['screen' => 'data-template-polling-schedules'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/queue-inspection/data-template-pending-samples/{id}', name: 'queue_data_template_pending_samples', defaults: ['screen' => 'data-template-pending-samples'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/queue-inspection/data-template-rejected-samples/{id}', name: 'queue_data_template_rejected_samples', defaults: ['screen' => 'data-template-rejected-samples'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/queue-inspection/data-template-boost-backlog/{id}', name: 'queue_data_template_boost_backlog', defaults: ['screen' => 'data-template-boost-backlog'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(QueueInspectionView $screen, string $id, Request $request, ConsoleAccess $console, QueueInspectionAccess $access, ViewQueueInspection $view, DetailsResponse $respond, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'management'), 401, DetailsResponse::HEADERS);
        }
        try {
            $access->authorize($screen);
            $result = $view($screen, $request->query->all(), $id);
        } catch (\Throwable $error) {
            return $respond->failure($error);
        }

        return $respond->page($request, 'administration/queue_inspection.html.twig', $result);
    }
}
