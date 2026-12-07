<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataQueryXmlFields;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use PHPUnit\Framework\TestCase;

/** The XML output columns come from the worker's protocol line, and any malformed answer is an error, not a missing file. */
final class LegacyDataQueryXmlFieldsTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $run = [];
    /** @var list<array{string, string, array<string, mixed>, ?float}> */
    private array $calls = [];

    public function testFoundAndMissingFilesAreReported(): void
    {
        $fields = $this->fields();
        $this->run = ['ok' => true, 'result' => ['status' => 'ok', 'result' => ['xml' => 'found', 'fields' => ['ifIndex' => 'ifIndex (Index)', '7' => '7 (Numeric)']]]];
        self::assertSame(['ifIndex' => 'ifIndex (Index)', '7' => '7 (Numeric)'], $fields->outputs(7));
        self::assertSame([['legacy-data-query-fields.php', LegacyDataQueryXmlFields::MARKER, ['snmp_query_id' => 7], 30.0]], $this->calls);
        $this->run = ['ok' => true, 'result' => ['status' => 'ok', 'result' => ['xml' => 'missing', 'fields' => []]]];
        self::assertNull($fields->outputs(7));
    }

    public function testMalformedAnswersFail(): void
    {
        $fields = $this->fields();
        foreach ([
            ['ok' => false, 'result' => ['status' => 'ok', 'result' => ['xml' => 'found', 'fields' => []]]],
            ['ok' => true, 'result' => ['status' => 'failed', 'result' => []]],
            ['ok' => true, 'result' => ['status' => 'ok', 'result' => ['xml' => 'maybe', 'fields' => []]]],
            ['ok' => true, 'result' => ['status' => 'ok', 'result' => ['xml' => 'found']]],
            ['ok' => true, 'result' => ['status' => 'ok', 'result' => ['xml' => 'found', 'fields' => ['a' => ['b']]]]],
            ['ok' => true, 'result' => []],
        ] as $run) {
            $this->run = $run;
            try {
                $fields->outputs(7);
                self::fail('A malformed worker answer was accepted: ' . json_encode($run, JSON_THROW_ON_ERROR));
            } catch (\RuntimeException $error) {
                self::assertSame('The data query XML file could not be read.', $error->getMessage());
            }
        }
    }

    private function fields(): LegacyDataQueryXmlFields
    {
        $runner = $this->createMock(LegacyWorkerRunner::class);
        $runner->method('run')->willReturnCallback(function (string $script, string $marker, array $command, ?float $timeout): array {
            $this->calls[] = [$script, $marker, $command, $timeout];
            return $this->run + ['output' => '', 'errors' => ''];
        });
        return new LegacyDataQueryXmlFields($runner);
    }
}
