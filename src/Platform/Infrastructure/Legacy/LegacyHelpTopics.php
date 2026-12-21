<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Application\Port\HelpTopics;
use Kadupul\Platform\Application\ReadModel\HelpTopic;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\PlatformConfiguration;

/** Reuse the existing documentation map and the Local Page Help Only setting. */
final readonly class LegacyHelpTopics implements HelpTopics
{
    private const array TOPICS = [
        'Get started' => 'Devices.html',
        'Graphs' => 'Graphs.html',
        'Templates' => 'Graph-Templates.html',
        'Data queries' => 'Data-Queries.html',
        'Remote data collectors' => 'Data-Collectors.html',
        'Users and permissions' => 'User-Management.html',
        'Plugins' => 'Plugins.html',
        'Troubleshoot missing data' => 'Data-Debug.html',
    ];

    public function __construct(private PlatformConfiguration $platform, private DatabaseConnection $database, private InstallationConfiguration $configuration) {}

    public function all(): array
    {
        $local = $this->localOnly();
        $topics = [];
        foreach (self::TOPICS as $label => $page) {
            $topics[] = new HelpTopic($label, $this->url($page, $local));
        }

        return $topics;
    }

    public function locate(string $page): ?string
    {
        return $this->url($page, $this->localOnly());
    }

    private function localOnly(): bool
    {
        $statement = $this->database->get()->query("SELECT value FROM settings WHERE name = 'local_documentation'");

        return $statement !== false && $statement->fetchColumn() === 'on';
    }

    private function url(string $page, bool $local): ?string
    {
        if ($local) {
            // A base name only, so the docs directory is the only one read.
            return $page !== '' && $page === basename($page) && is_file($this->platform->basePath . '/docs/' . $page)
                ? $this->configuration->urlPath() . '/docs/' . $page : null;
        }
        require_once __DIR__ . '/../../../../lib/documentation.php';

        return \cacti_documentation_url($page);
    }
}
