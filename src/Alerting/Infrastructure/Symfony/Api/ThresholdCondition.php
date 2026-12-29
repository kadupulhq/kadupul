<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiProperty;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;

/** Compares each value with a fixed one. */
final readonly class ThresholdCondition
{
    /**
     * @param 'GREATER_THAN'|'GREATER_OR_EQUAL'|'LESS_THAN'|'LESS_OR_EQUAL' $comparator
     * @param float $clearValue the value that must be passed for an open incident to end
     * @param int $cycles how many polls in a row must breach
     */
    public function __construct(
        #[ApiProperty(openapiContext: ['enum' => ['GREATER_THAN', 'GREATER_OR_EQUAL', 'LESS_THAN', 'LESS_OR_EQUAL']])]
        public string $comparator,
        public float $triggerValue,
        public float $clearValue,
        public int $cycles,
    ) {}

    public static function from(ThresholdRule $rule): self
    {
        return new self(match ($rule->comparator) {
            Comparator::GreaterThan => 'GREATER_THAN',
            Comparator::GreaterOrEqual => 'GREATER_OR_EQUAL',
            Comparator::LessThan => 'LESS_THAN',
            Comparator::LessOrEqual => 'LESS_OR_EQUAL',
        }, $rule->trigger, $rule->clear, $rule->forCycles);
    }
}
