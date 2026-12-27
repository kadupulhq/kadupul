<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain\ApiToken;

/**
 * The value of an API token (ADR 0016, decision 2). It is 32 random bytes, so
 * a plain SHA-256 hash is enough to store it: there is no guessable input for
 * a slow password hash to protect. The prefix lets secret scanners find it.
 */
final readonly class ApiTokenSecret
{
    private const string PREFIX = 'kadupul_';
    private const string PATTERN = '/\Akadupul_[a-f0-9]{64}\z/D';

    private function __construct(
        #[\SensitiveParameter]
        private string $value,
    ) {}

    public static function generate(): self
    {
        return new self(self::PREFIX . bin2hex(random_bytes(32)));
    }

    /** Null when the value cannot be a token. */
    public static function tryParse(#[\SensitiveParameter] string $value): ?self
    {
        return preg_match(self::PATTERN, $value) === 1 ? new self($value) : null;
    }

    /** For the one response that shows the value to its owner. */
    public function reveal(): string
    {
        return $this->value;
    }

    public function hash(): string
    {
        return hash('sha256', $this->value);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['value' => '(hidden)'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('An API token value is never stored.');
    }
}
