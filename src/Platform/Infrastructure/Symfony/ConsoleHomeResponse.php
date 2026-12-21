<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony;

use Symfony\Component\HttpFoundation\Response;

/** Only trusted native extension output (console fragments, a custom_denied page) retains legacy CSP modes. */
final class ConsoleHomeResponse extends Response
{
    /** @var array<string, string> */
    public readonly array $compatibilityPolicies;

    /** @param array<array-key, mixed> $compatibilityPolicies */
    public function __construct(string $html, array $compatibilityPolicies)
    {
        $validated = [];
        foreach ($compatibilityPolicies as $name => $value) {
            if (!in_array($name, ['Content-Security-Policy', 'Content-Security-Policy-Report-Only'], true)
                || !is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value) !== 0) {
                throw new \InvalidArgumentException('Invalid console security policy.');
            }
            $validated[$name] = $value;
        }
        $this->compatibilityPolicies = $validated;
        parent::__construct($html, 200, ['Cache-Control' => 'private, no-store']);
    }
}
