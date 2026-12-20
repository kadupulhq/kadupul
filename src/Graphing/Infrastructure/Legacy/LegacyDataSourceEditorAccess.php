<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\DataSourceEditorAccess;
use Kadupul\Graphing\Application\Query\DataSourceAccessDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(DataSourceEditorAccess::class)]
final readonly class LegacyDataSourceEditorAccess implements DataSourceEditorAccess
{
    public const int CONSOLE_REALM = 8;
    public const int REALM_ID = 3;

    public function __construct(private ConsoleAccess $console, private DatabaseConnection $database) {}

    #[\Override]
    public function authorize(): Actor
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new DataSourceAccessDenied(true);
        }
        if (!$this->accountAllows($actor->id) || !$this->hasRealm($actor->id, self::CONSOLE_REALM) || !$this->hasRealm($actor->id, self::REALM_ID)) {
            throw new DataSourceAccessDenied(false);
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
        $groupQuery = $db->prepare('SELECT gr.realm_id FROM user_auth_group_realm gr INNER JOIN user_auth_group_members gm ON gm.group_id = gr.group_id INNER JOIN user_auth_group g ON g.id = gm.group_id WHERE gm.user_id = ? AND gr.realm_id = ? AND g.enabled = ?');
        $groupQuery->execute([$actorId, $realmId, 'on']);

        return $groupQuery->fetchColumn() !== false;
    }
}
