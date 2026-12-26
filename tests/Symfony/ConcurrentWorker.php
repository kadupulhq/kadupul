<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/ApplicationWorker.php';

/** Runs a worker into a lock that the test holds, so that what happens meanwhile does not depend on timing. */
trait ConcurrentWorker
{
    /**
     * @param array<string, mixed> $command
     * @param array<string, string> $environment
     * @param \PDO $observer a connection besides the one with the lock
     * @param string $statement LIKE pattern of the statement in which the worker has to wait
     * @param \Closure(): mixed $meanwhile what the test does before the worker goes on; it ends the lock
     * @return string the output of the worker
     */
    protected static function runIntoLock(ApplicationWorker $worker, array $command, array $environment, \PDO $observer, string $schema, string $statement, \Closure $meanwhile): string
    {
        $waiting = $observer->prepare("SELECT COUNT(*) FROM information_schema.processlist WHERE db = ? AND id <> CONNECTION_ID() AND command <> 'Sleep' AND info LIKE ?");
        self::assertInstanceOf(\PDOStatement::class, $waiting);
        $process = $worker->process(json_encode($command, JSON_THROW_ON_ERROR), $environment);
        $process->start();
        $seen = 0;
        for ($try = 0; $try < 200 && $seen === 0 && $process->isRunning(); $try++) {
            usleep(100_000);
            $waiting->execute([$schema, $statement]);
            $seen = (int) $waiting->fetchColumn();
        }
        try {
            $meanwhile();
        } finally {
            $process->wait();
        }
        $worker->admit($process->getErrorOutput());
        self::assertSame(1, $seen, 'The worker never waited for the lock: ' . $process->getOutput());

        return $process->getOutput();
    }
}
