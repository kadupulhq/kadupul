<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Grpc;

use Google\Protobuf\Internal\Message;
use Kadupul\ResourceGraph\Application\Error\GraphDeadlineExceeded;
use Kadupul\ResourceGraph\Application\Error\GraphInternal;
use Kadupul\ResourceGraph\Application\Error\GraphResourceExhausted;
use Kadupul\ResourceGraph\Application\Error\GraphRpcException;
use Kadupul\ResourceGraph\Application\Error\GraphUnavailable;

/**
 * Unary gRPC-Web over HTTP/1.1 on one Unix socket (ADR 0019). A call has a
 * deadline that the daemon is told and curl enforces, reads no more than the
 * response limit, and is never retried. No failure names the socket.
 */
final readonly class GrpcWebClient
{
    /** The contract's message limit, with room for the frame header and the trailers. */
    private const int MAX_RESPONSE_BYTES = 4 * 1024 * 1024 + 16 * 1024;
    private const int MAX_HEADER_BYTES = 32 * 1024;

    public function __construct(private ?string $socket, private int $deadlineMs, private int $maxResponseBytes = self::MAX_RESPONSE_BYTES) {}

    /**
     * @param string $method the service and method, such as kadupul.graph.v1.GraphRead/GetResource
     * @param Message $response an empty message, filled with the answer
     * @throws GraphRpcException
     */
    public function unary(string $method, Message $request, Message $response): void
    {
        if ($this->socket === null || $this->socket === '') {
            throw new GraphUnavailable('The graph daemon socket is not configured.');
        }
        $body = '';
        $headers = [];
        $headerBytes = 0;
        $exceeded = false;
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_UNIX_SOCKET_PATH => $this->socket,
            CURLOPT_URL => 'http://localhost/' . $method,
            CURLOPT_PROXY => '',
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => $this->deadlineMs,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => GrpcWebCodec::frame($request->serializeToString()),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/grpc-web+proto',
                'Accept: application/grpc-web+proto',
                'X-Grpc-Web: 1',
                'grpc-timeout: ' . $this->deadlineMs . 'm',
                'Expect:',
            ],
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $curl, string $line) use (&$headers, &$headerBytes): int {
                $headerBytes += strlen($line);
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return $headerBytes > self::MAX_HEADER_BYTES ? 0 : strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function (\CurlHandle $curl, string $chunk) use (&$body, &$exceeded): int {
                if (strlen($body) + strlen($chunk) > $this->maxResponseBytes) {
                    $exceeded = true;

                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
        curl_exec($curl);
        $error = curl_errno($curl);
        if ($exceeded) {
            throw new GraphResourceExhausted('The graph daemon response is larger than the limit.');
        }
        if ($error === CURLE_OPERATION_TIMEDOUT) {
            throw new GraphDeadlineExceeded('The graph daemon did not answer before the deadline.');
        }
        if ($error !== 0 || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new GraphUnavailable('The graph daemon cannot be reached.');
        }
        $message = GrpcWebCodec::response($body, $headers);
        try {
            $response->mergeFromString($message);
        } catch (\Exception) {
            throw new GraphInternal('The graph daemon sent a message that cannot be read.');
        }
    }
}
