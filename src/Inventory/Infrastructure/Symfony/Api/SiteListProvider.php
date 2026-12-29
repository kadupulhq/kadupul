<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Application\Query\ListSites;
use Kadupul\Inventory\Application\ReadModel\SiteSummary;
use Kadupul\Inventory\Domain\SiteListCriteria;
use Kadupul\Platform\Contract\Api\ListRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** @implements ProviderInterface<SiteList> */
final readonly class SiteListProvider implements ProviderInterface
{
    public function __construct(private ListSites $sites) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): SiteList
    {
        $request = $context['request'] ?? null;
        $list = ListRequest::fromRequest('sites', $request instanceof Request ? $request->query->all() : [], $context['mcp_data'] ?? null, ['query']);
        try {
            $page = ($this->sites)(SiteListCriteria::window($list->window->offset, $list->window->limit, $list->filter('query')));
        } catch (InventoryAccessDenied $error) {
            // The firewall has already accepted the token.
            throw new AccessDeniedHttpException(previous: $error);
        }

        return new SiteList(
            array_map(static fn(SiteSummary $site): Site => new Site('sites/' . $site->id, $site->name, $site->city, $site->state, $site->country, $site->visibleDevices), $page->sites),
            $list->window->next($page->hasNext),
        );
    }
}
