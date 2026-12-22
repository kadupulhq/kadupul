<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\TestCase;

final class LegacyAggregateSaveRefusalTest extends TestCase
{
    public function testAnAggregateWhoseItemsCannotBeStoredIsNeitherGeneratedNorReportedAsCreated(): void
    {
        $fixture = dirname(__DIR__) . '/Fixtures/aggregate-caller-save-refusal.php';
        $process = proc_open(
            [PHP_BINARY, '-d', 'auto_prepend_file=', $fixture],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error);
        self::assertSame('', $error);
        $trace = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $trace['items']);
        self::assertSame('aggregate_graphs_graph_item', $trace['items'][0]['table']);
        self::assertNotEmpty($trace['items'][0]['items']);
        self::assertSame(7, $trace['items'][0]['items'][0]['graph_templates_item_id']);
        self::assertSame([[0, '1', 'Aggregate', 0]], $trace['graph_creation_arguments']);
        self::assertSame(0, $trace['generation']);
        self::assertSame([false], $trace['mutation_results']);
        self::assertFalse($trace['result']);
        self::assertSame(0, $trace['local_graph_id']);
    }
}
