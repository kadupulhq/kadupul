<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Package;

/**
 * The built-in package signing keys, moved here from lib/import.php so the
 * legacy importer and the Symfony pages verify against one list. Only keys of
 * 2048 bits or more verify a package; the 512-bit Cacti key stays for
 * get_public_key(), which callers use as the "no key declared" value.
 */
final class TrustedPackageKeys
{
    /** Cacti's original RSA-512 key, too weak to verify anything (GHSA-8w9r-xmpr-5q3v). */
    public const string CACTI_LEGACY = "-----BEGIN PUBLIC KEY-----\nMFwwDQYJKoZIhvcNAQEBBQADSwAwSAJBAMbPpuQfwmg93oOGjdLKrAqwEPwvvNjC\nbk2YZiDglh8lQJxNQI9glG1Z/ptvqprFO3iSx9rTP4vzZ0Ek2+EMYTMCAwEAAQ==\n-----END PUBLIC KEY-----";

    /** Cacti's RSA-2048 key; its packages are verified with SHA-256. */
    public const string CACTI = "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEApH0rQ6cEYMCeHh5b7zCw\n5Mxzrj5N6PNW4NJE6YvjpzR40SE/B+vGnwpQZB+bmAVPJcn7TgUf5+ZnPoLL7BNn\nfFhDOREzQYhcTGTxTFQ/AD/DdgzyALdWsV14mwkaxKchnY3XZY1Jg/tm+AFOBrEX\n3Oa4pkOf7+V2HXVhbMhWrsoW5/tI8AQBQtzadqxXDGMpwlwKb6QNlUPk1slQFn3e\nk9rpWgq/84OxsJs2MVFyo/Nh6ehu8cE7OYHOJ/1qQ+8w99ro+zllwLqStY3/Z3Bl\nQmGcllo3/LfnWc10aqdtpFOxWcJwzkQ1vvjzAuWYPmW/fNbft3+pRuS7sa2jj/oN\nvQIDAQAB\n-----END PUBLIC KEY-----";

    /**
     * Kadupul's RSA-4096 key, DER SHA-256
     * 7a9479b973d128752276d80b903ac2715a96fcab8b2ef2c58ac43bb09f59fc60.
     */
    public const string KADUPUL = "-----BEGIN PUBLIC KEY-----\nMIICIjANBgkqhkiG9w0BAQEFAAOCAg8AMIICCgKCAgEAt7of6rbEqcoqLxHtXyPf\n0C3Ghpwe62Ac2ADdsgtUSYWWlV+81JnCQfIcJ+bTjam3A6chnJRTBZfXFVRiLv9P\nKwF9bA5O3//lJkrStFrBzI2hVr5NA+pAgmGuSuFeDKSqSXZjF1tgS3t43stCq2wm\nMWGoYkw+Dx8SIc/Kw2/TZZ+FHFAu22dr0gdo1tv7b/PDVmXH3D+NOCYCMudcuGhM\n0vbbA7CxWSmg6mA2n0E2YVa3G2f9QkfRYMAb6sNEKW3FhXAyKBqmbi6vuMc0C+B3\nWJaqF8JJN3PaHyXQH61VBw1aM/Eva3qT+jyJC9Uo4ijxbcBPfKcE857OkYqSa4ZC\nJYBp6L8ZRo25wvORRwmGBHqm4szmiad+3yVU/emJe46W3oT3Iz1U5dhii4rmthIG\nD2uWcdEGq+8a+gk8WsJ/VuICpspGXd1pttdHdOzbyniOPdoqJBukpcFp1Fbp+6bO\nljaXoWLlpTxiAylp1DxWl49cnTwgPHNR+6qjBVJjhBDYlpU5yGpcydHThfleuVF+\nX37HFKdl+u2B3P+Fjx4pT+erRlzdX0NznrXA9NPMQRYFGRo/aIFkAfdDbqmOGFmE\n8pE4HQvkV8LYinX6RMqhTYMytkQGao3rzvEMUKzUNq2sBticWv2C2E9D/2mgPhyR\n12b7mgYXW8YkEWX+U5NXSj0CAwEAAQ==\n-----END PUBLIC KEY-----";

    /** @return list<string> */
    public static function all(): array
    {
        return [self::CACTI_LEGACY, self::CACTI, self::KADUPUL];
    }
}
