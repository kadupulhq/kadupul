<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\McpTool;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;

/** The device operations of the REST API and the tools of the MCP server (ADR 0016). */
#[ApiResource(
    shortName: 'Device',
    operations: [
        new Get(
            uriTemplate: '/devices',
            uriVariables: [],
            name: 'api_devices_list',
            output: DeviceList::class,
            provider: DeviceListProvider::class,
            openapi: new Operation(
                operationId: 'listDevices',
                summary: 'List the devices the account may see, by display name.',
                parameters: [
                    new Parameter('query', 'query', 'Text in the display name, hostname, location or external ID, or a device ID.', schema: ['type' => 'string', 'maxLength' => 200]),
                    new Parameter('state', 'query', 'Only enabled devices in this state.', schema: ['type' => 'string', 'enum' => ['DOWN', 'RECOVERING', 'UP', 'ERROR']]),
                    new Parameter('disabled', 'query', 'Only devices that are disabled, or only those that are not.', schema: ['type' => 'boolean']),
                    new Parameter('site', 'query', 'Only devices of this site, such as sites/3.', schema: ['type' => 'string', 'pattern' => '^sites/[1-9][0-9]*$']),
                ],
            ),
        ),
        new Get(
            uriTemplate: '/devices/{device}',
            uriVariables: ['device'],
            requirements: ['device' => '[1-9][0-9]{0,9}'],
            name: 'api_devices_get',
            output: DeviceDetail::class,
            provider: DeviceProvider::class,
            openapi: new Operation(operationId: 'getDevice', summary: 'Get one device.', parameters: [new Parameter('device', 'path', 'The number in its name.', true, schema: ['type' => 'integer', 'minimum' => 1])]),
        ),
    ],
    mcp: [
        'list_devices' => new McpTool(
            name: 'list_devices',
            description: 'List the devices the account may see, by display name.',
            annotations: ['readOnlyHint' => true, 'openWorldHint' => false],
            input: DeviceListArguments::class,
            output: DeviceList::class,
            provider: DeviceListProvider::class,
        ),
        'get_device' => new McpTool(
            name: 'get_device',
            description: 'Get one device.',
            annotations: ['readOnlyHint' => true, 'openWorldHint' => false],
            uriVariables: ['device'],
            input: DeviceArguments::class,
            output: DeviceDetail::class,
            provider: DeviceProvider::class,
        ),
    ],
)]
final class DeviceResource {}
