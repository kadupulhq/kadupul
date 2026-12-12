<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;

/**
 * The client address as get_client_addr() resolves it: the TCP peer, unless
 * the peer is an exact configured proxy and exactly one allowlisted header
 * names a single valid address. A misconfigured proxy setup resolves to null,
 * which legacy recorded as an empty address.
 */
final readonly class ClientAddress
{
    /** $allowed_proxy_headers in include/global_arrays.php. */
    private const array PROXY_HEADERS = ['X-Forwarded-For', 'X-Client-IP', 'X-Real-IP', 'X-ProxyUser-Ip', 'CF-Connecting-IP', 'True-Client-IP', 'HTTP_X_FORWARDED', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_CLIENT_IP', 'REMOTE_ADDR'];

    public function __construct(private LegacyConfiguration $configuration) {}

    public function of(Request $request): ?string
    {
        $peer = $request->server->get('REMOTE_ADDR');
        if (!is_string($peer) || filter_var($peer, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $config = $this->configuration->values();
        $trusted = $config['proxy_trusted_addresses'] ?? [];
        if (!is_array($trusted) || !self::isTrusted($peer, $trusted)) {
            return $peer;
        }

        $headers = $config['proxy_headers'] ?? [];
        if (!is_array($headers) || count($headers) !== 1) {
            return null;
        }
        $header = reset($headers);
        if (!is_string($header) || $header === 'REMOTE_ADDR' || !in_array($header, self::PROXY_HEADERS, true)) {
            return null;
        }
        $client = $request->server->get($header);
        if (!is_string($client) || str_contains($client, ',') || filter_var(trim($client), FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return trim($client);
    }

    /** @param array<mixed> $trusted */
    private static function isTrusted(string $peer, array $trusted): bool
    {
        $packed = inet_pton($peer);
        foreach ($trusted as $proxy) {
            if (!is_string($proxy) || filter_var($proxy, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $candidate = inet_pton($proxy);
            if ($packed !== false && $candidate !== false && hash_equals($packed, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
