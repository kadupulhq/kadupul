<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Application\Port;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Navigation\Domain\ExternalLink;

/** Reading one External Link for display, enabled or not, as link.php did. */
interface ExternalLinkPages
{
    public function find(int $id): ?ExternalLink;

    /**
     * Runs an installed content file below include/content. Content files are
     * trusted PHP the operator installed, executed with the installation's
     * privileges; nothing sandboxes them.
     *
     * @return string|null the printed HTML, or null when the file is missing or outside include/content
     * @throws \RuntimeException when the outcome could not be confirmed
     */
    public function content(Actor $viewer, int $id): ?string;

    /** Records a stored URL that failed validation, as link.php logged it to the SECURITY category. */
    public function reportBlockedUrl(ExternalLink $link): void;
}
