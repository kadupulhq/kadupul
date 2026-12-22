<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony;

use Kadupul\IdentityAccess\Domain\UserAdminEdit;
use Kadupul\IdentityAccess\Domain\UserGroupEdit;
use Kadupul\Navigation\Contract\Administration\ListScreen;

/**
 * The two kinds of record that hold permissions, and what their pages name
 * differently. The value is the translation domain and the prefix of the routes
 * and CSRF token ids.
 */
enum PrincipalKind: string
{
    case User = 'user_admin';
    case Group = 'user_group';

    private const array MESSAGES = [
        'user_admin' => [
            'not_found' => 'User not found.',
            'stale' => 'The User changed since you opened this page. Reload before retrying.',
            'unavailable' => 'Unable to load the User. Reload before retrying.',
            'invalid_filter' => 'Invalid User filter.',
            'invalid_tab' => 'Invalid User editor tab.',
            'invalid_submission' => 'Invalid User submission.',
            'invalid_revision' => 'Invalid User revision.',
            'invalid_permission_request' => 'Invalid User permission request.',
            'invalid_settings' => 'Invalid User settings submission.',
            'unsupported_section' => 'Unsupported User permission section.',
            'nothing_selected' => 'Select at least one User.',
            'selected_not_found' => 'One or more selected Users no longer exist.',
            'selected_stale' => 'One or more selected Users changed since you opened this page. Reload before retrying.',
            'list_unavailable' => 'Unable to load Users. Reload before retrying.',
            'invalid_action' => 'Invalid User action request.',
            'invalid_revision_map' => 'Invalid User revision map.',
            'expired_form' => 'This User form has expired. Open Users again and use the current editor.',
            'invalid_link' => 'Invalid User link.',
            'use_current_forms' => 'Open Users and use their current forms.',
        ],
        'user_group' => [
            'not_found' => 'User Group not found.',
            'stale' => 'The User Group changed since you opened this page. Reload before retrying.',
            'unavailable' => 'Unable to load the User Group. Reload before retrying.',
            'invalid_filter' => 'Invalid User Group filter.',
            'invalid_tab' => 'Invalid User Group editor tab.',
            'invalid_submission' => 'Invalid User Group submission.',
            'invalid_revision' => 'Invalid User Group revision.',
            'invalid_permission_request' => 'Invalid User Group permission request.',
            'invalid_settings' => 'Invalid User Group settings submission.',
            'unsupported_section' => 'Unsupported User Group permission section.',
            'nothing_selected' => 'Select at least one User Group.',
            'selected_not_found' => 'One or more selected User Groups no longer exist.',
            'selected_stale' => 'One or more selected User Groups changed since you opened this page. Reload before retrying.',
            'list_unavailable' => 'Unable to load User Groups. Reload before retrying.',
            'invalid_action' => 'Invalid User Group action request.',
            'invalid_revision_map' => 'Invalid User Group revision map.',
            'expired_form' => 'This User Group form has expired. Open User Groups again and use the current editor.',
            'invalid_link' => 'Invalid User Group link.',
            'use_current_forms' => 'Open User Groups and use their current forms.',
        ],
    ];

    /** @param key-of<self::MESSAGES['user_admin']> $name */
    public function message(string $name): string
    {
        return self::MESSAGES[$this->value][$name];
    }

    /** A route or CSRF token id of this kind, such as user_admin_edit. */
    public function id(string $name): string
    {
        return $this->value . '_' . $name;
    }

    public function listRoute(): string
    {
        return match ($this) {
            self::User => 'admin_users',
            self::Group => 'admin_user_groups',
        };
    }

    public function listScreen(): ListScreen
    {
        return match ($this) {
            self::User => ListScreen::Users,
            self::Group => ListScreen::UserGroups,
        };
    }

    public function maxId(): int
    {
        return match ($this) {
            self::User => UserAdminEdit::ID_MAX,
            self::Group => UserGroupEdit::ID_MAX,
        };
    }

    public function maxSelection(): int
    {
        return match ($this) {
            self::User => UserAdminEdit::MAX_SELECTION,
            self::Group => UserGroupEdit::MAX_SELECTION,
        };
    }

    public function hasTab(string $tab): bool
    {
        return in_array($tab, match ($this) {
            self::User => UserAdminEdit::TABS,
            self::Group => UserGroupEdit::TABS,
        }, true);
    }
}
