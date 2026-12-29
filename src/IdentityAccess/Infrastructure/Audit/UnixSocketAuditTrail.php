<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Audit;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Opt-in handoff to a local operator-controlled collector. Use a separate
 * collector UID and a dedicated group with directory traversal and socket
 * access only. The application must have no way to replace the endpoint.
 *
 * One JSON line per connection. After durable append the collector returns
 * "STORED " plus the lowercase SHA-256 of that line (including LF), LF and
 * EOF. This confirms the collector's receipt. Retention, append-only storage
 * and any remote delivery are responsibilities of that trusted collector.
 */
#[Exclude]
final readonly class UnixSocketAuditTrail implements AuditTrail
{
    private const string FAILURE = 'Audit collector did not confirm storage.';

    public function __construct(
        private string $socketPath,
        private int $collectorUid,
        private int $timeoutMilliseconds = 500,
    ) {
        // A truncated Unix socket name could select an unintended peer.
        if (strlen($socketPath) > 103 || preg_match('~\A(?:/[a-zA-Z0-9_][a-zA-Z0-9_.-]*){2,}\z~', $socketPath) !== 1
            || $collectorUid < 0 || $timeoutMilliseconds < 1 || $timeoutMilliseconds > 5000) {
            throw new \InvalidArgumentException('Invalid audit collector configuration.');
        }
    }

    #[\Override]
    public function record(AuditEvent $event): void
    {
        $line = $event->json() . "\n";
        $deadline = hrtime(true) + $this->timeoutMilliseconds * 1_000_000;
        // Check each stream result without exposing OS diagnostics or paths.
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $endpoint = $this->endpoint();
            $socket = stream_socket_client(
                'unix://' . $this->socketPath,
                timeout: $this->timeoutMilliseconds / 1000,
                flags: STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            );
            if ($socket === false) {
                throw new \RuntimeException(self::FAILURE);
            }
            try {
                self::requireSuccess(stream_set_blocking($socket, false) && $this->endpoint() === $endpoint);
                $this->exchange($socket, $line, $deadline);
            } finally {
                fclose($socket);
            }
        } finally {
            restore_error_handler();
        }
    }

    /** @return array{int, int} Device and inode, checked again before sending. */
    private function endpoint(): array
    {
        clearstatcache(true, $this->socketPath);
        $socket = lstat($this->socketPath);
        $directory = dirname($this->socketPath);
        $parent = lstat($directory);
        if ($socket === false || $parent === false
            || $socket['uid'] !== $this->collectorUid || $parent['uid'] !== $this->collectorUid
            || $socket['gid'] !== $parent['gid']
            || !in_array($socket['mode'], [0o140600, 0o140660], true)
            || !in_array($parent['mode'], [0o40700, 0o40710, 0o40750], true)) {
            throw new \RuntimeException(self::FAILURE);
        }
        // Reject symlinks and directories where another user could replace
        // the next path component. Root-owned sticky directories protect it.
        while ($directory !== '/') {
            $directory = dirname($directory);
            $entry = lstat($directory);
            if ($entry === false || ($entry['mode'] & 0o170000) !== 0o040000
                || !in_array($entry['uid'], [0, $this->collectorUid], true)
                || (($entry['mode'] & 0o022) !== 0 && !($entry['uid'] === 0 && ($entry['mode'] & 0o1000) !== 0))) {
                throw new \RuntimeException(self::FAILURE);
            }
        }

        return [$socket['dev'], $socket['ino']];
    }

    /** @param resource $socket */
    private function exchange($socket, string $line, int|float $deadline): void
    {
        for ($offset = 0; $offset < strlen($line); $offset += $written) {
            $this->wait($socket, true, $deadline);
            $written = fwrite($socket, substr($line, $offset));
            self::requireSuccess($written !== false && $written > 0);
        }
        self::requireSuccess(stream_socket_shutdown($socket, STREAM_SHUT_WR));

        $expected = 'STORED ' . hash('sha256', $line) . "\n";
        $receipt = '';
        while (!feof($socket)) {
            $this->wait($socket, false, $deadline);
            $chunk = fread($socket, strlen($expected) + 1);
            self::requireSuccess($chunk !== false && str_starts_with($expected, $receipt . $chunk));
            $receipt .= $chunk;
        }
        self::requireSuccess($receipt === $expected && hrtime(true) < $deadline);
    }

    /** @param resource $socket */
    private function wait($socket, bool $writing, int|float $deadline): void
    {
        $remaining = (int) (($deadline - hrtime(true)) / 1000);
        $read = $writing ? [] : [$socket];
        $write = $writing ? [$socket] : [];
        $except = null;
        self::requireSuccess($remaining > 0 && stream_select($read, $write, $except, intdiv($remaining, 1_000_000), $remaining % 1_000_000) === 1);
    }

    /** @phpstan-assert true $success */
    private static function requireSuccess(bool $success): void
    {
        if (!$success) {
            throw new \RuntimeException(self::FAILURE);
        }
    }
}
