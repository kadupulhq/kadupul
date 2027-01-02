<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph;

use Google\Protobuf\Internal\Message;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcWebClient;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcWebCodec;

/** Runs grpc-web-responder.php on a real Unix socket and sets what it answers. */
trait CannedResponder
{
    protected string $directory;
    /** @var ?resource */
    private $process = null;
    /** @var array<int, resource> */
    private array $pipes = [];

    protected function startResponder(): void
    {
        // A Unix socket path is limited to about 100 bytes.
        $this->directory = sys_get_temp_dir() . '/kg' . bin2hex(random_bytes(4));
        mkdir($this->directory, 0700);
        $process = proc_open([PHP_BINARY, __DIR__ . '/grpc-web-responder.php', $this->directory], [1 => ['pipe', 'w']], $this->pipes);
        self::assertIsResource($process);
        $this->process = $process;
        self::assertSame("ready\n", fgets($this->pipes[1]));
    }

    protected function stopResponder(): void
    {
        // A skipped test is torn down without having started one.
        if ($this->process === null) {
            return;
        }
        proc_terminate($this->process);
        fclose($this->pipes[1]);
        proc_close($this->process);
        foreach (['s', 'request', 'response'] as $file) {
            if (file_exists("$this->directory/$file")) {
                unlink("$this->directory/$file");
            }
        }
        rmdir($this->directory);
    }

    protected function client(int $deadlineMs = 5000, int $limit = 4_210_688): GrpcWebClient
    {
        return new GrpcWebClient("$this->directory/s", $deadlineMs, $limit);
    }

    /** @param list<string> $headers */
    protected function answer(string $body, array $headers = [], int $delayMs = 0, string $status = '200 OK'): void
    {
        $head = "HTTP/1.1 $status\r\nContent-Type: application/grpc-web+proto\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n"
            . implode('', array_map(static fn(string $header): string => "$header\r\n", $headers));
        file_put_contents("$this->directory/response", json_encode(['delay_ms' => $delayMs, 'bytes' => base64_encode("$head\r\n$body")], JSON_THROW_ON_ERROR));
    }

    protected function reply(Message $message): void
    {
        $trailer = "grpc-status:0\r\n";
        $this->answer(GrpcWebCodec::frame($message->serializeToString()) . "\x80" . pack('N', strlen($trailer)) . $trailer);
    }

    /**
     * The request the responder received: its head, and its message decoded into $into.
     *
     * @return array{string, Message}
     */
    protected function received(Message $into): array
    {
        [$head, $body] = explode("\r\n\r\n", (string) file_get_contents("$this->directory/request"), 2);
        $into->mergeFromString(substr($body, 5));

        return [$head, $into];
    }
}
