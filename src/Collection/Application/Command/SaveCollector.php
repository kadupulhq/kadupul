<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Application\Command;

use Kadupul\Collection\Application\Port\CollectorAddressResolver;
use Kadupul\Collection\Application\Port\CollectorEditor;
use Kadupul\Collection\Domain\CollectorAddresses;
use Kadupul\Collection\Domain\CollectorChange;

/**
 * Saves a Data Collector as pollers.php's form_save() did. The name lookups
 * run before the write transaction, so slow DNS never holds its locks; the
 * editor compares their results with the other collectors inside it.
 */
final readonly class SaveCollector
{
    public const string INSECURE = 'WARNING: Use of Data Collector Hostname \'%hostname%\' is insecure! Use either a fully qualified domain name or IP address to avoid equivalent hosts from other domains accessing this service';

    public function __construct(
        private CollectorEditor $editor,
        private CollectorAddressResolver $resolver,
    ) {}

    /**
     * @return list<string> warnings to show with the saved collector, as untranslated keys
     * @throws \InvalidArgumentException when the save is refused
     */
    public function __invoke(int $actorId, int $id, CollectorChange $change, string $revision): array
    {
        $hostname = (string) $change->settings['hostname'];
        $databaseHost = $change->isRemote() ? (string) $change->settings['dbhost'] : null;
        $this->editor->save($actorId, $id, $change, $revision, $this->addresses($hostname), $databaseHost === null ? null : $this->addresses($databaseHost));
        // Legacy warned and still saved.
        return !CollectorAddresses::isAddress($hostname) && !str_contains($hostname, '.') ? [self::INSECURE] : [];
    }

    private function addresses(string $host): CollectorAddresses
    {
        return CollectorAddresses::of($host, $this->resolver->reverse(...), $this->resolver->forward(...), $this->resolver->records(...));
    }
}
