<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The PHP ports of the bundled Perl and Python data input scripts must print
 * what the originals printed. The Perl scripts are the oracle: each runs with
 * only its command replaced by `cat` of the same captured output.
 */
abstract class PackageScriptPortFixture extends TestCase
{
    protected const FIXTURES = __DIR__ . '/../Fixtures/package-scripts/';

    protected static string $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(__DIR__, 2);
        foreach (['ping', 'unix_processes', 'unix_users', 'loadavg_multi', 'linux_memory', 'query_unix_partitions', 'motorola_surfboard_SB6141'] as $script) {
            require_once self::$root . '/scripts/' . $script . '.php';
        }

        // The collector only bootstraps Kadupul when the script server has not; its file-level error_reporting(0) must not leak into the suite.
        $level = error_reporting();
        $called_by_script_server = true;
        require_once self::$root . '/scripts/ss_apache_stats.php';
        error_reporting($level);
    }

    protected static function fixture(string $name): string
    {
        $contents = file_get_contents(self::FIXTURES . $name);
        self::assertIsString($contents);

        return $contents;
    }

    /**
     * Runs a Perl script from scripts/ with each command replaced by `cat` of a fixture.
     *
     * @param array<string, string> $commands Perl source text => fixture name
     * @param list<string>          $arguments
     */
    protected static function perl(string $script, array $commands, array $arguments = []): string
    {
        if (!is_executable('/usr/bin/perl')) {
            self::markTestSkipped('The Perl oracle needs /usr/bin/perl.');
        }
        $source = file_get_contents(self::$root . '/scripts/' . $script);
        self::assertIsString($source);
        foreach ($commands as $command => $fixture) {
            self::assertStringContainsString($command, $source, 'The oracle must replace a command the script really runs.');
            $source = str_replace($command, 'cat ' . realpath(self::FIXTURES . $fixture), $source);
        }
        $copy = tempnam(sys_get_temp_dir(), 'kadupul-perl-oracle');
        self::assertIsString($copy);
        try {
            file_put_contents($copy, $source);
            $process = proc_open(['/usr/bin/perl', $copy, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        } finally {
            unlink($copy);
        }
        self::assertIsString($output);

        return $output;
    }

    /** @return array<string, array{string, string, ?string}> */
    public static function pingCases(): array
    {
        return [
            'IPv4' => ['127.0.0.1', 'ping-linux-ipv4.txt', null],
            'transport prefix' => ['tcp:127.0.0.1', 'ping-linux-ipv4.txt', null],
            'microseconds' => ['192.0.2.1', 'ping-linux-usec.txt', null],
            'unknown host falls back to ping6' => ['nonexist.invalid', 'ping-linux-unknown-host.txt', 'ping-linux-ipv6.txt'],
            'unknown host without a ping6 reply' => ['nonexist.invalid', 'ping-linux-unknown-host.txt', 'ping-linux-unknown-host.txt'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function refusedHosts(): array
    {
        // ping.pl ran `ping -c 1` with no host for these, which prints no time, so U.
        return ['space' => ['a b'], 'shell metacharacter' => ['host;id'], 'reads as an option' => ['-fc100000']];
    }

    /** @return array<string, array{string, string}> */
    public static function userCases(): array
    {
        return [
            'every session, Linux' => ['', 'who-linux.txt'],
            'one user, Linux' => ['operator', 'who-linux.txt'],
            'argument outside the allow-list counts everyone' => ['op;rm', 'who-linux.txt'],
            'one user, macOS' => ['operator', 'who-macos.txt'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function uptimeCases(): array
    {
        return ['Linux' => ['uptime-linux.txt'], 'macOS, which the pattern does not match' => ['uptime-macos.txt']];
    }

    /** @return array<string, array{string}> */
    public static function memoryCases(): array
    {
        return ['MemFree' => ['MemFree'], 'Cached' => ['Cached'], 'SwapFree' => ['SwapFree'], 'no such field' => ['Nothing'], 'rejected' => ['Mem;Free']];
    }

    /** @return array<string, array{list<string>}> */
    public static function partitionCases(): array
    {
        return [
            'index' => [['index']],
            'num_indexes' => [['num_indexes']],
            'query mount' => [['query', 'mount']],
            'query percent' => [['query', 'percent']],
            'get available' => [['get', 'available', '/dev/vdb1']],
            'get for another device' => [['get', 'available', '/dev/sda1']],
            'unknown field' => [['query', 'size']],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function apacheCases(): array
    {
        // Recorded from the shipped ss_apache_stats() fetching this page over HTTP.
        $threads = 'thread_W:74 threadS:0 threadR:0 threadW:1 threadK:0 threadD:0 threadC:0 threadL:0 threadG:0 threadI:0 thread_O:325';

        return [
            'all' => ['all', 'apache_total_hits:401 apache_total_kbytes:77 apache_busy_workers:1 apache_idle_workers:74 ' . $threads],
            'hits' => ['hits', 'apache_total_hits:401'],
            'kbytes' => ['kbytes', 'apache_total_kbytes:77'],
            'workers' => ['workers', 'apache_busy_workers:1 apache_idle_workers:74'],
            'cpuload absent from the page' => ['cpuload', ''],
            'threads' => ['threads', $threads],
        ];
    }

    /** @return array<string, array{string}> */
    public static function steeringHosts(): array
    {
        return ['path' => ['web/x?'], 'credentials' => ['user@evil.example'], 'fragment' => ['web#x'], 'space' => ['web x']];
    }
}
