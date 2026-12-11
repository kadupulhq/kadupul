<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ViewerAccess;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Accepts the configured guest only through a session it already holds, with
 * the same credential binding every native session carries, while the guest
 * account exists, is enabled and is not locked. Every other session goes to
 * AuthenticatedAccess, which refuses guests.
 */
#[AsAlias(ViewerAccess::class)]
final readonly class LegacyViewerAccess implements ViewerAccess
{
    public function __construct(
        private SharedSession $session,
        private DatabaseConnection $database,
        private AuthenticatedAccess $authenticated,
    ) {}

    #[\Override]
    public function viewer(): ?Actor
    {
        return $this->fromSnapshot($this->session->read());
    }

    #[\Override]
    public function isGuest(Actor $actor): bool
    {
        return $this->guest($actor->id) !== false;
    }

    /**
     * Decides from the native session's values; viewer() passes the request's.
     *
     * @param array<array-key, mixed> $snapshot
     */
    public function fromSnapshot(array $snapshot): ?Actor
    {
        if (array_key_exists('sess_change_password', $snapshot)) {
            return null;
        }
        $guest = $this->guest($snapshot['sess_user_id'] ?? null);
        if ($guest === false) {
            return $this->authenticated->authenticatedActor();
        }
        $binding = $snapshot['sess_user_credential'] ?? null;
        if ($guest === null || !is_string($binding) || preg_match('/\A[a-f0-9]{64}\z/D', $binding) !== 1) {
            return null;
        }
        require_once dirname(__DIR__, 4) . '/lib/auth.php';

        return hash_equals(\auth_session_credential_generation($guest['id'], $guest['password'], $this->database->get()), $binding)
            ? new Actor($guest['id'], $guest['username']) : null;
    }

    /**
     * @return array{id: int, username: string, password: string}|false|null
     *     false when the session is not the guest's, null when it is but the
     *     guest may not be served
     */
    private function guest(mixed $sessionUser): array|false|null
    {
        if (!is_int($sessionUser) && !(is_string($sessionUser) && preg_match('/\A[1-9][0-9]{0,9}\z/D', $sessionUser) === 1)) {
            return false;
        }
        $id = (int) $sessionUser;
        $pdo = $this->database->get();
        $setting = $pdo->query("SELECT value FROM settings WHERE name = 'guest_user'");
        $guest = $setting === false ? false : $setting->fetchColumn();
        if (!is_string($guest) || $guest === '' || $guest === '0') {
            return false;
        }
        // get_guest_account() matches the setting as a username or an ID.
        $query = $pdo->prepare('SELECT id, username, password, enabled, locked FROM user_auth WHERE username = ? OR id = ? ORDER BY id LIMIT 1');
        $query->execute([$guest, ctype_digit($guest) ? (int) $guest : 0]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_numeric($row['id'] ?? null) || (int) $row['id'] !== $id) {
            return false;
        }
        $method = $pdo->query("SELECT value FROM settings WHERE name = 'auth_method'");
        $method = $method === false ? false : $method->fetchColumn();
        if ($method !== false && (!is_scalar($method) || !in_array((int) $method, [1, 2, 3, 4], true))
            // As cacti_auth_transition() admits it, a guest serves while
            // disabled for sign-in; a locked guest is refused.
            || $row['locked'] === 'on' || !is_string($row['password']) || !is_string($row['username'])) {
            return null;
        }

        return ['id' => $id, 'username' => $row['username'], 'password' => $row['password']];
    }
}
