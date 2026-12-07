<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Legacy;

/**
 * The checks and starts automation_networks.php's Discover Now made, for
 * bin/legacy-network-discover.php. The worker supplies the legacy calls, so
 * this class runs only inside the legacy bootstrap.
 */
final readonly class LegacyDiscoveryStart
{
    private const int MAX_NETWORKS = 100;
    private const int MAX_ID = 4294967295;

    /**
     * @param int $localPoller the collector this installation is ($config['poller_id'])
     * @param string $urlPath the installation's URL path ($config['url_path'])
     * @param \Closure(): mixed $read reads the worker's JSON command
     * @param \Closure(int): void $begin runs as the actor, with database errors thrown
     * @param \Closure(int): mixed $network the network's enabled and poller_id columns, as db_fetch_row_prepared() returns them
     * @param \Closure(int): mixed $processes the network's automation_processes row count
     * @param \Closure(string): mixed $option read_config_option()
     * @param \Closure(string, list<string>): mixed $background exec_background()
     * @param \Closure(int, string): mixed $remote call_remote_data_collector() for the poller and URL
     * @param \Closure(): mixed $pause the wait before the list is shown again
     */
    public function __construct(
        private int $localPoller,
        private string $urlPath,
        private \Closure $read,
        private \Closure $begin,
        private \Closure $network,
        private \Closure $processes,
        private \Closure $option,
        private \Closure $background,
        private \Closure $remote,
        private \Closure $pause,
    ) {}

    /** @return array{status: 'ok', networks: array<int, string>}|array{status: 'failed'} */
    public function run(): array
    {
        try {
            [$actor, $ids, $debug] = self::command(($this->read)());
            ($this->begin)($actor);
            $outcomes = [];
            foreach ($ids as $id) {
                $outcomes[$id] = $this->start($id, $debug);
            }
            // As on the legacy page, give the started processes time to register before the list is shown.
            if (in_array(LegacyDiscoveryLauncher::STARTED, $outcomes, true)) {
                ($this->pause)();
            }
            return ['status' => 'ok', 'networks' => $outcomes];
        } catch (\Throwable) {
            return ['status' => 'failed'];
        }
    }

    /** @return array{int, non-empty-list<int>, bool} */
    public static function command(mixed $command): array
    {
        $ids = is_array($command) ? ($command['networks'] ?? null) : null;
        if (!is_array($command) || array_diff(array_keys($command), ['actor', 'networks', 'debug']) !== []
            || !is_int($command['actor'] ?? null) || $command['actor'] < 1 || !is_bool($command['debug'] ?? null)
            || !is_array($ids) || $ids === [] || count($ids) > self::MAX_NETWORKS || !array_is_list($ids)
            || array_filter($ids, static fn(mixed $id): bool => !is_int($id) || $id < 1 || $id > self::MAX_ID) !== []) {
            throw new \InvalidArgumentException('Invalid command');
        }
        /** @var non-empty-list<int> $ids */
        return [$command['actor'], $ids, $command['debug']];
    }

    private function start(int $id, bool $debug): string
    {
        $network = ($this->network)($id);
        if (!is_array($network) || $network === []) {
            return LegacyDiscoveryLauncher::MISSING;
        }
        if (($network['enabled'] ?? null) !== 'on') {
            return LegacyDiscoveryLauncher::DISABLED;
        }
        $processes = ($this->processes)($id);
        if (is_numeric($processes) && (int) $processes > 0) {
            return LegacyDiscoveryLauncher::RUNNING;
        }
        $poller = is_numeric($network['poller_id'] ?? null) ? (int) $network['poller_id'] : 0;
        if ($poller === $this->localPoller) {
            $argv = ['-q', self::text(($this->option)('path_webroot')) . '/poller_automation.php', '--network=' . $id, '--force'];
            if ($debug) {
                $argv[] = '--debug';
            }
            ($this->background)(self::text(($this->option)('path_php_binary')), $argv);
            return LegacyDiscoveryLauncher::STARTED;
        }
        // remote_agent.php answers a started discovery with an empty body, so only a failed
        // request (false) shows the collector did not answer; legacy ignored it.
        $answered = ($this->remote)($poller, $this->urlPath . 'remote_agent.php?action=discover&network=' . $id . ($debug ? '&debug=true' : ''));
        return $answered === false ? LegacyDiscoveryLauncher::UNREACHABLE : LegacyDiscoveryLauncher::STARTED;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
