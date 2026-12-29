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
use Kadupul\Inventory\Application\Query\ListDevices;
use Kadupul\Inventory\Application\ReadModel\DeviceSummary;
use Kadupul\Inventory\Domain\DeviceListCriteria;
use Kadupul\Platform\Contract\Api\ListRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** @implements ProviderInterface<DeviceList> */
final readonly class DeviceListProvider implements ProviderInterface
{
    public function __construct(private ListDevices $devices) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): DeviceList
    {
        $request = $context['request'] ?? null;
        $list = ListRequest::fromRequest('devices', $request instanceof Request ? $request->query->all() : [], $context['mcp_data'] ?? null, ['query', 'state', 'disabled', 'site']);
        $criteria = DeviceListCriteria::window(
            $list->window->offset,
            $list->window->limit,
            $list->filter('query'),
            $list->choice('disabled', ['true' => 'disabled', 'false' => 'enabled']) ?? 'all',
            $list->choice('state', ['DOWN' => 'down', 'RECOVERING' => 'recovering', 'UP' => 'up', 'ERROR' => 'error']) ?? 'all',
            $list->resourceId('site', 'sites'),
        );
        try {
            $page = ($this->devices)($criteria);
        } catch (InventoryAccessDenied $error) {
            // The firewall has already accepted the token.
            throw new AccessDeniedHttpException(previous: $error);
        }

        return new DeviceList(
            array_map(static fn(DeviceSummary $device): Device => new Device(
                'devices/' . $device->id,
                $device->description,
                $device->hostname,
                DeviceState::fromStatus($device->status),
                $device->disabled,
                $device->location,
                $device->externalId,
            ), $page->devices),
            $list->window->next($page->hasNext),
        );
    }
}
