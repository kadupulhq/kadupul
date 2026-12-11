<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Domain\Management;

/**
 * A plugin directory name as an action names it. plugins.php accepted
 * [a-zA-Z0-9 _]; cacti_plugin_path() refuses a space, so a name with one could
 * never be installed or loaded and is refused here before any worker starts.
 */
final readonly class PluginDirectory implements \Stringable
{
    private const string PATTERN = '/\A[a-zA-Z0-9_]{1,64}\z/D';

    private function __construct(public string $value) {}

    public static function fromInput(mixed $value): self
    {
        if (!is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            throw new \InvalidArgumentException('Invalid plugin directory.');
        }

        return new self($value);
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->value;
    }
}
