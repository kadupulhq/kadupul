<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Grpc;

use Kadupul\ResourceGraph\Application\Error\GraphInternal;
use Kadupul\ResourceGraph\Application\Error\GraphRpcException;

/**
 * Unary binary gRPC-Web: a message is one flag byte, a big-endian length and
 * the bytes. Flag 0x80 marks the trailer frame that carries grpc-status; a
 * call that failed before any message may put it in the HTTP headers instead.
 */
final class GrpcWebCodec
{
    private const int TRAILER = 0x80;

    public static function frame(string $message): string
    {
        return "\0" . pack('N', strlen($message)) . $message;
    }

    /**
     * @param array<string, string> $headers response headers by lower-case name
     * @return string the one message of a successful call
     * @throws GraphRpcException for every other outcome
     */
    public static function response(string $body, array $headers): string
    {
        $messages = [];
        $trailers = null;
        $length = strlen($body);
        for ($at = 0; $at < $length;) {
            if ($trailers !== null || $length - $at < 5) {
                throw self::malformed();
            }
            $flag = ord($body[$at]);
            /** @var array{1: int} $size */
            $size = unpack('N', substr($body, $at + 1, 4));
            if (($flag !== 0 && $flag !== self::TRAILER) || $size[1] > $length - $at - 5) {
                throw self::malformed();
            }
            $payload = substr($body, $at + 5, $size[1]);
            $at += 5 + $size[1];
            if ($flag === 0) {
                $messages[] = $payload;
            } else {
                $trailers = self::fields($payload);
            }
        }
        // A trailers-only answer has no body, and its status is in the headers.
        $trailers ??= $body === '' ? $headers : null;
        $status = $trailers['grpc-status'] ?? null;
        if ($status === null || preg_match('/\A\d{1,2}\z/D', $status) !== 1) {
            throw self::malformed();
        }
        if ((int) $status !== 0) {
            throw GrpcStatus::failure((int) $status, self::message($trailers['grpc-message'] ?? ''));
        }
        if (count($messages) !== 1) {
            throw self::malformed();
        }

        return $messages[0];
    }

    /** @return array<string, string> */
    private static function fields(string $block): array
    {
        $fields = [];
        foreach (explode("\r\n", $block) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $fields[strtolower(trim($name))] = trim($value);
            }
        }

        return $fields;
    }

    /** grpc-message is percent-encoded; it may end on an operator's terminal, so control characters go. */
    private static function message(string $encoded): string
    {
        $text = rawurldecode(substr($encoded, 0, 1500));

        return mb_check_encoding($text, 'UTF-8') ? (preg_replace('/[\x00-\x1f\x7f-\x9f]+/u', ' ', $text) ?? '') : '';
    }

    private static function malformed(): GraphInternal
    {
        return new GraphInternal('The graph daemon sent a response that is not gRPC-Web.');
    }

    private function __construct() {}
}
