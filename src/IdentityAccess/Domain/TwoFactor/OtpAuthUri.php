<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain\TwoFactor;

/**
 * The otpauth:// enrolment URI and the key as text. No QR code is drawn
 * (ADR 0015, decision 8); applications accept either by paste or typing.
 */
final readonly class OtpAuthUri
{
    public string $key;
    public string $uri;

    public function __construct(#[\SensitiveParameter] string $secret, string $issuer, string $account)
    {
        $this->key = BaseThirtyTwo::encode($secret);
        // The label's colon separates issuer and account, so neither may hold one.
        $issuer = str_replace(':', '', $issuer);
        $label = rawurlencode($issuer) . ':' . rawurlencode(str_replace(':', '', $account));
        $this->uri = 'otpauth://totp/' . $label . '?' . http_build_query([
            'secret' => $this->key,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => Totp::DIGITS,
            'period' => Totp::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** The key in groups of four, as it is shown to be typed. */
    public function groupedKey(): string
    {
        return implode(' ', str_split($this->key, 4));
    }
}
