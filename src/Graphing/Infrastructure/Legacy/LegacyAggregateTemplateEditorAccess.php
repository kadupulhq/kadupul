<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Platform\Contract\DatabaseConnection;

/**
 * The console account rules with the Aggregate Templates realm, which
 * include/global_arrays.php assigns to aggregate_templates.php. The worker that
 * writes repeats the check under locks inside its transaction.
 */
final readonly class LegacyAggregateTemplateEditorAccess implements AggregateTemplateEditorAccess
{
    public const int CONSOLE_REALM = 8;
    public const int REALM_ID = 5;

    public function __construct(private ConsoleAccess $console, private DatabaseConnection $database) {}

    #[\Override]
    public function authorize(): Actor
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new AggregateTemplateAccessDenied(true);
        }
        if (!$this->accountAllows($actor->id) || !$this->hasRealm($actor->id, self::CONSOLE_REALM) || !$this->hasRealm($actor->id, self::REALM_ID)) {
            throw new AggregateTemplateAccessDenied(false);
        }

        return $actor;
    }

    private function accountAllows(int $actorId): bool
    {
        $db = $this->database->get();
        $query = $db->prepare('SELECT id, username, enabled, locked, must_change_password, password_change FROM user_auth WHERE id = ?');
        $query->execute([$actorId]);
        $user = $query->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($user) || $user['enabled'] !== 'on' || $user['locked'] === 'on') {
            return false;
        }
        $auth = $this->setting($db, 'auth_method');
        if ($auth !== false && !in_array((int) $auth, [1, 2, 3, 4], true)) {
            return false;
        }
        if (($user['must_change_password'] ?? '') === 'on' && ($auth === false || (int) $auth === 1) && $user['password_change'] === 'on') {
            return false;
        }
        $guest = $this->setting($db, 'guest_user');

        return $actorId !== (int) $guest && $user['username'] !== $guest;
    }

    /** The stored value, or false when the setting is absent. */
    private function setting(\PDO $db, string $name): string|false
    {
        $query = $db->prepare('SELECT value FROM settings WHERE name = ?');
        $query->execute([$name]);
        $value = $query->fetchColumn();

        return is_string($value) || is_int($value) ? (string) $value : false;
    }

    private function hasRealm(int $actorId, int $realmId): bool
    {
        $db = $this->database->get();
        $query = $db->prepare('SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = ?');
        $query->execute([$actorId, $realmId]);
        if ($query->fetchColumn() !== false) {
            return true;
        }
        $query = $db->prepare("SELECT r.realm_id FROM user_auth_group_realm r
            INNER JOIN user_auth_group_members m ON m.group_id = r.group_id
            INNER JOIN user_auth_group g ON g.id = r.group_id
            WHERE g.enabled = 'on' AND m.user_id = ? AND r.realm_id = ? LIMIT 1");
        $query->execute([$actorId, $realmId]);

        return $query->fetchColumn() !== false;
    }
}
