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

/** The alert rule operation of the REST API (ADR 0016). */
#[ApiResource(
    shortName: 'AlertRule',
    operations: [
        new Get(
            uriTemplate: '/alertRules',
            uriVariables: [],
            name: 'api_alert_rules_list',
            output: AlertRuleList::class,
            provider: AlertRuleListProvider::class,
            openapi: new Operation(operationId: 'listAlertRules', summary: 'List the alert rules the account may see, oldest first.'),
        ),
    ],
)]
final class AlertRuleResource {}
