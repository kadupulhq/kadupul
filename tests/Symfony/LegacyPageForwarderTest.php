<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyPageForwarder;

use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

test('preserves post query cookie and subdirectory', function (string $script, string $route): void {
    $original = Request::create('https://monitor.invalid/console/' . $script . '?action=edit&filter=red', 'POST', ['selected_items' => 'expired'], ['Cacti' => 'opaque'], [], [
        'SCRIPT_FILENAME' => '/srv/kadupul/' . $script, 'SCRIPT_NAME' => '/console/' . $script, 'PHP_SELF' => '/console/' . $script,
    ], 'raw request body');
    $original->query->set('action', 'edit');
    $original->query->set('filter', 'red');
    $file = new UploadedFile(__FILE__, 'forwarder.txt', 'text/plain', null, true);
    $original->files->set('import_file', $file);
    $original->server->set('HTTP_ORIGIN', 'https://monitor.invalid');
    $forwarded = LegacyPageForwarder::request($original, '/srv/kadupul', $route);
    expect($forwarded->getBaseUrl())->toBe('/console/app.php')
        ->and($forwarded->getPathInfo())->toBe($route)
        ->and($forwarded->getMethod())->toBe('POST')
        ->and($forwarded->getContent())->toBe('raw request body')
        ->and($forwarded->query->all())->toBe(['action' => 'edit', 'filter' => 'red'])
        ->and($forwarded->request->get('selected_items'))->toBe('expired')
        ->and($forwarded->files->get('import_file'))->toBe($file)
        ->and($forwarded->headers->get('Origin'))->toBe('https://monitor.invalid');
    expect($forwarded->cookies->get('Cacti'))->toBe('opaque')
        ->and($forwarded->server->get('SCRIPT_FILENAME'))->toBe('/srv/kadupul/app.php')
        ->and($original->getBaseUrl())->toBe('/console/' . $script);
})->with('scripts');

dataset('scripts', function (): array {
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
});

test('every forwarding shim uses the shared forwarder', function (): void {
    $root = dirname(__DIR__, 2);
    $lines = file($root . '/tests/security/baselines/entry_points.baseline.tsv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    expect($lines)->toBeArray();
    $shims = [];
    foreach (array_slice($lines, 1) as $line) {
        [$entry, $gate, $detail] = array_pad(explode("\t", rtrim($line, "\r")), 3, '');
        if (str_contains($entry, '/') || $gate !== 'symfony:forward') {
            continue;
        }
        expect($detail)->toMatch('~\Aforwards to app\.php/[a-z0-9/-]+\z~', $entry);
        $shims[$entry] = substr($detail, strlen('forwards to '));
    }
    expect($shims)->not->toBeEmpty();
    foreach ($shims as $entry => $fixedUri) {
        $source = file_get_contents($root . '/' . $entry);
        expect($source)->toBeString($entry)
            ->toInclude('LegacyPageForwarder::run(', $entry)
            ->not->toInclude('createFromGlobals', $entry)
            ->toInclude("'" . $fixedUri . "'", $entry);
    }
});

test('root deployment uses root front controller', function (): void {
    $request = LegacyPageForwarder::request(Request::create('/about.php'), '/srv/kadupul', '/about/legacy');
    expect($request->getBaseUrl())->toBe('/app.php')
        ->and($request->getPathInfo())->toBe('/about/legacy')
        ->and($request->getMethod())->toBe('GET');
});

test('invalid forward uri never dispatches kernel', function (): void {
    $kernel = $this->createMock(KernelInterface::class);
    $kernel->expects($this->never())->method('handle');
    $this->expectException(\InvalidArgumentException::class);
    LegacyPageForwarder::run($kernel, '/srv/kadupul', 'https://external.invalid');
});

test('rejects external or query bearing route', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    LegacyPageForwarder::request(Request::create('/'), '/srv/kadupul', '//evil.invalid/?x=1');
});
