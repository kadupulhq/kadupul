<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Graphing\VisibleGraphs;

use Kadupul\Graphing\Application\Port\VisibleGraphs;
use Kadupul\Graphing\Application\ReadModel\GraphSummary;
use Kadupul\Tests\Graphing\GraphApiTestCase;
use Symfony\Component\Process\Process;

uses(GraphApiTestCase::class);

test('the API shows each account the graphs the web shows it', function (): void {
    // Every policy combination, with and without exceptions, for the account and for its group.
    $id = 100;
    foreach (['account', 'group', 'disabled group'] as $holder) {
        foreach ([1, 2] as $graphs) {
            foreach ([1, 2] as $devices) {
                foreach ([1, 2] as $templates) {
                    foreach ([false, true] as $exceptions) {
                        $this->account(++$id, $holder, $graphs, $devices, $templates, $exceptions ? [1 => 1, 3 => 2, 4 => 10] : []);
                    }
                }
            }
        }
    }
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/allowed-graphs-native.php', $this->schema]);
    $process->mustRun();
    $allowed = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $graphs = $this->container->get(VisibleGraphs::class);
    $different = $sets = [];

    foreach ($allowed as $mode => $accounts) {
        $this->database->executeStatement("REPLACE INTO settings (name, value) VALUES ('graph_auth_method', ?)", [$mode]);
        foreach ($accounts as $account => $expected) {
            $listed = array_map(static fn(GraphSummary $graph): int => $graph->id, $graphs->page($account, '', null, 0, 100)->graphs);
            sort($listed);
            $found = array_values(array_filter(range(1, 9), static fn(int $graph): bool => $graphs->find($account, $graph) !== null));
            if ($listed !== $expected || $found !== $expected) {
                $different["mode $mode account $account"] = ['web' => $expected, 'list' => $listed, 'one' => $found];
            }
            $sets[implode(',', $expected)] = true;
        }
    }

    expect($different)->toBe([])
        ->and(array_keys($allowed))->toBe([1, 2, 3, 4])
        ->and($allowed[1])->toHaveCount(49)
        // The accounts differ: neither side can pass by allowing all or nothing.
        ->and(count($sets))->toBeGreaterThan(8)
        ->and($sets)->toHaveKey('')
        ->and($sets)->toHaveKey('1,2,4,5,6,7,8');
});
