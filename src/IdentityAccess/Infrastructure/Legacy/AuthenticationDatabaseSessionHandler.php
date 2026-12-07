<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\Platform\Contract\DatabaseConnection;

require_once dirname(__DIR__, 4) . '/lib/session_metadata.php';

/** A verified authentication transition creates one fresh credential payload. */
final class AuthenticationDatabaseSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    public bool $written = false;

    public function __construct(private readonly DatabaseConnection $database, private readonly string $ip = '', private readonly string $agent = '') {}

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        $data = BrowserAuthenticationSql::column(BrowserAuthenticationSql::execute($this->database->get(), 'SELECT data FROM sessions WHERE id = ? AND access >= ?', [$id, time() - (int) ini_get('session.gc_maxlifetime')]));
        return is_string($data) ? $data : '';
    }

    public function write(string $id, string $data): bool
    {
        $this->written = false;
        $user = $_SESSION['sess_user_id'] ?? null;
        if (!is_int($user) || $user <= 0 || strlen($id) > 32) {
            throw new \RuntimeException('Invalid established authentication session.');
        }
        $display = \CactiSessionMetadata::forStorage($this->ip, $this->agent);
        if ($display === false) throw new \RuntimeException('Invalid authentication session display metadata.');
        // Only the newly generated ID is written: never upsert another payload.
        $statement = BrowserAuthenticationSql::execute($this->database->get(), 'INSERT INTO sessions (id, remote_addr, access, data, user_id, user_agent) VALUES (?, ?, ?, ?, ?, ?)', [$id, $display['address'], time(), $data, $user, $display['agent']]);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('Authentication session insertion was not confirmed.');
        }
        return $this->written = true;
    }

    public function destroy(string $id): bool
    {
        BrowserAuthenticationSql::execute($this->database->get(), 'DELETE FROM sessions WHERE id = ?', [$id]);
        return true;
    }

    public function gc(int $max_lifetime): int
    {
        return 0;
    }

    // PHP 8.6 warns without it. Inside a save-handler call this is PHP's own
    // generator, so the ID format and entropy are unchanged.
    public function create_sid(): string
    {
        $id = session_create_id();
        if (!is_string($id)) throw new \RuntimeException('Session ID generation failed.');
        return $id;
    }

    public function validateId(string $id): bool
    {
        return $this->read($id) !== '';
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        return $this->write($id, $data);
    }
}
