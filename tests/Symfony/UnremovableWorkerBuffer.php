<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

/**
 * Runs a worker of a NativeWorkerCandidate whose application opens an output
 * buffer that PHP cannot end, as a plugin can. The worker cannot tell what is
 * still in that buffer, so it must not report success. PHP's notice about the
 * buffer is expected here, and is kept out of the error output.
 */
trait UnremovableWorkerBuffer
{
    /**
     * @template T
     * @param \Closure(): T $run
     * @return T
     */
    protected static function withUnremovableBuffer(\Closure $run): mixed
    {
        $config = self::$candidate . '/include/config.php';
        $original = (string) file_get_contents($config);
        file_put_contents($config, "\nerror_reporting(error_reporting() & ~E_NOTICE);\nob_start(null, 0, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE);\n", FILE_APPEND);
        try {
            return $run();
        } finally {
            file_put_contents($config, $original);
        }
    }
}
