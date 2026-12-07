<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Domain\Settings\SettingsPage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * bin/legacy-settings.php and lib/settings_worker.php run as the real child
 * process behind the shared console handoff. Byte-identical copies sit beside a stand-in
 * include/auth.php that declares a core tab and a plugin tab and records the
 * database calls, so each case asserts what the worker wrote, not only its exit.
 */
final class SettingsWorkerTest extends TestCase
{
    private const string SESSION_ID = 'abcdefghijklmnopqrstuvwxyz012345';

    private string $root;

    private string $directory;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/settings-worker-' . bin2hex(random_bytes(8));
        foreach (['', '/bin', '/include', '/lib', '/sessions'] as $folder) {
            self::assertTrue(mkdir($this->directory . $folder, 0700));
        }
        foreach (['bin/legacy-console-handoff.php', 'bin/legacy-settings.php', 'lib/settings_worker.php'] as $file) {
            self::assertTrue(copy($this->root . '/' . $file, $this->directory . '/' . $file));
        }
        self::assertTrue(copy($this->root . '/tests/Fixtures/settings-worker-bootstrap.php', $this->directory . '/include/auth.php'));
    }

    protected function tearDown(): void
    {
        foreach (['/sessions/*', '/bin/*', '/include/*', '/lib/*', '/*'] as $pattern) {
            foreach (glob($this->directory . $pattern) ?: [] as $file) {
                is_dir($file) ? rmdir($file) : unlink($file);
            }
        }
        rmdir($this->directory);
    }

    public function testTheWorkerReadsTheEffectiveTabsIncludingAPluginTab(): void
    {
        $run = $this->worker(['operation' => 'page', 'tab' => 'fixture'], stored: ['fixture_mode' => 'fast']);

        self::assertSame(0, $run['exit'], $run['stderr']);
        $page = SettingsPage::fromArray($run['answer']['page']);
        self::assertSame(['general' => 'General', 'mail' => 'Mail/Reporting/DNS', 'fixture' => 'Fixture'], $page->tabs);
        self::assertSame('fixture', $page->tab);
        self::assertSame(['fixture_mode' => 'fast', 'fixture_enabled' => ''], array_combine(
            array_map(static fn($field): string => $field->name, $page->fields),
            array_map(static fn($field): string|array|null => $field->value, $page->fields)
        ));
        self::assertSame([], $run['calls']);

        // Without a tab, the worker opens the one this session used last.
        $remembered = $this->worker(['operation' => 'page', 'tab' => null], session: ['sess_settings_tab' => 'mail']);
        self::assertSame('mail', $remembered['answer']['page']['tab']);
    }

    public function testStoredSecretsNeverReachTheAnswer(): void
    {
        $run = $this->worker(['operation' => 'page', 'tab' => 'mail'], stored: ['settings_smtp_password' => 'stored-smtp-secret', 'oauth2_client_secret' => 'stored-oauth-secret']);

        self::assertSame(0, $run['exit'], $run['stderr']);
        self::assertStringNotContainsString('stored-smtp-secret', $run['stdout']);
        self::assertStringNotContainsString('stored-oauth-secret', $run['stdout']);
        self::assertSame([true, true], array_column($run['answer']['page']['fields'], 'secret'));
    }

    public function testTheClearBoxEmptiesAStoredTextSecret(): void
    {
        $run = $this->worker(['operation' => 'save', 'tab' => 'mail', 'fields' => ['settings_smtp_password' => '', 'settings_smtp_password_confirm' => '',
            'oauth2_client_secret' => '', 'oauth2_client_secret_clear' => 'on']], stored: ['settings_smtp_password' => 'stored-smtp-secret', 'oauth2_client_secret' => 'stored-oauth-secret']);

        self::assertSame(0, $run['exit'], $run['stderr']);
        self::assertSame('saved', $run['answer']['result']['status']);
        // The password is untouched; only the cleared text secret is written, as empty.
        $writes = array_values(array_filter($run['calls'], static fn(array $call): bool => $call[0] === 'execute' && str_starts_with($call[1], 'REPLACE')));
        self::assertSame([['execute', 'REPLACE INTO settings (name, value) VALUES (?, ?)', ['oauth2_client_secret', ''], 'main']], $writes);
    }

    public function testAnAdmittedSaveWritesBoundRowsRunsTheHooksAndReplicates(): void
    {
        $run = $this->worker(['operation' => 'save', 'tab' => 'fixture', 'fields' => ['fixture_mode' => 'fast', 'fixture_enabled' => 'on', "x');DROP" => 'ignored']]);

        // A field name outside the declared grammar refuses the whole command.
        self::assertSame(1, $run['exit']);
        self::assertSame([], $run['calls']);

        $run = $this->worker(['operation' => 'save', 'tab' => 'fixture', 'fields' => ['fixture_mode' => "fast", 'fixture_enabled' => 'on', 'unrelated' => 'x']]);
        self::assertSame(0, $run['exit'], $run['stderr']);
        self::assertSame('saved', $run['answer']['result']['status']);
        // The POST cannot start a read worker, so the saved tab comes back with the result.
        self::assertSame('fixture', $run['answer']['page']['tab']);
        self::assertSame([
            ['begin'],
            ['execute', 'REPLACE INTO settings (name, value) VALUES (?, ?)', ['fixture_mode', 'fast'], 'main'],
            ['execute', 'REPLACE INTO settings (name, value) VALUES (?, ?)', ['fixture_enabled', 'on'], 'main'],
            ['commit'],
            ['snmpagent'],
            ['hook', 'global_settings_update', 'fixture', 'fast'],
            ['execute', 'INSERT INTO settings (name, value) VALUES (?, ?), (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
                ['fixture_mode', 'fast', 'fixture_enabled', 'on'], 'collector-2'],
        ], $run['calls']);
        self::assertSame([
            ['level' => 'warning', 'text' => 'Settings save to Data Collector 3 skipped due to heartbeat.'],
            ['level' => 'info', 'text' => 'Save Successful. Settings replicated to Remote Data Collectors.'],
        ], $run['answer']['result']['messages']);
    }

    public function testARefusedSaveWritesNothingAndRunsNoHooks(): void
    {
        $run = $this->worker(['operation' => 'save', 'tab' => 'general', 'fields' => ['site_name' => str_repeat('x', 21), 'poller_interval' => '300', 'cron_interval' => '60']]);

        self::assertSame(0, $run['exit'], $run['stderr']);
        self::assertSame('invalid', $run['answer']['result']['status']);
        self::assertSame(['site_name', 'cron_interval'], $run['answer']['result']['invalid']);
        self::assertSame([], $run['calls']);
        // A tab the hooks did not declare is reported, not saved.
        $missing = $this->worker(['operation' => 'save', 'tab' => 'removed', 'fields' => ['x' => 'y']]);
        self::assertSame('not_found', $missing['answer']['result']['status']);
        self::assertSame([], $missing['calls']);
    }

    public function testTheTestEmailReportComesBackAsPlainLines(): void
    {
        $run = $this->worker(['operation' => 'test_mail', 'tab' => null]);

        self::assertSame(0, $run['exit'], $run['stderr']);
        self::assertSame(['Checking Configuration...', 'Method: SMTP', 'alert(1)'], $run['answer']['lines']);
        self::assertSame('mail', $run['answer']['page']['tab']);
        self::assertSame([['email_test']], $run['calls']);
    }

    public function testActorsWithoutRealm15AreRefusedBeforeAnyWork(): void
    {
        foreach ([['realms' => [8]], ['session' => ['sess_user_id' => 7, 'sess_user_credential' => str_repeat('b', 64)]]] as $case) {
            $run = $this->worker(['operation' => 'save', 'tab' => 'fixture', 'fields' => ['fixture_mode' => 'fast']], ...$case);
            self::assertSame(1, $run['exit']);
            self::assertSame('{"status":"failed"}', $run['stdout']);
            self::assertSame('identity', json_decode($run['stderr'], true, 4, JSON_THROW_ON_ERROR)['phase']);
            self::assertSame([], $run['calls']);
        }
    }

    public function testMalformedCommandsAreRefusedBeforeTheBootstrap(): void
    {
        foreach ([
            'save without a tab' => ['operation' => 'save', 'tab' => null, 'fields' => ['a' => 'b']],
            'page with fields' => ['operation' => 'page', 'tab' => 'general', 'fields' => ['a' => 'b']],
            'unknown operation' => ['operation' => 'delete', 'tab' => 'general'],
            'tab outside the grammar' => ['operation' => 'page', 'tab' => '../general'],
            'missing tab' => ['operation' => 'page'],
        ] as $case => $command) {
            $run = $this->worker($command);
            self::assertSame(1, $run['exit'], $case);
            self::assertSame('handoff', json_decode($run['stderr'], true, 4, JSON_THROW_ON_ERROR)['phase'], $case);
            self::assertSame(null, $run['calls'], $case);
        }
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<string, string> $stored
     * @param array<string, mixed>|null $session
     * @param list<int> $realms
     * @return array{exit: ?int, stdout: string, stderr: string, answer: array<string, mixed>|null, calls: list<mixed>|null}
     */
    private function worker(array $operation, array $stored = [], ?array $session = null, array $realms = [8, 15]): array
    {
        $session ??= [];
        $session += ['sess_user_id' => 7, 'sess_user_credential' => str_repeat('a', 64)];
        file_put_contents($this->directory . '/scenario.json', json_encode(['autoload' => $this->root . '/include/vendor/autoload.php', 'session' => $session,
            'realms' => $realms, 'stored' => $stored, 'local' => [], 'collector' => 1], JSON_THROW_ON_ERROR));
        if (is_file($this->directory . '/calls.json')) {
            unlink($this->directory . '/calls.json');
        }
        $command = $operation + ['fields' => new \stdClass(), 'actor' => 7, 'credential' => str_repeat('a', 64), 'session_id' => self::SESSION_ID,
            'session_path' => $this->directory . '/sessions', 'page_path' => '/kadupul/settings.php', 'server' => ['HTTP_HOST' => 'example.test'],
            'cookies' => ['Cacti' => self::SESSION_ID], 'query' => []];
        $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', $this->directory . '/bin/legacy-settings.php'], $this->directory);
        $process->setInput(json_encode($command, JSON_THROW_ON_ERROR));
        $process->setTimeout(30);
        $process->run();
        $answer = json_decode($process->getOutput(), true, 16);

        return ['exit' => $process->getExitCode(), 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput(),
            'answer' => is_array($answer) && ($answer['status'] ?? null) === 'ok' ? $answer : null,
            'calls' => is_file($this->directory . '/calls.json') ? json_decode((string) file_get_contents($this->directory . '/calls.json'), true, 16, JSON_THROW_ON_ERROR) : null];
    }
}
