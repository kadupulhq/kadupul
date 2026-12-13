<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Application\Port;

use Kadupul\Navigation\Domain\ExternalLink;

/** Reading one External Link for display, enabled or not, as link.php did. */
interface ExternalLinkPages
{
    public function find(int $id): ?ExternalLink;

    /** Records a stored URL that failed validation, as link.php logged it to the SECURITY category. */
    public function reportBlockedUrl(ExternalLink $link): void;
}
