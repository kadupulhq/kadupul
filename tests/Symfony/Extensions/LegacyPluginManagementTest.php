<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions;

use Kadupul\Extensions\Application\ReadModel\PluginActionResult;
use Kadupul\Extensions\Domain\Management\PluginAction;
use Kadupul\Extensions\Domain\Management\PluginDirectory;
use Kadupul\Extensions\Domain\Management\PluginListFilters;
use Kadupul\Extensions\Infrastructure\Legacy\LegacyPluginManagement;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;

/** The worker envelopes LegacyPluginManagement accepts, and those it refuses as unconfirmed. */
final class LegacyPluginManagementTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>, int, float, bool, BrowserWorkerMode}> */
    private array $calls = [];

    /** @param array<string, mixed> $answer */
    private function plugins(array $answer): LegacyPluginManagement
    {
        $runner = new class ($answer, $this->calls) implements BrowserWorkerRunner {
            /**
             * @param array<string, mixed> $answer
             * @param list<mixed> $calls
             */
            public function __construct(private array $answer, private array &$calls) {}

            public function run(string $script, #[\SensitiveParameter] array $entry, int $actorId, float $timeout = 60, bool $forwardRequest = true, BrowserWorkerMode $mode = BrowserWorkerMode::Read): array
            {
                $this->calls[] = [$script, $entry, $actorId, $timeout, $forwardRequest, $mode];

                return $this->answer;
            }
        };
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['url_path' => '/cacti/']);

        return new LegacyPluginManagement($runner, $configuration);
    }

    /** @return array<string, mixed> */
    private static function row(): array
    {
        return ['id' => 3, 'directory' => 'thold', 'infoname' => 'Thold', 'name' => 'Thresholds', 'status' => 1, 'remote_status' => 0, 'capabilities' => null,
            'author' => 'A', 'webpage' => 'https://example.invalid/', 'version' => '1.0', 'requires' => '', 'install_blocker' => null, 'compatibility' => null,
            'has_setup' => true, 'has_info' => true];
    }

    public function testCatalogReadsTheListWorkerInReadMode(): void
    {
        $filters = ['rows' => '-1', 'page' => '1', 'filter' => '', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'state' => '-99'];
        $catalog = $this->plugins(['status' => 'ok', 'actor' => 42, 'rows' => [self::row()], 'collector' => false, 'integrated' => ['ntop'], 'default_rows' => 30, 'filters' => $filters])
            ->catalog(new Actor(42, 'admin'), PluginListFilters::fromQuery(['filter' => 'th', 'clear' => '1']));
        self::assertSame('thold', $catalog->records[0]->directory);
        self::assertSame([['ntop'], 30, $filters], [$catalog->integrated, $catalog->defaultRows, $catalog->filters]);
        self::assertSame(['legacy-plugin-list.php', ['page_path' => '/cacti/about.php', 'filters' => ['filter' => 'th'], 'clear' => true], 42, 60.0, false, BrowserWorkerMode::Read], $this->calls[0]);
    }

    public function testMalformedListEnvelopesAreUnconfirmed(): void
    {
        $filters = ['rows' => '-1', 'page' => '1', 'filter' => '', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'state' => '-99'];
        $valid = ['rows' => [self::row()], 'collector' => false, 'integrated' => [], 'default_rows' => 30, 'filters' => $filters];
        foreach ([
            ['rows' => null], ['rows' => ['x' => self::row()]], ['rows' => ['thold']], ['rows' => [['author' => null] + self::row()]], ['rows' => [['id' => '3'] + self::row()]], ['rows' => [['has_info' => 1] + self::row()]],
            ['rows' => [['capabilities' => 1] + self::row()]], ['collector' => 0], ['integrated' => [1]], ['default_rows' => '30'], ['filters' => ['rows' => '-1']],
        ] as $change) {
            try {
                $this->plugins(array_replace($valid, $change))->catalog(new Actor(42, 'admin'), PluginListFilters::fromQuery([]));
                self::fail('Accepted ' . json_encode($change));
            } catch (\RuntimeException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testApplyRunsTheActionWorkerInMutationMode(): void
    {
        $result = $this->plugins(['status' => 'ok', 'actor' => 42, 'outcome' => 'done', 'plugin_status' => 4, 'show_installed' => true, 'messages' => [['level' => 1, 'text' => 'Saved']]])
            ->apply(new Actor(42, 'admin'), PluginAction::Install, PluginDirectory::fromInput('thold'));
        self::assertSame([PluginActionResult::DONE, 4, true, [['level' => 1, 'text' => 'Saved']]], [$result->outcome, $result->status, $result->showInstalled, $result->messages]);
        self::assertSame(['legacy-plugin-action.php', ['page_path' => '/cacti/about.php', 'action' => 'install', 'directory' => 'thold'], 42, 120.0, false, BrowserWorkerMode::Mutation], $this->calls[0]);
        foreach ([['outcome' => 'maybe'], ['plugin_status' => '4'], ['show_installed' => 1], ['messages' => [['level' => '1', 'text' => 'x']]], ['messages' => ['a' => []]]] as $change) {
            try {
                $this->plugins(array_replace(['outcome' => 'done', 'plugin_status' => null, 'show_installed' => false, 'messages' => []], $change))
                    ->apply(new Actor(42, 'admin'), PluginAction::Enable, PluginDirectory::fromInput('thold'));
                self::fail('Accepted ' . json_encode($change));
            } catch (\RuntimeException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
