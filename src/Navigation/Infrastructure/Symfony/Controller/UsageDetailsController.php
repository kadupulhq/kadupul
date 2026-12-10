<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewUsageDetails;
use Kadupul\Navigation\Application\Port\UsageDetailsAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\UsageView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class UsageDetailsController
{
    #[Route('/usage/device-template-devices/{id}', name: 'usage_device_template_devices', defaults: ['screen' => 'device-template-devices'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/usage/data-template-instances/{id}', name: 'usage_data_template_instances', defaults: ['screen' => 'data-template-instances'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/usage/graph-template-instances/{id}', name: 'usage_graph_template_instances', defaults: ['screen' => 'graph-template-instances'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/usage/aggregate-template-instances/{id}', name: 'usage_aggregate_template_instances', defaults: ['screen' => 'aggregate-template-instances'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/usage/query-devices/{id}', name: 'usage_query_devices', defaults: ['screen' => 'query-devices'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/usage/snmp-option-networks/{id}', name: 'usage_snmp_option_networks', defaults: ['screen' => 'snmp-option-networks'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/usage/tree-rule-destination/{id}', name: 'usage_tree_rule_destination', defaults: ['screen' => 'tree-rule-destination'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/usage/tree-items/{id}', name: 'usage_tree_items', defaults: ['screen' => 'tree-items'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/usage/collector-devices/{id}', name: 'usage_collector_devices', defaults: ['screen' => 'collector-devices'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/usage/network-discoveries/{id}', name: 'usage_network_discoveries', defaults: ['screen' => 'network-discoveries'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(UsageView $screen, string $id, Request $request, ConsoleAccess $console, UsageDetailsAccess $access, ViewUsageDetails $view, DetailsResponse $respond, TranslatorInterface $translator): Response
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

        return $respond->page($request, 'administration/usage_details.html.twig', $result);
    }
}
