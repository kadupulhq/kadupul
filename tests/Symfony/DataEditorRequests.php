<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';

use Symfony\Component\Filesystem\Filesystem;

/**
 * What the native tests of the data source and data template editors share: one
 * command as user 9 with its expected status, and a look at the stored rows.
 *
 * The class names its WORKER, its MARKER and the TABLES that state() reads,
 * each with the columns that order it.
 */
trait DataEditorRequests
{
    use NativeWorkerCandidate;

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> the result
     */
    private function ok(string $action, array $payload, int $id = 0): array
    {
        return $this->answer('ok', $action, $payload, $id);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> the result
     */
    private function refused(string $status, string $action, array $payload, int $id = 0, string $case = ''): array
    {
        return $this->answer($status, $action, $payload, $id, $case);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function answer(string $status, string $action, array $payload, int $id, string $case = ''): array
    {
        [$exit, $answer] = $this->runWorker(self::WORKER, self::MARKER, 9, $action, $payload, $id);
        self::assertSame([$status === 'ok' ? 0 : 1, $status], [$exit, $answer['status']], $case . ' ' . json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer['result'];
    }

    /**
     * A plugin of the copy opens an output buffer that nothing can remove. What
     * it prints there would come before the answer, so there is no answer.
     */
    private function refuseAnAnswerInsideAPluginsBuffer(string $action, int $id): void
    {
        (new Filesystem())->dumpFile(self::$candidate . '/plugins/bufferprobe/setup.php', <<<'PHP'
            <?php
            function bufferprobe_open(): void
            {
                ob_start(null, 0, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE);
            }
            PHP);
        $this->db->exec("INSERT INTO plugin_config (directory, name, status, author, webpage, version) VALUES ('bufferprobe', 'Buffer probe', 1, 'Fixture', '', '1.0');
            INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('bufferprobe', 'config_arrays', 'setup.php', 'bufferprobe_open', 1)");
        // PHP reports the buffer on the error output as well, so this is not a request of runWorker().
        $process = (new ApplicationWorker(self::$candidate, self::WORKER))->run(
            json_encode(['actor' => 9, 'action' => $action, 'id' => $id, 'nonce' => str_repeat('a', 32), 'payload' => []], JSON_THROW_ON_ERROR),
            ['KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema, 'KADUPUL_NATIVE_WORKER_TEST_POLLER' => '1'],
            300
        );
        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('"status":"failed","result":[]', $process->getOutput());
    }

    /** @return array<string, ?string> */
    private function row(string $sql): array
    {
        return $this->db->query($sql)->fetch(\PDO::FETCH_ASSOC);
    }

    /** @return list<?string> */
    private function column(string $sql): array
    {
        return $this->db->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @return array<string, list<array<string, ?string>>> */
    private function state(): array
    {
        $state = [];
        foreach (self::TABLES as $table => $order) {
            $state[$table] = $this->db->query("SELECT * FROM $table ORDER BY $order")->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $state;
    }
}
