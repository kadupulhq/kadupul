<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

use Kadupul\IdentityAccess\Domain\AccountProfileState;

interface AccountProfileGateway
{
    public function find(int $actorId, string $tab = 'general', bool $https = false): AccountProfileState;

    public function verifyPageToken(string $token, bool $https = false): bool;

    /**
     * @param array<string, string> $settings
     */
    public function save(int $actorId, string $tab, string $fullName, string $emailAddress, array $settings): void;

    public function resetAll(int $actorId, string $tab): void;

    public function resetSetting(int $actorId, string $tab, string $settingName): void;

    public function updateSetting(int $actorId, string $tab, string $name, string $value): void;

    public function logoutEverywhere(int $actorId): bool;
}
