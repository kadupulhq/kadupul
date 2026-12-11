<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\Platform\Domain\Settings\SettingsPage;

/**
 * The settings tabs and fields as include/global_settings.php and the
 * config_settings plugin hooks declare them, read for one signed-in actor.
 */
interface SettingsCatalog
{
    /**
     * @param string|null $tab null opens the tab this session used last, as settings.php did
     */
    public function page(int $actorId, ?string $tab): SettingsPage;
}
