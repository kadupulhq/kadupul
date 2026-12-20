<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$page = 'automation_' . $family . '_rules.php';
$consoleHandoff = [
    'page' => $page,
    'path' => 'page_path',
    'suffix' => '/' . $page,
    'keys' => ['rule', 'panel', 'options', 'nonce'],
    'valid' => static fn(array $command): bool => is_int($command['rule'] ?? null) && $command['rule'] > 0
        && in_array($command['panel'] ?? null, $family === 'graph' ? ['devices', 'graphs'] : ['objects', 'trees'], true)
        && is_array($command['options'] ?? null) && is_string($command['nonce'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $command['nonce']) === 1,
    'realm' => 23,
    'run' => static function (array $command) use ($family): array {
        require_once __DIR__ . '/../lib/data_query.php';
        require_once __DIR__ . '/../lib/api_automation.php';
        require_once __DIR__ . '/../lib/automation_rule_preview.php';
        $options = \Kadupul\Automation\Domain\RulePreviewFilters::from($command['options']);
        $page = automation_rule_preview($family, $command['rule'], $command['panel'], $options);
        return ['rule' => $command['rule'], 'panel' => $command['panel'], 'nonce' => $command['nonce'], 'page' => $page];
    },
    'json' => JSON_INVALID_UTF8_SUBSTITUTE,
    'realm_denial' => true,
];
require __DIR__ . '/legacy-console-handoff.php';
