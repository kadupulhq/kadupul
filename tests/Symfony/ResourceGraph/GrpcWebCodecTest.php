<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\GrpcWebCodecContract;

use Kadupul\ResourceGraph\Application\Error\GraphInternal;
use Kadupul\ResourceGraph\Application\Error\GraphNotFound;
use Kadupul\ResourceGraph\Application\Error\GraphRpcException;
use Kadupul\ResourceGraph\Application\Error\GraphUnavailable;
use Kadupul\ResourceGraph\Application\Error\GraphUnknown;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcStatus;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcWebCodec;

function trailer(string $block): string
{
    return "\x80" . pack('N', strlen($block)) . $block;
}

test('a message is framed with a flag byte and a big-endian length', function (): void {
    expect(bin2hex(GrpcWebCodec::frame('abc')))->toBe('0000000003616263')
        ->and(GrpcWebCodec::frame(''))->toBe("\0\0\0\0\0");
});

test('a success is one message and an OK trailer', function (string $message): void {
    expect(GrpcWebCodec::response(GrpcWebCodec::frame($message) . trailer("grpc-status:0\r\n"), []))->toBe($message);
})->with(['', 'payload']);

test('a status in the trailer frame is its exception', function (): void {
    expect(fn() => GrpcWebCodec::response(trailer("grpc-status: 5\r\ngrpc-message: no%20such%0Athing\r\n"), []))
        ->toThrow(GraphNotFound::class, 'no such thing');
});

test('a trailers-only answer carries the status in the headers', function (): void {
    expect(fn() => GrpcWebCodec::response('', ['grpc-status' => '14', 'grpc-message' => 'down']))->toThrow(GraphUnavailable::class, 'down');
});

test('each status code has its own exception', function (): void {
    $seen = [];
    foreach (range(1, 16) as $code) {
        $seen[get_class(GrpcStatus::failure($code))] = GrpcStatus::failure($code)->status();
    }

    expect($seen)->toHaveCount(16)
        ->and(GrpcStatus::failure(99))->toBeInstanceOf(GraphUnknown::class);
});

test('anything else is refused', function (string $body, array $headers): void {
    expect(fn() => GrpcWebCodec::response($body, $headers))->toThrow(GraphInternal::class);
})->with([
    'truncated header' => ["\0\0\0", []],
    'truncated payload' => ["\0" . pack('N', 10) . 'abc' , []],
    'truncated trailer' => [GrpcWebCodec::frame('a') . "\x80" . pack('N', 20) . 'grpc-status:0', []],
    'no trailer' => [GrpcWebCodec::frame('a'), []],
    'no trailer, status header only' => [GrpcWebCodec::frame('a'), ['grpc-status' => '0']],
    'bytes after the trailer' => [trailer("grpc-status:0\r\n") . 'x', []],
    'compressed flag' => ["\x01" . pack('N', 0) . trailer("grpc-status:0\r\n"), []],
    'no status' => [trailer("x:y\r\n"), []],
    'status not a number' => [trailer("grpc-status:OK\r\n"), []],
    'OK without a message' => [trailer("grpc-status:0\r\n"), []],
    'two messages' => [GrpcWebCodec::frame('a') . GrpcWebCodec::frame('b') . trailer("grpc-status:0\r\n"), []],
    'empty' => ['', []],
]);
