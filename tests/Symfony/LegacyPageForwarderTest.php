<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\KernelInterface;

final class LegacyPageForwarderTest extends TestCase
{
    #[DataProvider('scripts')]
    public function testPreservesPostQueryCookieAndSubdirectory(string $script, string $route): void
    {
        $original = Request::create('https://monitor.invalid/console/' . $script . '?action=edit&filter=red', 'POST', ['selected_items' => 'expired'], ['Cacti' => 'opaque'], [], [
            'SCRIPT_FILENAME' => '/srv/kadupul/' . $script, 'SCRIPT_NAME' => '/console/' . $script, 'PHP_SELF' => '/console/' . $script,
        ], 'raw request body');
        $original->query->set('action', 'edit');
        $original->query->set('filter', 'red');
        $file = new UploadedFile(__FILE__, 'forwarder.txt', 'text/plain', null, true);
        $original->files->set('import_file', $file);
        $original->server->set('HTTP_ORIGIN', 'https://monitor.invalid');
        $forwarded = LegacyPageForwarder::request($original, '/srv/kadupul', $route);
        self::assertSame('/console/app.php', $forwarded->getBaseUrl());
        self::assertSame($route, $forwarded->getPathInfo());
        self::assertSame('POST', $forwarded->getMethod());
        self::assertSame('raw request body', $forwarded->getContent());
        self::assertSame(['action' => 'edit', 'filter' => 'red'], $forwarded->query->all());
        self::assertSame('expired', $forwarded->request->get('selected_items'));
        self::assertSame($file, $forwarded->files->get('import_file'));
        self::assertSame('https://monitor.invalid', $forwarded->headers->get('Origin'));
        self::assertSame('opaque', $forwarded->cookies->get('Cacti'));
        self::assertSame('/srv/kadupul/app.php', $forwarded->server->get('SCRIPT_FILENAME'));
        self::assertSame('/console/' . $script, $original->getBaseUrl());
    }

    public static function scripts(): array
    {
        return [
            ['about.php', '/about/legacy'],
            ['aggregate_graphs.php', '/management/aggregate-graphs/legacy'],
            ['auth_profile.php', '/account/profile/legacy'],
            ['automation_graph_rules.php', '/automation/graph-rules/legacy'],
            ['automation_networks.php', '/automation/networks/legacy'],
            ['automation_devices.php', '/automation/discovered-devices/legacy'],
            ['automation_snmp.php', '/automation/snmp-options/legacy'],
            ['automation_templates.php', '/automation/templates/legacy'],
            ['automation_tree_rules.php', '/automation/tree-rules/legacy'],
            ['cdef.php', '/graph-definitions/cdefs/legacy'],
            ['clog.php', '/logs/legacy'],
            ['clog_user.php', '/logs/user/legacy'],
            ['color.php', '/graphing/colors/legacy'],
            ['data_input.php', '/data-inputs/legacy'],
            ['data_queries.php', '/data-collection/queries/legacy'],
            ['data_source_profiles.php', '/graphing/data-source-profiles/legacy'],
            ['data_sources.php', '/management/data-sources/legacy'],
            ['data_templates.php', '/templates/data-sources/legacy'],
            ['gprint_presets.php', '/graphing/gprint-presets/legacy'],
            ['graphs.php', '/management/graphs/legacy'],
            ['graphs_items.php', '/management/graphs/items/legacy'],
            ['graphs_new.php', '/graphing/create/legacy'],
            ['aggregate_templates.php', '/templates/aggregates/legacy'],
            ['host_templates.php', '/templates/devices/legacy'],
            ['graph_templates.php', '/templates/graphs/legacy'],
            ['graph_templates_inputs.php', '/graphing/graph-templates/inputs/legacy'],
            ['graph_templates_items.php', '/templates/graphs/items/legacy'],
            ['help.php', '/help/legacy'],
            ['host.php', '/inventory/devices/legacy'],
            ['link.php', '/links/view/legacy'],
            ['links.php', '/links/legacy'],
            ['settings.php', '/legacy/settings'],
            ['reports_admin.php', '/reports/admin/legacy'],
            ['reports_user.php', '/reports/user/legacy'],
            ['managers.php', '/utilities/notification-receivers/legacy'],
            ['pollers.php', '/data-collection/collectors/legacy'],
            ['package_import.php', '/templates/packages/legacy'],
            ['plugins.php', '/plugins/legacy'],
            ['sites.php', '/inventory/sites/legacy'],
            ['templates_export.php', '/templates/export/legacy'],
            ['templates_import.php', '/templates/import/legacy'],
            ['tree.php', '/graphing/trees/legacy'],
            ['user_admin.php', '/administration/users/legacy'],
            ['user_domains.php', '/administration/domains/legacy'],
            ['user_group_admin.php', '/administration/user-groups/legacy'],
            ['vdef.php', '/graph-definitions/vdefs/legacy'],
        ];
    }

    public function testEveryForwardingShimUsesTheSharedForwarder(): void
    {
        $root = dirname(__DIR__, 2);
        $lines = file($root . '/tests/security/baselines/entry_points.baseline.tsv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        $shims = [];
        foreach (array_slice($lines, 1) as $line) {
            [$entry, $gate, $detail] = array_pad(explode("\t", rtrim($line, "\r")), 3, '');
            if (str_contains($entry, '/') || $gate !== 'symfony:forward') {
                continue;
            }
            self::assertMatchesRegularExpression('~\Aforwards to app\.php/[a-z0-9/-]+\z~', $detail, $entry);
            $shims[$entry] = substr($detail, strlen('forwards to '));
        }
        self::assertNotEmpty($shims);
        foreach ($shims as $entry => $fixedUri) {
            $source = file_get_contents($root . '/' . $entry);
            self::assertIsString($source, $entry);
            self::assertStringContainsString('LegacyPageForwarder::run(', $source, $entry);
            self::assertStringNotContainsString('createFromGlobals', $source, $entry);
            self::assertStringContainsString("'" . $fixedUri . "'", $source, $entry);
        }
    }

    public function testRootDeploymentUsesRootFrontController(): void
    {
        $request = LegacyPageForwarder::request(Request::create('/about.php'), '/srv/kadupul', '/about/legacy');
        self::assertSame('/app.php', $request->getBaseUrl());
        self::assertSame('/about/legacy', $request->getPathInfo());
        self::assertSame('GET', $request->getMethod());
    }

    public function testInvalidForwardUriNeverDispatchesKernel(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects(self::never())->method('handle');
        $this->expectException(\InvalidArgumentException::class);
        LegacyPageForwarder::run($kernel, '/srv/kadupul', 'https://external.invalid');
    }

    public function testRejectsExternalOrQueryBearingRoute(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LegacyPageForwarder::request(Request::create('/'), '/srv/kadupul', '//evil.invalid/?x=1');
    }
}
