<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions\PluginList;

use Kadupul\Extensions\Application\Query\ViewPluginList;
use Kadupul\Extensions\Application\ReadModel\PluginCatalog;
use Kadupul\Extensions\Application\ReadModel\PluginListRow;
use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginDirectory;
use Kadupul\Extensions\Domain\Management\PluginListFilters;
use Kadupul\Extensions\Domain\Management\PluginRecord;

// The plugins.php list rules ported to ViewPluginList and its value objects.

test('directory names follow the plugins page grammar', function (): void {
    expect(PluginDirectory::fromInput('thold_2')->value)->toBe('thold_2');
    foreach (['', 'a b', '../x', 'a-b', 'a.b', str_repeat('a', 65), ['a'], 1, null, "a\n"] as $value) {
        expect(fn() => PluginDirectory::fromInput($value))->toThrow(\InvalidArgumentException::class, message: 'Accepted ' . var_export($value, true));
    }
    expect(PluginAction::Uninstall->needsConfirmation())->toBeTrue()
        ->and(PluginAction::Install->needsConfirmation())->toBeFalse();
});

test('filters accept only the list ranges', function (): void {
    $filters = PluginListFilters::fromQuery(['rows' => '-1', 'page' => '2', 'filter' => 'thold', 'sort_column' => 'version', 'sort_direction' => 'desc', 'state' => '-98', 'header' => 'false', 'clear' => 'true']);
    expect($filters->values)->toBe(['rows' => '-1', 'page' => '2', 'filter' => 'thold', 'sort_column' => 'version', 'sort_direction' => 'DESC', 'state' => '-98'])
        ->and($filters->clear)->toBeTrue()
        ->and(PluginListFilters::fromQuery([])->values)->toBe([]);
    foreach ([['rows' => '0'], ['rows' => '5001'], ['page' => '0'], ['page' => '1.5'], ['state' => '6'], ['state' => '-6'], ['sort_column' => 'pc.id'],
        ['filter' => "a\x01"], ['filter' => str_repeat('a', 256)], ['filter' => "\xff"], ['filter' => ['a']], ['clear' => '0'], ['mode' => 'install']] as $query) {
        expect(fn() => PluginListFilters::fromQuery($query))->toThrow(\InvalidArgumentException::class, message: 'Accepted ' . json_encode($query));
    }
});

test('stored filters fall back to defaults', function (): void {
    expect(ViewPluginList::effective(['rows' => '0', 'page' => 'x', 'filter' => 'x', 'sort_column' => 'bogus', 'sort_direction' => 'desc', 'state' => '99']))->toBe(['rows' => '-1', 'page' => '1', 'filter' => 'x', 'sort_column' => 'name', 'sort_direction' => 'DESC', 'state' => '-99']);
});

test('rows carry the plugins page actions notices and ordering arrows', function (): void {
    $page = ViewPluginList::page(catalog([
        record(1, 'alpha', 1),
        record(2, 'beta', 4, requires: 'alpha gamma:1.0'),
        record(3, 'gamma', 2),
        record(4, 'delta', 0, installBlocker: 'epsilon is required.'),
        record(5, 'eta', -5),
        record(6, 'theta', -1, compatibility: 'Requires: Kadupul >= 9.0'),
        record(7, 'iota', -2),
        record(8, 'kappa', 3, hasSetup: false),
        record(9, 'lambda', 0),
    ], ['sort_column' => 'id']));
    $rows = byDirectory($page->rows);
    expect($rows['alpha']->actions)->toBe([PluginAction::Disable], 'Beta requires alpha.')
        ->and($rows['alpha']->notices[0]['parameters'])->toBe(['%plugins%' => 'Beta'])
        ->and($rows['beta']->actions)->toBe([PluginAction::Uninstall, PluginAction::Enable])
        ->and($rows['beta']->requires)->toBe('Alpha, Gamma:1.0')
        ->and($rows['gamma']->actions)->toBe([PluginAction::Uninstall])
        ->and($rows['delta']->actions)->toBe([])
        ->and($rows['delta']->notices[0])->toBe(['key' => 'Unable to Install Plugin: %reason%', 'parameters' => ['%reason%' => 'Epsilon is required.']])
        ->and($rows['lambda']->actions)->toBe([PluginAction::Install]);
    expect($rows['eta']->notices[0]['key'])->toBe('Plugin directory is missing!')
        ->and($rows['theta']->status)->toBe(['key' => 'Not Compatible, %requirement%', 'parameters' => ['%requirement%' => 'Requires: Kadupul >= 9.0']])
        ->and($rows['iota']->notices[0]['parameters'])->toBe(['%expected%' => 'iota', '%actual%' => 'iota'])
        ->and($rows['kappa']->notices[0]['key'])->toBe("Plugin directory '%directory%' is missing setup.php")
        ->and($rows['kappa']->status['key'])->toBe('Awaiting Upgrade');

    // Load order: arrows only on enabled-status rows, none above the first,
    // none below a row followed by an error row or the end of the page.
    expect([$rows['alpha']->moveUp, $rows['alpha']->moveDown])->toBe([false, true])
        ->and([$rows['beta']->moveUp, $rows['beta']->moveDown])->toBe([true, true])
        ->and([$rows['gamma']->moveUp, $rows['gamma']->moveDown])->toBe([true, true])
        ->and([$rows['delta']->ordering, $rows['delta']->moveUp, $rows['delta']->moveDown])->toBe([false, false, false])
        ->and([$rows['kappa']->moveUp, $rows['kappa']->moveDown])->toBe([true, true])
        ->and(byDirectory(ViewPluginList::page(catalog([record(1, 'alpha', 1)], ['sort_column' => 'name']))->rows)['alpha']->ordering)->toBeFalse();
});

test('plugins awaiting upgrade offer recovery actions and respect dependent plugins', function (): void {
    $rows = byDirectory(ViewPluginList::page(catalog([
        record(1, 'alpha', 3),
        record(2, 'beta', 3),
        record(3, 'consumer', 1, requires: 'alpha'),
    ], []))->rows);

    expect($rows['beta']->actions)->toBe([PluginAction::Uninstall, PluginAction::Disable])
        ->and($rows['beta']->notices)->toBe([])
        ->and($rows['alpha']->actions)->toBe([PluginAction::Disable])
        ->and($rows['alpha']->notices[0]['parameters'])->toBe(['%plugins%' => 'Consumer']);
});

test('search state sort and paging', function (): void {
    $records = [
        record(1, 'alpha', 1, version: '1.10'),
        record(2, 'beta', 4, version: '1.9'),
        record(3, 'gamma', 0, version: '2.0'),
        record(4, 'delta', -5, version: '0.1'),
    ];
    $directories = static fn(array $filters): array => array_map(static fn(PluginListRow $row): string => $row->record->directory, ViewPluginList::page(catalog($records, $filters))->rows);
    expect($directories(['sort_column' => 'version']))->toBe(['delta', 'beta', 'alpha', 'gamma'])
        ->and($directories(['sort_column' => 'version', 'sort_direction' => 'DESC']))->toBe(['gamma', 'alpha', 'beta', 'delta'])
        ->and($directories(['sort_column' => 'id', 'sort_direction' => 'DESC']))->toBe(['alpha', 'beta', 'gamma', 'delta'], 'Load order is always ascending.')
        ->and($directories(['state' => '5', 'sort_column' => 'id']))->toBe(['alpha', 'beta'])
        ->and($directories(['state' => '-98']))->toBe(['delta'])
        ->and($directories(['state' => '0']))->toBe(['gamma'])
        ->and($directories(['filter' => 'ET', 'sort_column' => 'id']))->toBe(['beta']);
    // The search is a literal substring: SQL LIKE wildcards match nothing here.
    expect($directories(['filter' => '%']))->toBe([])
        ->and($directories(['filter' => '_']))->toBe([]);

    $page = ViewPluginList::page(catalog($records, ['rows' => '3', 'page' => '2', 'sort_column' => 'id']));
    expect(array_map(static fn(PluginListRow $row): string => $row->record->directory, $page->rows))->toBe(['delta'])
        ->and([$page->total, $page->page, $page->pages(), $page->hasPrevious(), $page->hasNext()])->toBe([4, 2, 2, true, false]);
    $default = ViewPluginList::page(catalog($records, ['rows' => '-1'], 2));
    expect([$default->perPage, $default->pages(), $default->hasNext()])->toBe([2, 2, true]);
});

test('every list column sorts like the plugins page', function (): void {
    $records = [
        new PluginRecord(1, 'Charlie', 'Charlie', 'b plugin', 2, 0, null, 'zed', '', '1.0', 'b', null, null, true, true),
        new PluginRecord(2, 'alpha', 'Alpha', 'C plugin', 1, 0, null, 'Amy', '', '1.0', '', null, null, true, true),
        new PluginRecord(3, 'bravo', 'Bravo', 'a plugin', 4, 0, null, 'max', '', '1.0', 'A', null, null, true, true),
    ];
    $directories = static fn(string $column): array => array_map(static fn(PluginListRow $row): string => $row->record->directory, ViewPluginList::page(catalog($records, ['sort_column' => $column]))->rows);
    expect($directories('directory'))->toBe(['alpha', 'bravo', 'Charlie'], 'Directory sorts without case.')
        ->and($directories('name'))->toBe(['bravo', 'Charlie', 'alpha'])
        ->and($directories('status'))->toBe(['alpha', 'Charlie', 'bravo'])
        ->and($directories('author'))->toBe(['alpha', 'bravo', 'Charlie'])
        ->and($directories('requires'))->toBe(['alpha', 'bravo', 'Charlie']);
});

test('pre release and spaced directories explain why they cannot install', function (): void {
    $rows = byDirectory(ViewPluginList::page(catalog([record(1, 'old', -4), record(2, 'spaced', -3)], []))->rows);
    expect($rows['old']->notices[0])->toBe(['key' => 'Plugin is not compatible (Pre-1.x)', 'parameters' => []])
        ->and($rows['spaced']->notices[0])->toBe(['key' => 'Plugin directories cannot include spaces', 'parameters' => []])
        ->and($rows['old']->actions)->toBe([])
        ->and((string) PluginDirectory::fromInput('thold'))->toBe('thold');
});

test('empty or unsplittable text is shown without highlighting', function (): void {
    // An invalid UTF-8 description cannot be split under the /u pattern;
    // it is passed through as one unhighlighted part for Twig to escape.
    $rows = byDirectory(ViewPluginList::page(catalog([
        record(1, 'alpha', 1, description: ''),
        record(2, 'beta', 1, description: "beta \xff"),
    ], ['filter' => 'ta', 'sort_column' => 'id']))->rows);
    expect(array_keys($rows))->toBe(['beta'])
        ->and($rows['beta']->descriptionParts)->toBe([['text' => "beta \xff", 'match' => false]]);
    $rows = byDirectory(ViewPluginList::page(catalog([record(1, 'alpha', 1, description: '')], ['filter' => 'alp']))->rows);
    expect($rows['alpha']->descriptionParts)->toBe([]);
});

test('text is split for highlighting and only web links survive', function (): void {
    $page = ViewPluginList::page(catalog([
        record(1, 'alpha', 1, description: 'Alpha (tools)', webpage: 'javascript:alert(1)'),
        record(2, 'beta', 1, webpage: 'HTTPS://example.invalid/beta'),
    ], ['filter' => '(T', 'sort_column' => 'id']));
    $rows = byDirectory($page->rows);
    expect($rows['alpha']->descriptionParts)->toBe([['text' => 'Alpha ', 'match' => false], ['text' => '(t', 'match' => true], ['text' => 'ools)', 'match' => false]])
        ->and($rows['alpha']->webpage)->toBeNull();
    $rows = byDirectory(ViewPluginList::page(catalog([record(2, 'beta', 1, webpage: 'HTTPS://example.invalid/beta')], []))->rows);
    expect($rows['beta']->webpage)->toBe('HTTPS://example.invalid/beta');
});

test('collector shows remote status only for remote plugins', function (): void {
    $catalog = new PluginCatalog([
        new PluginRecord(1, 'alpha', 'Alpha', 'Alpha', 1, 4, 'online_view:1 remote_collect:1', 'A', '', '1.0', '', null, null, true, true),
        new PluginRecord(2, 'beta', 'Beta', 'Beta', 1, 0, 'online_view:1', 'A', '', '1.0', '', null, null, true, true),
    ], true, [], 25, []);
    $rows = byDirectory(ViewPluginList::page($catalog)->rows);
    expect($rows['alpha']->remoteStatus['key'] ?? null)->toBe('Installed')
        ->and($rows['beta']->remoteStatus['key'] ?? null)->toBe('N/A')
        ->and(byDirectory(ViewPluginList::page(catalog([record(1, 'alpha', 1)], []))->rows)['alpha']->remoteStatus)->toBeNull();
});

// A collector offers "Enable Plugin Locally" only for a remote-capable
// plugin that is active on the main and installed but inactive locally.
dataset('remote enable cases', function (): array {
    return [
        'collect capability' => [true, 'remote_collect:1', 1, 4, true],
        'poller capability' => [true, 'remote_poller:1', 1, 4, true],
        'no capability' => [true, 'other:1', 1, 4, false],
        'capabilities not reported' => [true, null, 1, 4, false],
        'active locally already' => [true, 'remote_collect:1', 1, 1, false],
        'awaiting upgrade on the main' => [true, 'remote_collect:1', 3, 4, false],
        'plugin disabled on the main' => [true, 'remote_collect:1', 4, 4, false],
        'main collector' => [false, 'remote_collect:1', 1, 4, false],
    ];
});

test('collector offers local enable only for remote capable plugins', function (bool $collector, ?string $capabilities, int $status, int $remoteStatus, bool $offered): void {
    $catalog = new PluginCatalog([
        new PluginRecord(1, 'fixture', 'Fixture', 'Fixture', $status, $remoteStatus, $capabilities, 'A', '', '1.0', '', null, null, true, true),
    ], $collector, [], 25, []);
    $actions = byDirectory(ViewPluginList::page($catalog)->rows)['fixture']->actions;
    expect(in_array(PluginAction::RemoteEnable, $actions, true))->toBe($offered);
})->with('remote enable cases');

/**
 * @param list<PluginRecord> $records
 * @param array<string, string> $filters
 */
function catalog(array $records, array $filters, int $defaultRows = 25): PluginCatalog
{
    return new PluginCatalog($records, false, [], $defaultRows, $filters);
}

function record(int $id, string $directory, int $status, string $requires = '', ?string $installBlocker = null, ?string $compatibility = null, bool $hasSetup = true, string $version = '1.0', ?string $description = null, string $webpage = ''): PluginRecord
{
    return new PluginRecord($id, $directory, ucfirst($directory), $description ?? ucfirst($directory) . ' plugin', $status, 0, null, 'Author', $webpage, $version, $requires, $installBlocker, $compatibility, $hasSetup, true);
}

/**
 * @param list<PluginListRow> $rows
 * @return array<string, PluginListRow>
 */
function byDirectory(array $rows): array
{
    return array_column(array_map(static fn(PluginListRow $row): array => ['key' => $row->record->directory, 'row' => $row], $rows), 'row', 'key');
}
