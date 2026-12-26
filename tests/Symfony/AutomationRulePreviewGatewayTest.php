<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AutomationRulePreviewGateway;

use Kadupul\Automation\Domain\RulePreviewFilters;
use Kadupul\Automation\Infrastructure\Legacy\LegacyAutomationRulePreview;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\LegacyConfiguration;

test('only a bound read result with an allowed page shape is accepted', function (): void {
    $runner = $this->createMock(BrowserWorkerRunner::class);
    $config = $this->createStub(LegacyConfiguration::class);
    $config->method('values')->willReturn(['url_path' => '/cacti/']);
    $page = ['columns' => ['Hostname'], 'rows' => [['router']], 'total' => 3, 'per_page' => 10, 'links' => [['device' => 8, 'graph' => 0]], 'choices' => ['host_id' => [4 => 'Router']]];
    $override = [];
    $runner->method('run')->willReturnCallback(static function ($name, $command, $actor, $timeout, $forward) use ($page, &$override): array {
        expect([$name, $command['page_path'], $actor, $timeout, $forward])->toBe(['legacy-graph-rule-preview.php', '/cacti/automation_graph_rules.php', 8, 60.0, false])
            ->and($command['panel'])->toBe('graphs');
        return $override + ['actor' => $actor, 'rule' => $command['rule'], 'panel' => $command['panel'], 'nonce' => $command['nonce'], 'page' => $page];
    });
    $gateway = new LegacyAutomationRulePreview($runner, $config);
    $read = static fn() => $gateway->read(8, 'graph', 3, 'graphs', RulePreviewFilters::from(['rows' => 10]));
    expect($read())->toBe($page);
    $override = ['page' => null];
    expect($read())->toBeNull();
    foreach ([['actor' => 9], ['rule' => 4], ['panel' => 'devices'], ['nonce' => 'old'], ['page' => ['rows' => [['wrong', 'width']]] + $page],
        ['page' => ['links' => [['device' => '8', 'graph' => 0]]] + $page], ['page' => ['per_page' => 5000] + $page], ['page' => ['choices' => ['host_id' => [4 => ['not a label']]]] + $page],
        ['page' => ['links' => null] + $page], ['page' => ['links' => []] + $page], ['page' => ['links' => ['a' => $page['links'][0]]] + $page], ['page' => ['links' => [['device' => 8, 'graph' => -1]]] + $page],
        ['page' => ['choices' => null] + $page], ['page' => ['choices' => ['user_id' => [4 => 'Router']]] + $page], ['page' => ['choices' => ['host_id' => 'Router']] + $page], ['page' => ['choices' => ['host_id' => ['x' => 'Router']]] + $page]] as $override) {
        expect(fn() => $read())->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toMatch('/could not be confirmed|Invalid preview/');
        }, message: 'An invalid worker response reached the preview.');
    }
});

test('a tree rule has its own worker and another family has none', function (): void {
    $asked = [];
    $runner = $this->createStub(BrowserWorkerRunner::class);
    $runner->method('run')->willReturnCallback(static function (string $script, array $command, int $actor) use (&$asked): array {
        $asked[] = [$script, $command['page_path'], $command['panel'], $command['options']['item'] ?? null];

        return ['actor' => $actor, 'page' => null] + $command;
    });
    $gateway = new LegacyAutomationRulePreview($runner, $this->createStub(LegacyConfiguration::class));
    expect($gateway->read(8, 'tree', 3, 'trees', RulePreviewFilters::from(['item' => '9'])))->toBeNull();
    expect(fn() => $gateway->read(8, 'device', 3, 'devices', RulePreviewFilters::from([])))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Unknown rule family.');
    }, message: 'A worker was started for a family that has none.');
    expect($asked)->toBe([['legacy-tree-rule-preview.php', '/automation_tree_rules.php', 'trees', 9]]);
});
