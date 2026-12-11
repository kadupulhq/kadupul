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
        $path = $this->configuration->values()['url_path'] ?? '/';

        return rtrim(is_string($path) ? $path : '/', '/') . '/about.php';
    }

    /** @param array<string, mixed> $result */
    private static function read(array $result): LogView
    {
        $files = $result['files'] ?? null;
        $rows = $result['rows'] ?? null;
        $filters = $result['filters'] ?? null;
        $error = $result['regex_error'] ?? null;
        $scope = $result['scope'] ?? null;
        $total = $result['total'] ?? null;
        $perPage = $result['lines_per_page'] ?? null;
        $threshold = $result['threshold'] ?? null;
        $limited = $result['limited'] ?? null;
        if (!is_array($files) || !array_is_list($files) || !is_array($rows) || !array_is_list($rows)
            || !is_int($total) || !is_int($perPage) || !is_bool($threshold) || !is_bool($limited)
            || !is_string($scope) || !in_array($scope, [LogView::SCOPE_ADMIN, LogView::SCOPE_FILTERED, LogView::SCOPE_UNFILTERED], true)
            || ($error !== null && !is_string($error)) || !is_array($filters)) {
            throw new \RuntimeException('The log page could not be confirmed.');
        }
        $names = [];
        foreach ($files as $file) {
            if (!is_string($file)) {
                throw new \RuntimeException('The log page could not be confirmed.');
            }
            $names[] = $file;
        }
        $lines = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== 2 || !in_array($row[0], LogLine::CLASSES, true) || !is_string($row[1])) {
                throw new \RuntimeException('The log page could not be confirmed.');
            }
            $lines[] = new LogLine($row[0], LogLineMarkup::segments($row[1]));
        }

        return new LogView($names, $lines, $total, max(1, $perPage), [
            'page' => self::int($filters, 'page'), 'tail_lines' => self::int($filters, 'tail_lines'),
            'message_type' => self::int($filters, 'message_type'), 'filename' => self::string($filters, 'filename'),
            'refresh' => self::int($filters, 'refresh'), 'reverse' => self::int($filters, 'reverse'),
            'matches' => self::int($filters, 'matches'), 'rfilter' => self::string($filters, 'rfilter'),
        ], $threshold, $scope, $error, $limited);
    }

    /** @param array<mixed> $values */
    private static function int(array $values, string $key): int
    {
        $value = $values[$key] ?? null;

        return is_int($value) ? $value : throw new \RuntimeException('The log page could not be confirmed.');
    }

    /** @param array<mixed> $values */
    private static function string(array $values, string $key): string
    {
        $value = $values[$key] ?? null;

        return is_string($value) ? $value : throw new \RuntimeException('The log page could not be confirmed.');
    }
}
