<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Doctrine\DBAL\Connection;
use Kadupul\Platform\Application\Port\RrdFileInventory;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Kadupul\Platform\Domain\RrdCleaner\RrdFileRecord;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The listing rrdcleaner.php's get_files() made: the RRA directory, or the
 * RRDtool proxy's rrd-list when the proxy stores the files. Only names,
 * sizes and modification times are read; no file is opened or changed.
 */
#[AsAlias(RrdFileInventory::class)]
final readonly class LegacyRrdFileInventory implements RrdFileInventory
{
    public const string MARKER = 'KADUPUL_RRD_FILE_LIST_RESULT';

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        #[Autowire(service: 'kadupul.web_legacy_worker')]
        private LegacyWorkerRunner $worker,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
        // A proxy listing of many files can take a while; it is still bounded.
        private float $proxyTimeout = 300.0,
    ) {}

    public function files(): iterable
    {
        $rraPath = $this->projectDir . '/rra';
        if ((bool) $this->setting('storage_location')) {
            $run = $this->worker->run('legacy-rrd-file-list.php', self::MARKER, [], $this->proxyTimeout);
            $status = $run['result']['status'] ?? null;
            if ($run['ok'] && is_string($run['result']['listing'] ?? null)) {
                return self::proxyFiles($run['result']['listing'], $rraPath . '/');
            }
            // config.php forces local storage, so rrd-list has no proxy to ask.
            if ($status !== 'local') {
                throw new \RuntimeException('The RRDtool proxy file listing is unavailable.');
            }
        }
        $archive = $this->setting('rrd_archive');
        return self::localFiles($rraPath, is_string($archive) ? $archive : '');
    }

    /**
     * rrd-list answers "path,size,mtime" lines separated by CRLF. A line that
     * does not have that shape is skipped rather than recorded half read.
     *
     * @return list<RrdFileRecord>
     */
    public static function proxyFiles(string $listing, string $rraPrefix): array
    {
        $files = [];
        foreach (explode("\r\n", $listing) as $line) {
            $fields = explode(',', $line);
            if (count($fields) !== 3 || preg_match('/\A[0-9]{1,18}\z/D', $fields[1]) !== 1 || preg_match('/\A[0-9]{1,18}\z/D', $fields[2]) !== 1) {
                continue;
            }
            $name = str_replace($rraPrefix, '', $fields[0]);
            if ($name !== '' && strlen($name) <= RrdFileRecord::MAX_NAME_BYTES) {
                $files[] = new RrdFileRecord($name, (int) $fields[1], (int) $fields[2]);
            }
        }
        return $files;
    }

    /**
     * Every file under the RRA directory whose path ends in "rrd", except
     * those in an archive directory kept inside it. Symbolic links to
     * directories are not followed. A directory that cannot be read stops
     * the scan, so an incomplete listing never replaces the last one.
     *
     * @return \Generator<int, RrdFileRecord>
     */
    public static function localFiles(string $rraPath, string $archivePath): \Generator
    {
        $prefix = rtrim($rraPath, '/') . '/';
        // As get_files() did: an archive configured inside the RRA directory is skipped by its base name.
        $archive = $archivePath !== '' && str_contains($archivePath, $prefix) ? basename($archivePath) . '/' : null;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($prefix, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );
            // The directory iterator's default CURRENT_AS_FILEINFO mode yields SplFileInfo.
            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                $path = $file->getPathname();
                if (!str_ends_with($path, 'rrd') || !$file->isFile() || ($archive !== null && str_contains($path, $archive))) {
                    continue;
                }
                $name = substr($path, strlen($prefix));
                // Longer names do not fit the scan table; a truncated name could name another file.
                if ($name === '' || strlen($name) > RrdFileRecord::MAX_NAME_BYTES) {
                    continue;
                }
                $bytes = $file->getSize();
                $modified = $file->getMTime();
                yield new RrdFileRecord($name, $bytes === false ? 0 : $bytes, $modified === false ? 0 : $modified);
            }
        } catch (\UnexpectedValueException | \RuntimeException $error) {
            throw new \RuntimeException('The RRA directory could not be read completely.', 0, $error);
        }
    }

    private function setting(string $name): mixed
    {
        return $this->database->fetchOne('SELECT value FROM settings WHERE name = ?', [$name]);
    }
}
