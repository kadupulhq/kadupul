<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;

/** The site operation of the REST API (ADR 0016). */
#[ApiResource(
    shortName: 'Site',
    operations: [
        new Get(
            uriTemplate: '/sites',
            uriVariables: [],
            name: 'api_sites_list',
            output: SiteList::class,
            provider: SiteListProvider::class,
            openapi: new Operation(
                operationId: 'listSites',
                summary: 'List the sites, by display name.',
                parameters: [new Parameter('query', 'query', 'Text in the display name, city, region or country.', schema: ['type' => 'string', 'maxLength' => 200])],
            ),
        ),
    ],
)]
final class SiteResource {}
