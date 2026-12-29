<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;

/** The incident operation of the REST API (ADR 0016). */
#[ApiResource(
    shortName: 'Incident',
    operations: [
        new Get(
            uriTemplate: '/incidents',
            uriVariables: [],
            name: 'api_incidents_list',
            output: IncidentList::class,
            provider: IncidentListProvider::class,
            openapi: new Operation(
                operationId: 'listIncidents',
                summary: 'List the alert incidents the account may see, newest first.',
                parameters: [new Parameter('active', 'query', 'Only incidents that have not ended, or only those that have.', schema: ['type' => 'boolean'])],
            ),
        ),
    ],
)]
final class IncidentResource {}
