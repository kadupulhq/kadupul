<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\Inventory\Application\Query\FindDeviceDetails;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** @implements ProviderInterface<DeviceDetail> */
final readonly class DeviceProvider implements ProviderInterface
{
    public function __construct(private FindDeviceDetails $devices) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?DeviceDetail
    {
        $id = $uriVariables['device'] ?? null;
        try {
            $details = is_numeric($id) ? ($this->devices)((int) $id) : null;
        } catch (InventoryAccessDenied $error) {
            // The firewall has already accepted the token.
            throw new AccessDeniedHttpException(previous: $error);
        }
        if ($details === null) {
            return null;
        }
        $device = $details->device;

        return new DeviceDetail(
            'devices/' . $device->id,
            $device->description,
            $device->hostname,
            DeviceState::fromStatus($device->status),
            $device->disabled,
            $device->location,
            $device->externalId,
            // The ID of a deleted site stays on the device.
            $details->siteName === null ? null : 'sites/' . $details->siteId,
            $details->siteName,
        );
    }
}
