<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\MailTls;

use Symfony\Component\Process\Process;

dataset('modes', function (): iterable {
    foreach (['tls', 'ssl'] as $mode) {
        foreach (['trusted', 'untrusted', 'wrong-host'] as $certificate) {
            yield $mode . ' ' . $certificate => [$mode, $certificate];
        }
    }
});

test('encrypted delivery and certificate verification', function (string $mode, string $certificate): void {
    $directory = sys_get_temp_dir() . '/kadupul-mail-tls-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $server = null;
    $pid = null;
    try {
        certificate($directory, 'server', $certificate === 'wrong-host' ? '192.0.2.1' : '127.0.0.1');
        certificate($directory, 'other', '127.0.0.1');
        $context = stream_context_create(['ssl' => [
            'local_cert' => $directory . '/server.crt', 'local_pk' => $directory . '/server.key',
            'verify_peer' => false, // Server does not request client certificates.
        ]]);
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        expect($server)->toBeResource();
        $port = substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        $pid = pcntl_fork();
        expect($pid)->not->toBe(-1);
        if ($pid === 0) {
            try {
                serve($server, $directory . '/transcript', $mode);
                exit(0);
            } catch (\Throwable $failure) {
                // Never resume inherited PHPUnit or unwind the parent's cleanup.
                try {
                    file_put_contents($directory . '/server-error', (string) $failure);
                } finally {
                    exit(2);
                }
            }
        }
        fclose($server);
        $server = null;
        // cafile is PHP_INI_PERDIR: use a child runtime, never alter machine trust.
        $client = new Process([
            PHP_BINARY, '-d', 'openssl.cafile=' . $directory . ($certificate === 'untrusted' ? '/other.crt' : '/server.crt'),
            '-d', 'openssl.capath=', __DIR__ . '/mail_tls_client.php',
        ], dirname(__DIR__, 2));
        $client->setInput(json_encode([
            'settings_how' => '2', 'settings_from_email' => 'sender@example.test',
            'settings_test_email' => 'recipient@example.test', 'settings_smtp_host' => '127.0.0.1',
            'settings_smtp_port' => $port, 'settings_smtp_timeout' => '3', 'settings_smtp_secure' => $mode,
            'settings_smtp_username' => 'tls-user', 'settings_smtp_password' => 'tls-fixture-secret',
        ], JSON_THROW_ON_ERROR));
        $client->setTimeout(15);
        $status = $client->run();
        pcntl_waitpid($pid, $childStatus);
        expect(pcntl_wifexited($childStatus))->toBeTrue()
            ->and(pcntl_wexitstatus($childStatus))->toBe(0, is_file($directory . '/server-error') ? file_get_contents($directory . '/server-error') : $client->getOutput() . $client->getErrorOutput());
        $transcript = file_get_contents($directory . '/transcript');
        $output = $client->getOutput() . $client->getErrorOutput();
        expect($status)->toBe($certificate === 'trusted' ? 0 : 1, $output)
            ->and($output)->not->toContain('tls-fixture-secret')
            ->and(substr_count($transcript, "STARTTLS\r\n"))->toBe($mode === 'tls' ? 1 : 0);
        if ($certificate === 'trusted') {
            expect($output)->toContain('SMTP server accepted')
                ->and($transcript)->toContain("TLS established\n")
                ->toContain('AUTH PLAIN ')
                ->toContain('Subject: Kadupul test email')
                ->and(substr_count($transcript, 'MAIL FROM:'))->toBe(1)
                ->and(substr_count($transcript, 'EHLO '))->toBe($mode === 'tls' ? 2 : 1)
                ->and(strpos($transcript, "TLS established\n"))->toBeLessThan(strpos($transcript, 'AUTH PLAIN '));
        } else {
            expect($output)->toContain('could not be confirmed')
                ->and($transcript)->not->toContain('AUTH PLAIN ')
                ->not->toContain('MAIL FROM:');
        }
    } finally {
        if (is_resource($server)) {
            fclose($server);
        }
        if ($pid !== null && $pid > 0 && pcntl_waitpid($pid, $unused, WNOHANG) === 0) {
            posix_kill($pid, SIGTERM);
            pcntl_waitpid($pid, $unused);
        }
        foreach (glob($directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
})->with('modes');

function certificate(string $directory, string $name, string $ip): void
{
    $config = $directory . '/' . $name . '.cnf';
    file_put_contents($config, "[req]\ndistinguished_name=dn\nx509_extensions=extensions\n[dn]\n[extensions]\nsubjectAltName=IP:$ip\nbasicConstraints=critical,CA:TRUE\n");
    $options = ['config' => $config, 'digest_alg' => 'sha256', 'private_key_bits' => 2048];
    $key = openssl_pkey_new($options);
    $csr = openssl_csr_new(['commonName' => $ip], $key, $options);
    $cert = openssl_csr_sign($csr, null, $key, 1, $options);
    expect(openssl_x509_export_to_file($cert, $directory . '/' . $name . '.crt'))->toBeTrue()
        ->and(openssl_pkey_export_to_file($key, $directory . '/' . $name . '.key', null, $options))->toBeTrue();
}

test('reply handles closed peer and restores caller handler', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->toBeArray();
    $handler = static function (): never {
        throw new \RuntimeException('Caller handler must not receive expected peer closure.');
    };
    set_error_handler($handler);
    try {
        expect(writeReply($pair[0], "220 ready\r\n"))->toBeTrue()
            ->and(fread($pair[1], 11))->toBe("220 ready\r\n");
        fclose($pair[1]);
        expect(writeReply($pair[0], "220 ready\r\n"))->toBeFalse();
        $active = set_error_handler(null);
        restore_error_handler();
        expect($active)->toBe($handler);
    } finally {
        restore_error_handler();
        fclose($pair[0]);
        if (is_resource($pair[1])) fclose($pair[1]);
    }
});

test('unrelated write failure throws and restores caller handler', function (): void {
    $stream = fopen(sys_get_temp_dir(), 'r');
    $handler = static fn(): bool => true;
    set_error_handler($handler);
    try {
        expect(fn() => writeReply($stream, "220 ready\r\n"))->toThrow(function (\ErrorException $error): void {
            expect($error->getSeverity())->toBe(E_NOTICE)
                ->and($error->getMessage())->toContain('fwrite()');
        }, message: 'An unrelated write warning must not be treated as peer EOF.');
        $active = set_error_handler(null);
        restore_error_handler();
        expect($active)->toBe($handler);
    } finally {
        restore_error_handler();
        fclose($stream);
    }
});

test('reply preserves suffix across real socket backpressure', function (): void {
    $reply = str_repeat("250 reply payload\r\n", 65536);
    $probe = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($probe)->toBeArray();
    try {
        expect(socket_set_option(socket_import_stream($probe[0]), SOL_SOCKET, SO_SNDBUF, 4096))->toBeTrue()
            ->and(stream_set_blocking($probe[0], false))->toBeTrue();
        $written = fwrite($probe[0], $reply);
        expect($written)->toBeInt()
            ->toBeGreaterThan(0)
            ->toBeLessThan(strlen($reply), 'Native socket must actually produce a positive short write.');
    } finally {
        fclose($probe[0]);
        fclose($probe[1]);
    }

    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->toBeArray()
        ->and(socket_set_option(socket_import_stream($pair[0]), SOL_SOCKET, SO_SNDBUF, 4096))->toBeTrue()
        ->and(stream_set_blocking($pair[0], false))->toBeTrue();
    $capture = tempnam(sys_get_temp_dir(), 'kadupul-mail-short-write-');
    $pid = pcntl_fork();
    expect($pid)->not->toBe(-1);
    if ($pid === 0) {
        try {
            fclose($pair[0]);
            stream_set_timeout($pair[1], 5);
            usleep(100000); // Real kernel backpressure before the reader drains.
            $received = stream_get_contents($pair[1]);
            file_put_contents($capture, $received);
            fclose($pair[1]);
            exit(0);
        } catch (\Throwable) {
            exit(2);
        }
    }
    fclose($pair[1]);
    try {
        $complete = writeReply($pair[0], $reply);
        fclose($pair[0]);
        pcntl_waitpid($pid, $status);
        expect(pcntl_wifexited($status))->toBeTrue()
            ->and(pcntl_wexitstatus($status))->toBe(0)
            ->and($complete)->toBeTrue('A positive short write must retain and send its remaining suffix.')
            ->and(file_get_contents($capture))->toBe($reply);
    } finally {
        if (is_resource($pair[0])) fclose($pair[0]);
        if (pcntl_waitpid($pid, $unused, WNOHANG) === 0) {
            posix_kill($pid, SIGTERM);
            pcntl_waitpid($pid, $unused);
        }
        unlink($capture);
    }
});

function writeReply($connection, string $reply): bool
{
    // Certificate rejection can close the peer just after the server's TLS
    // handshake. Treat that closure as EOF, preserving all other warnings.
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if (preg_match('/\bfwrite\(\):.*(?:Broken pipe|Connection reset(?: by peer)?|peer closed|connection closed)/is', $message)) {
            return true;
        }
        throw new \ErrorException($message, 0, $severity, $file, $line);
    }, E_WARNING | E_NOTICE);
    try {
        $offset = 0;
        $length = strlen($reply);
        $nonBlocking = !stream_get_meta_data($connection)['blocked'];
        $deadline = hrtime(true) + 5_000_000_000;
        while ($offset < $length) {
            if ($nonBlocking) {
                // A constrained native socket may accept only a prefix. Wait
                // for bounded writable readiness rather than spin at EAGAIN.
                $remaining = $deadline - hrtime(true);
                if ($remaining <= 0) return false;
                $read = $except = [];
                $write = [$connection];
                $ready = stream_select($read, $write, $except, intdiv($remaining, 1_000_000_000), intdiv($remaining % 1_000_000_000, 1000));
                if ($ready !== 1) return false;
            }
            $written = fwrite($connection, substr($reply, $offset));
            if ($written === false || $written === 0) return false;
            $offset += $written;
        }
        return true;
    } finally {
        restore_error_handler();
    }
}

function serve($server, string $capture, string $mode): void
{
    $connection = stream_socket_accept($server, 10);
    if ($connection === false) {
        throw new \RuntimeException('SMTP fixture did not accept a connection.');
    }
    stream_set_timeout($connection, 5);
    $transcript = '';
    $encrypted = false;
    if ($mode === 'ssl') {
        $encrypted = @stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true;
        if ($encrypted) {
            $transcript .= "TLS established\n";
        }
    }
    if ($mode === 'tls' || $encrypted) {
        if (!writeReply($connection, "220 localhost TLS fixture\r\n")) {
            file_put_contents($capture, $transcript);
            fclose($connection);
            fclose($server);
            return;
        }
        $data = false;
        while (($line = fgets($connection)) !== false) {
            $transcript .= $line;
            if ($data) {
                if ($line === ".\r\n") {
                    $data = false;
                    if (!writeReply($connection, "250 queued\r\n")) {
                        break;
                    }
                }
            } elseif ($line === "STARTTLS\r\n") {
                if (!writeReply($connection, "220 start TLS\r\n")) {
                    break;
                }
                if (@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
                    break;
                }
                $encrypted = true;
                $transcript .= "TLS established\n";
            } elseif (str_starts_with($line, 'EHLO ')) {
                if (!writeReply($connection, $encrypted ? "250-localhost\r\n250 AUTH PLAIN\r\n" : "250-localhost\r\n250 STARTTLS\r\n")) {
                    break;
                }
            } elseif (str_starts_with($line, 'AUTH PLAIN ')) {
                $expected = 'AUTH PLAIN ' . base64_encode("tls-user\0tls-user\0tls-fixture-secret") . "\r\n";
                if (!writeReply($connection, $encrypted && $line === $expected ? "235 authenticated\r\n" : "535 rejected\r\n")) {
                    break;
                }
            } elseif ($line === "DATA\r\n") {
                $data = true;
                if (!writeReply($connection, "354 send message\r\n")) {
                    break;
                }
            } elseif ($line === "QUIT\r\n") {
                if (!writeReply($connection, "221 goodbye\r\n")) {
                    break;
                }
                break;
            } else {
                if (!writeReply($connection, "250 ok\r\n")) {
                    break;
                }
            }
        }
    }
    file_put_contents($capture, $transcript);
    fclose($connection);
    fclose($server);
}
