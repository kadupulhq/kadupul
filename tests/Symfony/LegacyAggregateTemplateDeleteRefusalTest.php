<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The old aggregate_templates.php Delete form must answer 409 and write nothing while the Symfony page owns Delete. */
final class LegacyAggregateTemplateDeleteRefusalTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>}> */
    public static function deleteForms(): iterable
    {
        yield 'confirmation page' => [['action' => 'actions', 'drp_action' => '1', 'chk_4' => 'on']];
        yield 'confirmed delete' => [['action' => 'actions', 'drp_action' => '1', 'selected_items' => serialize([4, 5])]];
        yield 'delete without a selection' => [['action' => 'actions', 'drp_action' => '1']];
    }

    /** @param array<string, string> $post */
    #[DataProvider('deleteForms')]
    public function testDeleteIsRefusedBeforeAnyWrite(array $post): void
    {
        $result = $this->runForm($post);
        self::assertSame([], $result['trace']['writes']);
        self::assertFalse($result['trace']['page'], 'no confirmation page is drawn');
        self::assertSame(409, $result['trace']['status']);
        self::assertSame('This Aggregate Template form has expired. Open Aggregate Templates again and use Delete selected.', $result['body']);
    }

    public function testAnyOtherActionWritesNothingAndLeavesForTheList(): void
    {
        $result = $this->runForm(['action' => 'actions', 'drp_action' => '7', 'selected_items' => serialize([4])]);
        self::assertSame([], $result['trace']['writes']);
        self::assertNotSame(409, $result['trace']['status']);
        self::assertSame('', $result['body']);
    }

    /**
     * @param array<string, string> $post
     * @return array{body: string, trace: array{writes: list<mixed>, page: bool, status: int|false}}
     */
    private function runForm(array $post): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'auto_prepend_file=', dirname(__DIR__) . '/Fixtures/aggregate-template-legacy-delete.php', json_encode($post, JSON_THROW_ON_ERROR)],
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
        [$body, $json] = explode("\n", $output, 2) + ['', ''];

        return ['body' => $body, 'trace' => json_decode($json, true, 512, JSON_THROW_ON_ERROR)];
    }
}
