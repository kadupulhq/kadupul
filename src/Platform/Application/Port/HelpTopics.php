<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\Platform\Application\ReadModel\HelpTopic;

interface HelpTopics
{
    /** @return list<HelpTopic> */
    public function all(): array;

    /**
     * Where one documentation page opens: the online map, or the local copy
     * when Local Page Help Only is on.
     *
     * @param string $page a base file name such as Devices.html
     * @return string|null null when only local help is allowed and the page is not installed
     */
    public function locate(string $page): ?string;
}
