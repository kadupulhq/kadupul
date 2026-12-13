<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Legacy;

use Kadupul\Navigation\Application\Port\ExternalLinkPages;
use Kadupul\Navigation\Domain\ExternalLink;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\OperatorLog;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(ExternalLinkPages::class)]
final readonly class LegacyExternalLinkPages implements ExternalLinkPages
{
    public function __construct(
        private DatabaseConnection $database,
        private OperatorLog $log,
    ) {}

    #[\Override]
    public function find(int $id): ?ExternalLink
    {
        $query = $this->database->get()->prepare('SELECT id, sortorder, title, contentfile, style, extendedstyle, enabled, refresh FROM external_links WHERE id = ?');
        $query->execute([$id]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }
        // refresh is nullable with a NULL default, and link.php treated an
        // empty value as no automatic refresh.
        [$linkId, $order, $refresh] = [$row['id'] ?? null, $row['sortorder'] ?? null, $row['refresh'] ?? 0];
        [$title, $file, $style, $section] = [$row['title'] ?? null, $row['contentfile'] ?? null, $row['style'] ?? null, $row['extendedstyle'] ?? null];
        if (!is_numeric($linkId) || !is_numeric($order) || !is_numeric($refresh)
            || !is_string($title) || !is_string($file) || !is_string($style) || !is_string($section)) {
            throw new \RuntimeException('The external link could not be read.');
        }

        return new ExternalLink((int) $linkId, (int) $order, $title, $file, $style, $section, ($row['enabled'] ?? null) === 'on', (int) $refresh);
    }

    #[\Override]
    public function reportBlockedUrl(ExternalLink $link): void
    {
        $this->log->record('SECURITY', sprintf("External Link ID '%s' with Title '%s' attempted to inject an invalid URL and was blocked!", $link->id, $link->title));
    }
}
