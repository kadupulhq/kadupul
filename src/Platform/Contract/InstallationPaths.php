<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Contract;

/** URLs below the configured installation root (url_path), where legacy pages live. */
interface InstallationPaths
{
    /** @param string $relativePath such as "index.php" */
    public function path(string $relativePath): string;
}
