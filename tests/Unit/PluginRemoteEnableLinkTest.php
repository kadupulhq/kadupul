<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once __DIR__ . '/../Helpers/PestCodeCoverageCompatibility.php';
require_once __DIR__ . '/../Helpers/PluginCompatibilityNativeHarness.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A Remote Data Collector offers "Enable Plugin Locally" for a plugin that is
 * installed but inactive there, when the plugin declares a remote capability.
 * The capability test read the plugin list instead of the plugin, so the link
 * was never offered.
 */
final class PluginRemoteEnableLinkTest extends TestCase
{
    use \PestCodeCoverageCompatibility;

    #[DataProvider('plugins')]
    public function testRemoteCollectorOffersLocalEnableOnlyForRemoteCapablePlugins(int $poller, array $row, bool $offered): void
    {
        $row += ['directory' => 'fixture', 'infoname' => 'Fixture', 'status' => 1, 'remote_status' => 4];
        $result = PluginCompatibilityNativeHarness::run(['mode' => 'render', 'poller_id' => $poller, 'plugin_row' => $row], $this->getTestResultObject()->getCodeCoverage());
        self::assertSame($offered ? 1 : 0, substr_count($result['stdout'], 'mode=remote_enable&amp;id=fixture'), $result['stdout']);
    }

    public static function plugins(): array
    {
        return [
            'collect capability' => [2, ['capabilities' => 'remote_collect:1'], true],
            'poller capability' => [2, ['capabilities' => 'remote_poller:1'], true],
            'no capability' => [2, ['capabilities' => 'other:1'], false],
            'capabilities not reported' => [2, [], false],
            'active locally already' => [2, ['capabilities' => 'remote_collect:1', 'remote_status' => 1], false],
            'plugin disabled on the main' => [2, ['capabilities' => 'remote_collect:1', 'status' => 4], false],
            'main collector' => [1, ['capabilities' => 'remote_collect:1'], false],
        ];
    }
}
