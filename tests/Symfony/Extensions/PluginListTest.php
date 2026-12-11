<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions;

use Kadupul\Extensions\Application\Query\ViewPluginList;
use Kadupul\Extensions\Application\ReadModel\PluginCatalog;
use Kadupul\Extensions\Application\ReadModel\PluginListRow;
use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginDirectory;
use Kadupul\Extensions\Domain\Management\PluginListFilters;
use Kadupul\Extensions\Domain\Management\PluginRecord;
use PHPUnit\Framework\TestCase;

/** The plugins.php list rules ported to ViewPluginList and its value objects. */
final class PluginListTest extends TestCase
{
    public function testDirectoryNamesFollowThePluginsPageGrammar(): void
    {
        self::assertSame('thold_2', PluginDirectory::fromInput('thold_2')->value);
        foreach (['', 'a b', '../x', 'a-b', 'a.b', str_repeat('a', 65), ['a'], 1, null, "a\n"] as $value) {
            try {
                PluginDirectory::fromInput($value);
                self::fail('Accepted ' . var_export($value, true));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertTrue(PluginAction::Uninstall->needsConfirmation());
        self::assertFalse(PluginAction::Install->needsConfirmation());
    }

    public function testFiltersAcceptOnlyTheListRanges(): void
    {
        $filters = PluginListFilters::fromQuery(['rows' => '-1', 'page' => '2', 'filter' => 'thold', 'sort_column' => 'version', 'sort_direction' => 'desc', 'state' => '-98', 'header' => 'false', 'clear' => 'true']);
        self::assertSame(['rows' => '-1', 'page' => '2', 'filter' => 'thold', 'sort_column' => 'version', 'sort_direction' => 'DESC', 'state' => '-98'], $filters->values);
        self::assertTrue($filters->clear);
        self::assertSame([], PluginListFilters::fromQuery([])->values);
        foreach ([['rows' => '0'], ['rows' => '5001'], ['page' => '0'], ['page' => '1.5'], ['state' => '6'], ['state' => '-6'], ['sort_column' => 'pc.id'],
            ['filter' => "a\x01"], ['filter' => str_repeat('a', 256)], ['filter' => "\xff"], ['filter' => ['a']], ['clear' => '0'], ['mode' => 'install']] as $query) {
            try {
                PluginListFilters::fromQuery($query);
                self::fail('Accepted ' . json_encode($query));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testStoredFiltersFallBackToDefaults(): void
    {
        self::assertSame(
            ['rows' => '-1', 'page' => '1', 'filter' => 'x', 'sort_column' => 'name', 'sort_direction' => 'DESC', 'state' => '-99'],
            ViewPluginList::effective(['rows' => '0', 'page' => 'x', 'filter' => 'x', 'sort_column' => 'bogus', 'sort_direction' => 'desc', 'state' => '99']),
        );
    }

    public function testRowsCarryThePluginsPageActionsNoticesAndOrderingArrows(): void
    {
        $page = ViewPluginList::page(self::catalog([
            self::record(1, 'alpha', 1),
            self::record(2, 'beta', 4, requires: 'alpha gamma:1.0'),
            self::record(3, 'gamma', 2),
            self::record(4, 'delta', 0, installBlocker: 'epsilon is required.'),
            self::record(5, 'eta', -5),
            self::record(6, 'theta', -1, compatibility: 'Requires: Kadupul >= 9.0'),
            self::record(7, 'iota', -2),
            self::record(8, 'kappa', 3, hasSetup: false),
            self::record(9, 'lambda', 0),
        ], ['sort_column' => 'id']));
        $rows = self::byDirectory($page->rows);
        self::assertSame([PluginAction::Disable], $rows['alpha']->actions, 'Beta requires alpha.');
        self::assertSame(['%plugins%' => 'Beta'], $rows['alpha']->notices[0]['parameters']);
        self::assertSame([PluginAction::Uninstall, PluginAction::Enable], $rows['beta']->actions);
        self::assertSame('Alpha, Gamma:1.0', $rows['beta']->requires);
        self::assertSame([PluginAction::Uninstall], $rows['gamma']->actions);
        self::assertSame([], $rows['delta']->actions);
        self::assertSame(['key' => 'Unable to Install Plugin: %reason%', 'parameters' => ['%reason%' => 'Epsilon is required.']], $rows['delta']->notices[0]);
        self::assertSame([PluginAction::Install], $rows['lambda']->actions);
        self::assertSame('Plugin directory is missing!', $rows['eta']->notices[0]['key']);
        self::assertSame(['key' => 'Not Compatible, %requirement%', 'parameters' => ['%requirement%' => 'Requires: Kadupul >= 9.0']], $rows['theta']->status);
        self::assertSame(['%expected%' => 'iota', '%actual%' => 'iota'], $rows['iota']->notices[0]['parameters']);
        self::assertSame("Plugin directory '%directory%' is missing setup.php", $rows['kappa']->notices[0]['key']);
        self::assertSame('Awaiting Upgrade', $rows['kappa']->status['key']);

        // Load order: arrows only on enabled-status rows, none above the first,
        // none below a row followed by an error row or the end of the page.
        self::assertSame([false, true], [$rows['alpha']->moveUp, $rows['alpha']->moveDown]);
        self::assertSame([true, true], [$rows['beta']->moveUp, $rows['beta']->moveDown]);
        self::assertSame([true, true], [$rows['gamma']->moveUp, $rows['gamma']->moveDown]);
        self::assertSame([false, false, false], [$rows['delta']->ordering, $rows['delta']->moveUp, $rows['delta']->moveDown]);
        self::assertSame([true, true], [$rows['kappa']->moveUp, $rows['kappa']->moveDown]);
        self::assertFalse(self::byDirectory(ViewPluginList::page(self::catalog([self::record(1, 'alpha', 1)], ['sort_column' => 'name']))->rows)['alpha']->ordering);
    }

    public function testSearchStateSortAndPaging(): void
    {
        $records = [
            self::record(1, 'alpha', 1, version: '1.10'),
            self::record(2, 'beta', 4, version: '1.9'),
            self::record(3, 'gamma', 0, version: '2.0'),
            self::record(4, 'delta', -5, version: '0.1'),
        ];
        $directories = static fn(array $filters): array => array_map(static fn(PluginListRow $row): string => $row->record->directory, ViewPluginList::page(self::catalog($records, $filters))->rows);
        self::assertSame(['delta', 'beta', 'alpha', 'gamma'], $directories(['sort_column' => 'version']));
        self::assertSame(['gamma', 'alpha', 'beta', 'delta'], $directories(['sort_column' => 'version', 'sort_direction' => 'DESC']));
        self::assertSame(['alpha', 'beta', 'gamma', 'delta'], $directories(['sort_column' => 'id', 'sort_direction' => 'DESC']), 'Load order is always ascending.');
        self::assertSame(['alpha', 'beta'], $directories(['state' => '5', 'sort_column' => 'id']));
        self::assertSame(['delta'], $directories(['state' => '-98']));
        self::assertSame(['gamma'], $directories(['state' => '0']));
        self::assertSame(['beta'], $directories(['filter' => 'ET', 'sort_column' => 'id']));
        // The search is a literal substring: SQL LIKE wildcards match nothing here.
        self::assertSame([], $directories(['filter' => '%']));
        self::assertSame([], $directories(['filter' => '_']));

        $page = ViewPluginList::page(self::catalog($records, ['rows' => '3', 'page' => '2', 'sort_column' => 'id']));
        self::assertSame(['delta'], array_map(static fn(PluginListRow $row): string => $row->record->directory, $page->rows));
        self::assertSame([4, 2, 2, true, false], [$page->total, $page->page, $page->pages(), $page->hasPrevious(), $page->hasNext()]);
        $default = ViewPluginList::page(self::catalog($records, ['rows' => '-1'], 2));
        self::assertSame([2, 2, true], [$default->perPage, $default->pages(), $default->hasNext()]);
    }

    public function testEveryListColumnSortsLikeThePluginsPage(): void
    {
        $records = [
            new PluginRecord(1, 'Charlie', 'Charlie', 'b plugin', 2, 0, null, 'zed', '', '1.0', 'b', null, null, true, true),
            new PluginRecord(2, 'alpha', 'Alpha', 'C plugin', 1, 0, null, 'Amy', '', '1.0', '', null, null, true, true),
            new PluginRecord(3, 'bravo', 'Bravo', 'a plugin', 4, 0, null, 'max', '', '1.0', 'A', null, null, true, true),
        ];
        $directories = static fn(string $column): array => array_map(static fn(PluginListRow $row): string => $row->record->directory, ViewPluginList::page(self::catalog($records, ['sort_column' => $column]))->rows);
        self::assertSame(['alpha', 'bravo', 'Charlie'], $directories('directory'), 'Directory sorts without case.');
        self::assertSame(['bravo', 'Charlie', 'alpha'], $directories('name'));
        self::assertSame(['alpha', 'Charlie', 'bravo'], $directories('status'));
        self::assertSame(['alpha', 'bravo', 'Charlie'], $directories('author'));
        self::assertSame(['alpha', 'bravo', 'Charlie'], $directories('requires'));
    }

    public function testPreReleaseAndSpacedDirectoriesExplainWhyTheyCannotInstall(): void
    {
        $rows = self::byDirectory(ViewPluginList::page(self::catalog([self::record(1, 'old', -4), self::record(2, 'spaced', -3)], []))->rows);
        self::assertSame(['key' => 'Plugin is not compatible (Pre-1.x)', 'parameters' => []], $rows['old']->notices[0]);
        self::assertSame(['key' => 'Plugin directories cannot include spaces', 'parameters' => []], $rows['spaced']->notices[0]);
        self::assertSame([], $rows['old']->actions);
        self::assertSame('thold', (string) PluginDirectory::fromInput('thold'));
    }

    public function testEmptyOrUnsplittableTextIsShownWithoutHighlighting(): void
    {
        // An invalid UTF-8 description cannot be split under the /u pattern;
        // it is passed through as one unhighlighted part for Twig to escape.
        $rows = self::byDirectory(ViewPluginList::page(self::catalog([
            self::record(1, 'alpha', 1, description: ''),
            self::record(2, 'beta', 1, description: "beta \xff"),
        ], ['filter' => 'ta', 'sort_column' => 'id']))->rows);
        self::assertSame(['beta'], array_keys($rows));
        self::assertSame([['text' => "beta \xff", 'match' => false]], $rows['beta']->descriptionParts);
        $rows = self::byDirectory(ViewPluginList::page(self::catalog([self::record(1, 'alpha', 1, description: '')], ['filter' => 'alp']))->rows);
        self::assertSame([], $rows['alpha']->descriptionParts);
    }

    public function testTextIsSplitForHighlightingAndOnlyWebLinksSurvive(): void
    {
        $page = ViewPluginList::page(self::catalog([
            self::record(1, 'alpha', 1, description: 'Alpha (tools)', webpage: 'javascript:alert(1)'),
            self::record(2, 'beta', 1, webpage: 'HTTPS://example.invalid/beta'),
        ], ['filter' => '(T', 'sort_column' => 'id']));
        $rows = self::byDirectory($page->rows);
        self::assertSame([['text' => 'Alpha ', 'match' => false], ['text' => '(t', 'match' => true], ['text' => 'ools)', 'match' => false]], $rows['alpha']->descriptionParts);
        self::assertNull($rows['alpha']->webpage);
        $rows = self::byDirectory(ViewPluginList::page(self::catalog([self::record(2, 'beta', 1, webpage: 'HTTPS://example.invalid/beta')], []))->rows);
        self::assertSame('HTTPS://example.invalid/beta', $rows['beta']->webpage);
    }

    public function testCollectorShowsRemoteStatusOnlyForRemotePlugins(): void
    {
        $catalog = new PluginCatalog([
            new PluginRecord(1, 'alpha', 'Alpha', 'Alpha', 1, 4, 'online_view:1 remote_collect:1', 'A', '', '1.0', '', null, null, true, true),
            new PluginRecord(2, 'beta', 'Beta', 'Beta', 1, 0, 'online_view:1', 'A', '', '1.0', '', null, null, true, true),
        ], true, [], 25, []);
        $rows = self::byDirectory(ViewPluginList::page($catalog)->rows);
        self::assertSame('Installed', $rows['alpha']->remoteStatus['key'] ?? null);
        self::assertSame('N/A', $rows['beta']->remoteStatus['key'] ?? null);
        self::assertNull(self::byDirectory(ViewPluginList::page(self::catalog([self::record(1, 'alpha', 1)], []))->rows)['alpha']->remoteStatus);
    }

    /**
     * A collector offers "Enable Plugin Locally" only for a remote-capable
     * plugin that is active on the main and installed but inactive locally.
     *
     * @return array<string, array{bool, ?string, int, int, bool}>
     */
    public static function remoteEnableCases(): array
    {
        return [
            'collect capability' => [true, 'remote_collect:1', 1, 4, true],
            'poller capability' => [true, 'remote_poller:1', 1, 4, true],
            'no capability' => [true, 'other:1', 1, 4, false],
            'capabilities not reported' => [true, null, 1, 4, false],
            'active locally already' => [true, 'remote_collect:1', 1, 1, false],
            'plugin disabled on the main' => [true, 'remote_collect:1', 4, 4, false],
            'main collector' => [false, 'remote_collect:1', 1, 4, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('remoteEnableCases')]
    public function testCollectorOffersLocalEnableOnlyForRemoteCapablePlugins(bool $collector, ?string $capabilities, int $status, int $remoteStatus, bool $offered): void
    {
        $catalog = new PluginCatalog([
            new PluginRecord(1, 'fixture', 'Fixture', 'Fixture', $status, $remoteStatus, $capabilities, 'A', '', '1.0', '', null, null, true, true),
        ], $collector, [], 25, []);
        $actions = self::byDirectory(ViewPluginList::page($catalog)->rows)['fixture']->actions;
        self::assertSame($offered, in_array(PluginAction::RemoteEnable, $actions, true));
    }

    /**
     * @param list<PluginRecord> $records
     * @param array<string, string> $filters
     */
    private static function catalog(array $records, array $filters, int $defaultRows = 25): PluginCatalog
    {
        return new PluginCatalog($records, false, [], $defaultRows, $filters);
    }

    private static function record(int $id, string $directory, int $status, string $requires = '', ?string $installBlocker = null, ?string $compatibility = null, bool $hasSetup = true, string $version = '1.0', ?string $description = null, string $webpage = ''): PluginRecord
    {
        return new PluginRecord($id, $directory, ucfirst($directory), $description ?? ucfirst($directory) . ' plugin', $status, 0, null, 'Author', $webpage, $version, $requires, $installBlocker, $compatibility, $hasSetup, true);
    }

    /**
     * @param list<PluginListRow> $rows
     * @return array<string, PluginListRow>
     */
    private static function byDirectory(array $rows): array
    {
        return array_column(array_map(static fn(PluginListRow $row): array => ['key' => $row->record->directory, 'row' => $row], $rows), 'row', 'key');
    }
}
