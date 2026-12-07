<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Query;

use Kadupul\Platform\Application\Port\HelpTopics;
use Kadupul\Platform\Application\ReadModel\HelpPageLocation;
use Kadupul\Platform\Domain\Help\HelpPageName;

/** The page help button. The caller has admitted the viewer; no realm is required. */
final readonly class LocateHelpPage
{
    public function __construct(private HelpTopics $topics) {}

    public function __invoke(string $requested): HelpPageLocation
    {
        $page = HelpPageName::fromRequest($requested);

        return new HelpPageLocation($page, $this->topics->locate($page));
    }
}
