<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * A one-connection-at-a-time HTTP/1.1 server on a Unix socket, for
 * GrpcWebClientTest. It stores each request and replays the canned bytes.
 */

$directory = $argv[1];
$server = stream_socket_server("unix://$directory/s", $code, $message);
if ($server === false) {
    exit(1);
}
echo "ready\n";
while (true) {
    $connection = @stream_socket_accept($server, 60);
    if ($connection === false) {
        exit(0);
    }
    $request = '';
    while (!str_contains($request, "\r\n\r\n") && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
        $request .= $chunk;
    }
    [$head, $body] = explode("\r\n\r\n", $request, 2) + [1 => ''];
    $length = preg_match('/^Content-Length: (\d+)/mi', $head, $match) === 1 ? (int) $match[1] : 0;
    while (strlen($body) < $length && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
        $body .= $chunk;
    }
    file_put_contents("$directory/request", "$head\r\n\r\n$body");
    $canned = json_decode((string) file_get_contents("$directory/response"), true);
    usleep($canned['delay_ms'] * 1000);
    @fwrite($connection, (string) base64_decode($canned['bytes'], true));
    fclose($connection);
}
