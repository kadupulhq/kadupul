<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\Port\LogFiles;
use Kadupul\Platform\Application\ReadModel\LogLine;
use Kadupul\Platform\Application\ReadModel\LogView;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\Log\LogFilters;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Reads and purges through the authenticated browser worker, where the native session keeps the filters. */
#[AsAlias(LogFiles::class)]
final readonly class LegacyLogFiles implements LogFiles
{
    public function __construct(private BrowserWorkerRunner $runner, private LegacyConfiguration $configuration) {}

    #[\Override]
    public function view(Actor $viewer, bool $administrator, LogFilters $filters): LogView
    {
        $result = $this->runner->run('legacy-log-view.php', [
            'page_path' => $this->page(),
            'administrator' => $administrator,
            'filters' => $filters->values,
            'clear' => $filters->clear,
        ], $viewer->id, 60, false);

        return self::read($result);
    }

    #[\Override]
    public function purge(Actor $administrator, string $filename): string
    {
        $result = $this->runner->run('legacy-log-purge.php', [
            'page_path' => $this->page(),
            'filename' => $filename,
        ], $administrator->id, 30, false, BrowserWorkerMode::Mutation);
        if (!is_string($result['outcome'] ?? null)) {
            throw new \RuntimeException('The log purge outcome could not be confirmed.');
        }

        return $result['outcome'];
    }

    private function page(): string
    {
        return rtrim((string) ($this->configuration->values()['url_path'] ?? '/'), '/') . '/about.php';
    }

    /** @param array<string, mixed> $result */
    private static function read(array $result): LogView
    {
        $files = $result['files'] ?? null;
        $rows = $result['rows'] ?? null;
        $filters = $result['filters'] ?? null;
        if (!is_array($files) || !array_is_list($files) || !array_all($files, static fn(mixed $file): bool => is_string($file))
            || !is_array($rows) || !array_is_list($rows)
            || !is_int($result['total'] ?? null) || !is_int($result['lines_per_page'] ?? null)
            || !is_bool($result['threshold'] ?? null) || !is_bool($result['limited'] ?? null)
            || !in_array($result['scope'] ?? null, [LogView::SCOPE_ADMIN, LogView::SCOPE_FILTERED, LogView::SCOPE_UNFILTERED], true)
            || !(is_string($result['regex_error'] ?? null) || ($result['regex_error'] ?? null) === null)
            || !is_array($filters) || !is_string($filters['filename'] ?? null) || !is_string($filters['rfilter'] ?? null)
            || !array_all(['page', 'tail_lines', 'message_type', 'refresh', 'reverse', 'matches'], static fn(string $key): bool => is_int($filters[$key] ?? null))) {
            throw new \RuntimeException('The log page could not be confirmed.');
        }
        $lines = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== 2 || !in_array($row[0], LogLine::CLASSES, true) || !is_string($row[1])) {
                throw new \RuntimeException('The log page could not be confirmed.');
            }
            $lines[] = new LogLine($row[0], LogLineMarkup::segments($row[1]));
        }

        return new LogView($files, $lines, $result['total'], max(1, $result['lines_per_page']), [
            'page' => $filters['page'], 'tail_lines' => $filters['tail_lines'], 'message_type' => $filters['message_type'],
            'filename' => $filters['filename'], 'refresh' => $filters['refresh'], 'reverse' => $filters['reverse'],
            'matches' => $filters['matches'], 'rfilter' => $filters['rfilter'],
        ], $result['threshold'], $result['scope'], $result['regex_error'], $result['limited']);
    }
}
