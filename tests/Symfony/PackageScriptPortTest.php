<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Kadupul\Tests\PackageScriptPortFixture;

pest()->extend(PackageScriptPortFixture::class);

dataset('ping cases', PackageScriptPortFixture::pingCases(...));

dataset('refused hosts', PackageScriptPortFixture::refusedHosts(...));

dataset('user cases', PackageScriptPortFixture::userCases(...));

dataset('uptime cases', PackageScriptPortFixture::uptimeCases(...));

dataset('memory cases', PackageScriptPortFixture::memoryCases(...));

dataset('partition cases', PackageScriptPortFixture::partitionCases(...));

dataset('apache cases', PackageScriptPortFixture::apacheCases(...));

dataset('steering hosts', PackageScriptPortFixture::steeringHosts(...));

test('ping matches perl', function (string $host, string $ping, ?string $ping6): void {
    $hasPing6 = is_file('/bin/ping6') || is_file('/sbin/ping6');
    $commands = ['$pingcmd 2>&1' => $ping];
    if ($ping6 !== null) {
        $commands['ping6 -c 1 $host 2>&1'] = $ping6;
    }
    $expected = self::perl('ping.pl', $commands, [$host]);

    $run = static fn(array $command): string => self::fixture($command[0] === 'ping6' ? (string) $ping6 : $ping);
    expect(ping_measure($host, $run, $hasPing6))->toBe($expected);
})->with('ping cases');

test('ping refuses hosts outside the allow list', function (string $host): void {
    $ran = [];
    $result = ping_measure($host, static function (array $command) use (&$ran): string {
        $ran[] = $command;

        return self::fixture('ping-linux-ipv4.txt');
    }, true);

    expect($result)->toBe('U');
    expect($ran)->toBe([]);
    expect(ping_command('host.example', 'Linux'))->toBe(['ping', '-c', '1', 'host.example']);
})->with('refused hosts');

test('process count matches perl', function (): void {
    expect((string) unix_processes_count(self::fixture('ps-linux.txt')))->toBe(self::perl('unix_processes.pl', ['ps ax' => 'ps-linux.txt']));
});

test('user count matches perl', function (string $user, string $who): void {
    $expected = self::perl('unix_users.pl', ['who' => $who], [$user]);

    expect((string) unix_users_count(self::fixture($who), unix_users_filter($user)))->toBe($expected);
})->with('user cases');

test('load average matches perl', function (string $uptime): void {
    expect(loadavg_multi_format(self::fixture($uptime)))->toBe(self::perl('loadavg_multi.pl', ['env LC_ALL=C uptime' => $uptime]));
})->with('uptime cases');

test('memory value matches perl', function (string $field): void {
    $expected = self::perl('linux_memory.pl', ['cat /proc/meminfo' => 'meminfo-linux.txt'], [$field]);

    expect(linux_memory_values($field, self::fixture('meminfo-linux.txt')))->toBe($expected);
})->with('memory cases');

/** @param list<string> $arguments */
test('partition query matches perl', function (array $arguments): void {
    $expected = self::perl('query_unix_partitions.pl', ['/bin/df -P -k -l' => 'df-linux.txt'], $arguments);
    $request = query_unix_partitions_request($arguments);

    self::assertNotNull($request);
    expect(query_unix_partitions_render($request, self::fixture('df-linux.txt')))->toBe($expected);
})->with('partition cases');

test('partition usage matches perl', function (): void {
    expect(query_unix_partitions_request(['delete']))->toBeNull();
    expect(QUERY_UNIX_PARTITIONS_USAGE)->toBe(self::perl('query_unix_partitions.pl', ['/bin/df -P -k -l' => 'df-linux.txt'], ['delete']));
});

test('modem report matches the python script', function (): void {
    // Recorded from the original script under Python 2.7 with lxml, serving this page.
    $expected = explode("\n", self::fixture('sb6141-python2-output.txt'));
    $page = self::fixture('sb6141-cmSignalData.htm');

    expect(motorola_sb6141_report('Downstream', $page))->toBe($expected[0] . "\n");
    expect(motorola_sb6141_report('Upstream', $page))->toBe($expected[1] . "\n");
    expect(motorola_sb6141_report('Stats', $page))->toBe($expected[2] . "\n");
});

test('modem reports unknown instead of failing', function (): void {
    expect(motorola_sb6141_report('Upstream', false))->toBe('UpstreamPower5:U UpstreamPower6:U UpstreamPower7:U UpstreamPower8:U' . "\n");
    expect(motorola_sb6141_report('Upstream', '<html><body>Login</body></html>'))->toBe('UpstreamPower5:U UpstreamPower6:U UpstreamPower7:U UpstreamPower8:U' . "\n");
    expect(motorola_sb6141_url('2001:db8::1'))->toBe('http://[2001:db8::1]/cmSignalData.htm');
    expect(motorola_sb6141_url('192.168.100.1:8080'))->toBe('http://192.168.100.1:8080/cmSignalData.htm');
    expect(motorola_sb6141_url('modem/../admin'))->toBeNull();
});

test('apache report is unchanged for a readable page', function (string $section, string $expected): void {
    expect(ss_apache_stats_report(self::fixture('apache-server-status-auto.txt'), $section))->toBe($expected);
})->with('apache cases');

test('apache reports unknown when there is no page', function (): void {
    // The shipped script reported eleven zero thread counts here, graphing an outage as an idle server.
    expect(ss_apache_stats_report(false, 'threads'))->toBe('thread_W:U threadS:U threadR:U threadW:U threadK:U threadD:U threadC:U threadL:U threadG:U threadI:U thread_O:U');
    expect(ss_apache_stats_report(false, 'workers'))->toBe('apache_busy_workers:U apache_idle_workers:U');
    expect(substr_count(ss_apache_stats_report(false, 'all'), ':U'))->toBe(16);
    expect(ss_apache_stats_report("Total Accesses: 401\n", 'hits'))->toBe('apache_total_hits:401');
    expect(ss_apache_stats_report("Total Accesses: 401\n", 'threads'))->toContain('thread_W:U');
});

test('apache page cannot add output fields', function (): void {
    $page = "Total Accesses: 401 apache_idle_workers:999\nCPULoad: .00123\nScoreboard: _W.Zx\n";

    expect(ss_apache_stats_report($page, 'hits'))->toBe('apache_total_hits:U');
    expect(ss_apache_stats_report($page, 'cpuload'))->toBe('apache_cpuload:.00123');
    expect(ss_apache_stats_report($page, 'threads'))->toBe('thread_W:1 threadS:0 threadR:0 threadW:1 threadK:0 threadD:0 threadC:0 threadL:0 threadG:0 threadI:0 thread_O:1');
});

// Isolated so the logging stub never meets the real cacti_log() elsewhere in the suite.
test('apache refuses hosts that steer the url', function (string $host): void {
    \Kadupul\Tests\isolated(function () use ($host): void {
        if (!function_exists('cacti_log')) {
            function cacti_log(string $message): void {}
        }

        expect(ss_apache_stats($host, 'hits'))->toBe('apache_total_hits:U');
    });
})->with('steering hosts');
