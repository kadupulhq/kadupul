<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Stands in for the bootstrap of a copied bin/legacy-*.php worker in
// WorkerOutputBufferTest, so the worker reaches its result without a database.
require_once dirname(__DIR__, 2) . '/include/vendor/autoload.php';

$config = ['base_path' => (string) getenv('KADUPUL_OUTPUT_BUFFER_FIXTURE'), 'poller_id' => 1];

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', int $level = 0): void {}

/** The kernel config/bootstrap.php returns to the installer workers. */
function worker_output_buffer_kernel(): object
{
    $operation = new class {
        /** @return array{state: string} */
        public function status(): array
        {
            return ['state' => 'ready'];
        }

        /** @return array{state: string} */
        public function run(mixed ...$arguments): array
        {
            return ['state' => 'ready'];
        }
    };
    $container = new class ($operation) {
        public function __construct(private readonly object $operation) {}

        public function get(string $id): object
        {
            return $this->operation;
        }
    };

    return new class ($container) {
        public function __construct(private readonly object $container) {}

        public function boot(): void {}

        public function getContainer(): object
        {
            return $this->container;
        }
    };
}

// Output before the result proves the worker discards bootstrap noise.
print 'bootstrap output';
if (getenv('KADUPUL_OUTPUT_BUFFER_UNREMOVABLE') === '1') {
    // A plugin or included file can open a buffer that nothing may remove. The
    // native error handler logs and swallows the notice each failed removal
    // raises, so nothing else stops a loop that keeps retrying it.
    set_error_handler(static fn(): bool => true, E_NOTICE);
    ob_start(null, 0, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE);
    print 'unremovable output';
}
