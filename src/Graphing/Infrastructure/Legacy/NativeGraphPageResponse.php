<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Symfony\Component\HttpFoundation\Response;

final class NativeGraphPageResponse
{
    /** @param callable(): void $operation */
    public static function capture(callable $operation): Response
    {
        $initialBufferLevel = ob_get_level();
        ob_start();
        try {
            $operation();
            // A native form helper can finish while drawing into its own nested buffer.
            while (ob_get_level() > $initialBufferLevel + 1) {
                ob_end_flush();
            }
            $output = ob_get_contents();
            $status = http_response_code();
            $headers = ['Cache-Control' => 'private, no-store'];
            foreach (headers_list() as $header) {
                [$name, $value] = array_pad(explode(':', $header, 2), 2, '');
                if (in_array(strtolower($name), ['location', 'content-type'], true)) {
                    $headers[$name] = trim($value);
                }
            }

            return new Response(is_string($output) ? $output : '', is_int($status) ? $status : 200, $headers);
        } finally {
            while (ob_get_level() > $initialBufferLevel) {
                ob_end_clean();
            }
        }
    }
}
