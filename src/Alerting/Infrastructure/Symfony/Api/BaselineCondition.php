<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiProperty;
use Kadupul\Alerting\Domain\Rule\BaselineDirection;
use Kadupul\Alerting\Domain\Rule\BaselineRule;

/** Compares each value with those of the same hour in earlier weeks. */
final readonly class BaselineCondition
{
    /**
     * @param 'ABOVE'|'BELOW'|'BOTH' $direction the sides of the expected range that breach
     * @param float $deviations how many standard deviations from the mean breach
     * @param float $clearDeviations how many an open incident must come back within to end
     * @param float $deviationFloor the least standard deviation used
     * @param int $minSamples how many earlier weeks must have values
     * @param int $cycles how many polls in a row must breach
     */
    public function __construct(
        #[ApiProperty(openapiContext: ['enum' => ['ABOVE', 'BELOW', 'BOTH']])]
        public string $direction,
        public float $deviations,
        public float $clearDeviations,
        public float $deviationFloor,
        public int $minSamples,
        public int $cycles,
    ) {}

    public static function from(BaselineRule $rule): self
    {
        return new self(match ($rule->direction) {
            BaselineDirection::Above => 'ABOVE',
            BaselineDirection::Below => 'BELOW',
            BaselineDirection::Both => 'BOTH',
        }, $rule->deviations, $rule->clearDeviations, $rule->deviationFloor, $rule->minSamples, $rule->forCycles);
    }
}
