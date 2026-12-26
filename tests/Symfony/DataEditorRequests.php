<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';
require_once __DIR__ . '/UnremovableWorkerBuffer.php';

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
    use UnremovableWorkerBuffer;

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> the result
     */
    protected function ok(string $action, array $payload, int $id = 0): array
    {
        return $this->answer('ok', $action, $payload, $id);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> the result
     */
    protected function refused(string $status, string $action, array $payload, int $id = 0, string $case = ''): array
    {
        return $this->answer($status, $action, $payload, $id, $case);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function answer(string $status, string $action, array $payload, int $id, string $case = ''): array
    {
        [$exit, $answer] = $this->runWorker(self::WORKER, self::MARKER, 9, $action, $payload, $id);
        self::assertSame([$status === 'ok' ? 0 : 1, $status], [$exit, $answer['status']], $case . ' ' . json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer['result'];
    }

    /** @return array<string, ?string> */
    protected function row(string $sql): array
    {
        return $this->db->query($sql)->fetch(\PDO::FETCH_ASSOC);
    }

    /** @return list<?string> */
    protected function column(string $sql): array
    {
        return $this->db->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @return array<string, list<array<string, ?string>>> */
    protected function state(): array
    {
        $state = [];
        foreach (self::TABLES as $table => $order) {
            $state[$table] = $this->db->query("SELECT * FROM $table ORDER BY $order")->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $state;
    }
}
