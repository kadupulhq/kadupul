<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RemoteDiagnosticBoundary;

use Symfony\Component\Process\Process;

test('collector boundary never returns raw credentials', function (string $operation, bool $failure, bool $skip = false, bool $authorized = true): void {
    $script = <<<'SCRIPT'
require 'include/vendor/autoload.php';
$source = file_get_contents('remote_agent.php');
$start = strpos($source, 'function remote_inventory_diagnostics(');
$end = strpos($source, 'function debug(', $start);
eval(substr($source, $start, $end - $start));
function get_filter_request_var($name) { return 7; }
function remote_agent_host_belongs_to_authorized_poller($id) { return $id === 7 && $GLOBALS["authorized"]; }
function diagnostic_fixture() {
    \Kadupul\Inventory\Infrastructure\Legacy\DeviceDiagnosticScope::remember(['snmp_password' => 'before-rotation']);
    \Kadupul\Inventory\Infrastructure\Legacy\DeviceDiagnosticScope::remember(['snmp_password' => 'after-rotation']);
    $_SESSION['debug_log']['data_query'] = ['before-rotation after-rotation'];
    $GLOBALS['config']['debug_log'] = $_SESSION['debug_log'];
    if ($GLOBALS['failure']) { echo 'after-rotation'; throw new RuntimeException('before-rotation'); }
}
function ping_device() { diagnostic_fixture(); echo 'before-rotation after-rotation'; }
function run_data_query($id, $query) { if ($GLOBALS['skip']) { return true; } diagnostic_fixture(); echo json_encode(['result' => true, 'data_query' => $_SESSION['debug_log']['data_query']]); return true; }
$_SESSION['debug_log']['data_query'] = ['previous-secret'];
$config['debug_log']['data_query'] = ['previous-secret'];
http_response_code(200);
ob_start();
remote_inventory_diagnostics($operation);
$body = ob_get_clean();
echo json_encode(['status' => http_response_code(), 'body' => json_decode($body, true, 32, JSON_THROW_ON_ERROR), 'session_clean' => !isset($_SESSION['debug_log']), 'config_clean' => !isset($config['debug_log'])], JSON_THROW_ON_ERROR);
SCRIPT;
    $process = new Process([PHP_BINARY, '-r', '$operation=' . var_export($operation, true) . ';$failure=' . var_export($failure, true) . ';$skip=' . var_export($skip, true) . ';$authorized=' . var_export($authorized, true) . ';' . $script], dirname(__DIR__, 2));
    $process->mustRun();
    expect($process->getOutput())->not->toContain('previous-secret')
        ->and($process->getOutput())->not->toContain('before-rotation')
        ->and($process->getOutput())->not->toContain('after-rotation');
    $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
    expect($result['status'])->toBe(!$authorized ? 403 : ($failure ? 502 : 200))
        ->and($result['session_clean'])->toBeTrue()
        ->and($result['config_clean'])->toBeTrue();
    if ($failure || !$authorized) {
        expect($result['body'])->toBe(['error' => 'diagnostics_unavailable']);
    } else {
        expect($result['body']['diagnostics_sanitized'])->toBeTrue();
        if ($skip) {
            expect($result['body']['data_query'])->toBe([]);
        } else {
            expect($operation === 'ping' ? $result['body']['output'] : $result['body']['data_query'][0])->toBe('[redacted] [redacted]');
        }
    }
})->with('operations');

dataset('operations', function (): iterable {
    yield 'foreign collector query denied before diagnostics' => ['runquery', false, false, false];
    yield 'foreign collector ping denied before diagnostics' => ['ping', false, false, false];
    yield 'early-return query discards stale diagnostics' => ['runquery', false, true];
    foreach (['ping', 'runquery'] as $operation) {
        foreach ([false, true] as $failure) {
            yield [$operation, $failure];
        }
    }
});
