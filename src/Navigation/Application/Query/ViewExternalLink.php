<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Navigation\Application\Query;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Navigation\Application\Port\ExternalLinkPages;
use Kadupul\Navigation\Application\ReadModel\ExternalLinkView;

/** link.php's page. The caller has admitted the viewer and its realm for this link. */
final readonly class ViewExternalLink
{
    // link.php's test for a stored URL rather than a content file name.
    private const string URL = '/^((((ht|f)tp(s?))\:\/\/){1}\S+)/i';

    public function __construct(private ExternalLinkPages $pages) {}

    /** @return ExternalLinkView|null null when no link has this ID */
    public function __invoke(Actor $viewer, int $id): ?ExternalLinkView
    {
        $link = $this->pages->find($id);
        if ($link === null) {
            return null;
        }
        if (preg_match(self::URL, $link->contentfile) === 1) {
            if (filter_var($link->contentfile, FILTER_VALIDATE_URL) !== false) {
                return new ExternalLinkView($link, ExternalLinkView::FRAME);
            }
            $this->pages->reportBlockedUrl($link);

            return new ExternalLinkView($link, ExternalLinkView::BLOCKED);
        }
        $html = $this->pages->content($viewer, $id);

        return $html === null ? new ExternalLinkView($link, ExternalLinkView::MISSING) : new ExternalLinkView($link, ExternalLinkView::CONTENT, $html);
    }
}
