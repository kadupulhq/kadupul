<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Navigation\Application\Port\ExternalLinkPages;
use Kadupul\Navigation\Domain\ExternalLink;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\OperatorLog;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(ExternalLinkPages::class)]
final readonly class LegacyExternalLinkPages implements ExternalLinkPages
{
    public function __construct(
        private DatabaseConnection $database,
        private BrowserWorkerRunner $runner,
        private LegacyConfiguration $configuration,
        private OperatorLog $log,
    ) {}

    #[\Override]
    public function find(int $id): ?ExternalLink
    {
        $query = $this->database->get()->prepare('SELECT id, sortorder, title, contentfile, style, extendedstyle, enabled, refresh FROM external_links WHERE id = ?');
        $query->execute([$id]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? new ExternalLink(
            (int) $row['id'],
            (int) $row['sortorder'],
            (string) $row['title'],
            (string) $row['contentfile'],
            (string) $row['style'],
            (string) $row['extendedstyle'],
            $row['enabled'] === 'on',
            (int) $row['refresh']
        ) : null;
    }

    #[\Override]
    public function content(Actor $viewer, int $id): ?string
    {
        $urlPath = rtrim((string) ($this->configuration->values()['url_path'] ?? '/'), '/');
        // The worker reads the link's file name itself; only its ID crosses.
        $result = $this->runner->run('legacy-external-link.php', ['page_path' => $urlPath . '/about.php', 'link_id' => $id], $viewer->id, 60, false);
        $found = $result['found'] ?? null;
        $html = $result['html'] ?? null;
        if (!is_bool($found) || !is_string($html)) {
            throw new \RuntimeException('The external link content could not be confirmed.');
        }

        return $found ? $html : null;
    }

    #[\Override]
    public function reportBlockedUrl(ExternalLink $link): void
    {
        $this->log->record('SECURITY', sprintf("External Link ID '%s' with Title '%s' attempted to inject an invalid URL and was blocked!", $link->id, $link->title));
    }
}
