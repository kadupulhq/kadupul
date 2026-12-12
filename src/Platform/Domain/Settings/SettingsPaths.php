<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Settings;

/**
 * The filesystem questions a settings save asks about Paths values. They only
 * look; nothing is opened, created or run.
 */
interface SettingsPaths
{
    public function isDirectory(string $path): bool;

    public function exists(string $path): bool;
}
