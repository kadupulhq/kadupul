<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SettingsWorker;

use Kadupul\Platform\Domain\Settings\SettingsPage;
use Symfony\Component\Process\Process;

// bin/legacy-settings.php and lib/settings_worker.php run as the real child
// process behind the shared console handoff. Byte-identical copies sit beside a stand-in
// include/auth.php that declares a core tab and a plugin tab and records the
// database calls, so each case asserts what the worker wrote, not only its exit.

const SESSION_ID = 'abcdefghijklmnopqrstuvwxyz012345';

beforeEach(function (): void {
    $this->root = dirname(__DIR__, 2);
    $this->directory = (string) realpath(sys_get_temp_dir()) . '/settings-worker-' . bin2hex(random_bytes(8));
    foreach (['', '/bin', '/include', '/lib', '/sessions'] as $folder) {
        expect(mkdir($this->directory . $folder, 0700))->toBeTrue();
    }
    foreach (['bin/legacy-console-handoff.php', 'bin/worker-io.php', 'bin/legacy-settings.php', 'lib/settings_worker.php'] as $file) {
        expect(copy($this->root . '/' . $file, $this->directory . '/' . $file))->toBeTrue();
    }
    expect(copy($this->root . '/tests/Fixtures/settings-worker-bootstrap.php', $this->directory . '/include/auth.php'))->toBeTrue();
});

afterEach(function (): void {
    foreach (['/sessions/*', '/bin/*', '/include/*', '/lib/*', '/*'] as $pattern) {
        foreach (glob($this->directory . $pattern) ?: [] as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }
    }
    rmdir($this->directory);
});

test('the worker reads the effective tabs including a plugin tab', function (): void {
    $run = worker(['operation' => 'page', 'tab' => 'fixture'], stored: ['fixture_mode' => 'fast']);

    expect($run['exit'])->toBe(0, $run['stderr']);
    $page = SettingsPage::fromArray($run['answer']['page']);
    expect($page->tabs)->toBe(['general' => 'General', 'mail' => 'Mail/Reporting/DNS', 'fixture' => 'Fixture'])
        ->and($page->tab)->toBe('fixture')
        ->and(array_combine(
            array_map(static fn($field): string => $field->name, $page->fields),
            array_map(static fn($field): string|array|null => $field->value, $page->fields)
        ))->toBe(['fixture_mode' => 'fast', 'fixture_enabled' => ''])
        ->and($run['calls'])->toBe([]);

    // Without a tab, the worker opens the one this session used last.
    $remembered = worker(['operation' => 'page', 'tab' => null], session: ['sess_settings_tab' => 'mail']);
    expect($remembered['answer']['page']['tab'])->toBe('mail');
});

test('stored secrets never reach the answer', function (): void {
    $run = worker(['operation' => 'page', 'tab' => 'mail'], stored: ['settings_smtp_password' => 'stored-smtp-secret', 'oauth2_client_secret' => 'stored-oauth-secret']);

    expect($run['exit'])->toBe(0, $run['stderr'])
        ->and($run['stdout'])->not->toContain('stored-smtp-secret')
        ->not->toContain('stored-oauth-secret')
        ->and(array_column($run['answer']['page']['fields'], 'secret'))->toBe([true, true]);
});

test('the clear box empties a stored text secret', function (): void {
    $run = worker(['operation' => 'save', 'tab' => 'mail', 'fields' => ['settings_smtp_password' => '', 'settings_smtp_password_confirm' => '',
        'oauth2_client_secret' => '', 'oauth2_client_secret_clear' => 'on']], stored: ['settings_smtp_password' => 'stored-smtp-secret', 'oauth2_client_secret' => 'stored-oauth-secret']);

    expect($run['exit'])->toBe(0, $run['stderr'])
        ->and($run['answer']['result']['status'])->toBe('saved');
    // The password is untouched; only the cleared text secret is written, as empty.
    $writes = array_values(array_filter($run['calls'], static fn(array $call): bool => $call[0] === 'execute' && str_starts_with($call[1], 'REPLACE')));
    expect($writes)->toBe([['execute', 'REPLACE INTO settings (name, value) VALUES (?, ?)', ['oauth2_client_secret', ''], 'main']]);
});

test('an admitted save writes bound rows runs the hooks and replicates', function (): void {
    $run = worker(['operation' => 'save', 'tab' => 'fixture', 'fields' => ['fixture_mode' => 'fast', 'fixture_enabled' => 'on', "x');DROP" => 'ignored']]);

    // A field name outside the declared grammar refuses the whole command.
    expect($run['exit'])->toBe(1)
        ->and($run['calls'])->toBe([]);

    $run = worker(['operation' => 'save', 'tab' => 'fixture', 'fields' => ['fixture_mode' => "fast", 'fixture_enabled' => 'on', 'unrelated' => 'x']]);
    expect($run['exit'])->toBe(0, $run['stderr'])
        ->and($run['answer']['result']['status'])->toBe('saved');
    // The POST cannot start a read worker, so the saved tab comes back with the result.
    expect($run['answer']['page']['tab'])->toBe('fixture')
        ->and($run['calls'])->toBe([
            ['begin'],
            ['execute', 'REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?)', ['fixture_mode', 'fast', 'fixture_enabled', 'on'], 'main'],
            ['commit'],
            ['snmpagent'],
            ['hook', 'global_settings_update', 'fixture', 'fast'],
            ['execute', 'INSERT INTO settings (name, value) VALUES (?, ?), (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
                ['fixture_mode', 'fast', 'fixture_enabled', 'on'], 'collector-2'],
        ])
        ->and($run['answer']['result']['messages'])->toBe([
            ['level' => 'warning', 'text' => 'Settings save to Data Collector 3 skipped due to heartbeat.'],
            ['level' => 'info', 'text' => 'Save Successful. Settings replicated to Remote Data Collectors.'],
        ]);
});

test('a refused save writes nothing and runs no hooks', function (): void {
    $run = worker(['operation' => 'save', 'tab' => 'general', 'fields' => ['site_name' => str_repeat('x', 21), 'poller_interval' => '300', 'cron_interval' => '60']]);

    expect($run['exit'])->toBe(0, $run['stderr'])
        ->and($run['answer']['result']['status'])->toBe('invalid')
        ->and($run['answer']['result']['invalid'])->toBe(['site_name', 'cron_interval'])
        ->and($run['calls'])->toBe([]);
    // A tab the hooks did not declare is reported, not saved.
    $missing = worker(['operation' => 'save', 'tab' => 'removed', 'fields' => ['x' => 'y']]);
    expect($missing['answer']['result']['status'])->toBe('not_found')
        ->and($missing['calls'])->toBe([]);
});

test('the test email report comes back as plain lines', function (): void {
    $run = worker(['operation' => 'test_mail', 'tab' => null]);

    expect($run['exit'])->toBe(0, $run['stderr'])
        ->and($run['answer']['lines'])->toBe(['Checking Configuration...', 'Method: SMTP', 'alert(1)'])
        ->and($run['answer']['page']['tab'])->toBe('mail')
        ->and($run['calls'])->toBe([['email_test']]);
});

test('actors without realm 15 are refused before any work', function (): void {
    foreach ([['realms' => [8]], ['session' => ['sess_user_id' => 7, 'sess_user_credential' => str_repeat('b', 64)]]] as $case) {
        $run = worker(['operation' => 'save', 'tab' => 'fixture', 'fields' => ['fixture_mode' => 'fast']], ...$case);
        expect($run['exit'])->toBe(1)
            ->and($run['stdout'])->toBe('{"status":"failed"}')
            ->and(json_decode($run['stderr'], true, 4, JSON_THROW_ON_ERROR)['phase'])->toBe('identity')
            ->and($run['calls'])->toBe([]);
    }
});

test('malformed commands are refused before the bootstrap', function (): void {
    foreach ([
        'save without a tab' => ['operation' => 'save', 'tab' => null, 'fields' => ['a' => 'b']],
        'page with fields' => ['operation' => 'page', 'tab' => 'general', 'fields' => ['a' => 'b']],
        'unknown operation' => ['operation' => 'delete', 'tab' => 'general'],
        'tab outside the grammar' => ['operation' => 'page', 'tab' => '../general'],
        'missing tab' => ['operation' => 'page'],
    ] as $case => $command) {
        $run = worker($command);
        expect($run['exit'])->toBe(1, $case)
            ->and(json_decode($run['stderr'], true, 4, JSON_THROW_ON_ERROR)['phase'])->toBe('handoff', $case)
            ->and($run['calls'])->toBeNull($case);
    }
});

/**
 * @param array<string, mixed> $operation
 * @param array<string, string> $stored
 * @param array<string, mixed>|null $session
 * @param list<int> $realms
 * @return array{exit: ?int, stdout: string, stderr: string, answer: array<string, mixed>|null, calls: list<mixed>|null}
 */
function worker(array $operation, array $stored = [], ?array $session = null, array $realms = [8, 15]): array
{
    $session ??= [];
    $session += ['sess_user_id' => 7, 'sess_user_credential' => str_repeat('a', 64)];
    file_put_contents(test()->directory . '/scenario.json', json_encode(['autoload' => test()->root . '/include/vendor/autoload.php', 'session' => $session,
        'realms' => $realms, 'stored' => $stored, 'local' => [], 'collector' => 1], JSON_THROW_ON_ERROR));
    if (is_file(test()->directory . '/calls.json')) {
        unlink(test()->directory . '/calls.json');
    }
    $command = $operation + ['fields' => new \stdClass(), 'actor' => 7, 'credential' => str_repeat('a', 64), 'session_id' => SESSION_ID,
        'session_path' => test()->directory . '/sessions', 'page_path' => '/kadupul/settings.php', 'server' => ['HTTP_HOST' => 'example.test'],
        'cookies' => ['Cacti' => SESSION_ID], 'query' => []];
    $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', test()->directory . '/bin/legacy-settings.php'], test()->directory);
    $process->setInput(json_encode($command, JSON_THROW_ON_ERROR));
    $process->setTimeout(30);
    $process->run();
    $answer = json_decode($process->getOutput(), true, 16);

    return ['exit' => $process->getExitCode(), 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput(),
        'answer' => is_array($answer) && ($answer['status'] ?? null) === 'ok' ? $answer : null,
        'calls' => is_file(test()->directory . '/calls.json') ? json_decode((string) file_get_contents(test()->directory . '/calls.json'), true, 16, JSON_THROW_ON_ERROR) : null];
}
