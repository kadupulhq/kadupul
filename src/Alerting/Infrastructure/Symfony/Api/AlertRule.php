<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony\Api;

use Kadupul\Alerting\Application\ReadModel\RuleView;
use Kadupul\Alerting\Domain\Rule\BaselineRule;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;

/** An alert rule. The type says which condition it has; the other is null. */
final readonly class AlertRule
{
    /**
     * @param string $name the resource name, such as alertRules/5
     * @param ?string $activeIncident the resource name of its incident that has not ended, such as incidents/3
     */
    public function __construct(
        public string $name,
        public AlertRuleType $type,
        public ?string $deviceDisplayName,
        public int $dataSourceId,
        public string $rrdName,
        public ?ThresholdCondition $threshold,
        public ?BaselineCondition $baseline,
        public ?string $activeIncident,
    ) {}

    public static function from(RuleView $rule): self
    {
        $condition = $rule->condition;

        return new self(
            'alertRules/' . $rule->id,
            match (true) {
                $condition instanceof ThresholdRule => AlertRuleType::Threshold,
                $condition instanceof BaselineRule => AlertRuleType::Baseline,
                default => AlertRuleType::Unspecified,
            },
            $rule->device,
            $rule->localDataId,
            $rule->rrdName,
            $condition instanceof ThresholdRule ? ThresholdCondition::from($condition) : null,
            $condition instanceof BaselineRule ? BaselineCondition::from($condition) : null,
            $rule->activeIncidentId === null ? null : 'incidents/' . $rule->activeIncidentId,
        );
    }
}
