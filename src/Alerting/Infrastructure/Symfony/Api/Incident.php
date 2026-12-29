<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiProperty;
use Kadupul\Alerting\Application\ReadModel\IncidentView;

/** An alert incident. Times are RFC 3339 in UTC. */
final readonly class Incident
{
    /**
     * @param string $name the resource name, such as incidents/3
     * @param ?string $alertRule the resource name of its rule, or null when the rule is gone or the account may not see it
     * @param int $dataSourceId the data source the incident opened on
     * @param ?string $endTime null while the incident is active
     * @param ?string $acknowledgedBy the username of the account that acknowledged it, or null when that account is gone
     */
    public function __construct(
        public string $name,
        public IncidentState $state,
        public ?string $alertRule,
        public int $dataSourceId,
        public string $rrdName,
        #[ApiProperty(openapiContext: ['format' => 'date-time'])]
        public ?string $openTime,
        #[ApiProperty(openapiContext: ['format' => 'date-time'])]
        public ?string $endTime,
        #[ApiProperty(openapiContext: ['format' => 'date-time'])]
        public ?string $acknowledgeTime,
        public ?string $acknowledgedBy,
    ) {}

    public static function from(IncidentView $view): self
    {
        $incident = $view->incident;

        return new self(
            'incidents/' . $view->id,
            IncidentState::of($incident?->status),
            $view->rule === null ? null : 'alertRules/' . $view->ruleId,
            $view->series->localDataId,
            $view->series->rrdName,
            self::time($incident?->openedAt),
            self::time($incident?->endedAt),
            self::time($incident?->acknowledgedAt),
            $view->acknowledgedBy,
        );
    }

    private static function time(?int $seconds): ?string
    {
        return $seconds === null ? null : gmdate('Y-m-d\TH:i:s\Z', $seconds);
    }
}
