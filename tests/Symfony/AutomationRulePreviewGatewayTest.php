<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Automation\Domain\RulePreviewFilters;
use Kadupul\Automation\Infrastructure\Legacy\LegacyAutomationRulePreview;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;

final class AutomationRulePreviewGatewayTest extends TestCase
{
    public function testOnlyABoundReadResultWithAnAllowedPageShapeIsAccepted(): void
    {
        $runner = $this->createMock(BrowserWorkerRunner::class);
        $config = $this->createStub(LegacyConfiguration::class);
        $config->method('values')->willReturn(['url_path' => '/cacti/']);
        $page = ['columns' => ['Hostname'], 'rows' => [['router']], 'total' => 3, 'per_page' => 10, 'links' => [['device' => 8, 'graph' => 0]], 'choices' => ['host_id' => [4 => 'Router']]];
        $override = [];
        $runner->method('run')->willReturnCallback(static function ($name, $command, $actor, $timeout, $forward) use ($page, &$override): array {
            self::assertSame(['legacy-graph-rule-preview.php', '/cacti/automation_graph_rules.php', 8, 60.0, false], [$name, $command['page_path'], $actor, $timeout, $forward]);
            self::assertSame('graphs', $command['panel']);
            return $override + ['actor' => $actor, 'rule' => $command['rule'], 'panel' => $command['panel'], 'nonce' => $command['nonce'], 'page' => $page];
        });
        $gateway = new LegacyAutomationRulePreview($runner, $config);
        $read = static fn() => $gateway->read(8, 'graph', 3, 'graphs', RulePreviewFilters::from(['rows' => 10]));
        self::assertSame($page, $read());
        $override = ['page' => null];
        self::assertNull($read());
        foreach ([['actor' => 9], ['rule' => 4], ['panel' => 'devices'], ['nonce' => 'old'], ['page' => ['rows' => [['wrong', 'width']]] + $page],
            ['page' => ['links' => [['device' => '8', 'graph' => 0]]] + $page], ['page' => ['per_page' => 5000] + $page], ['page' => ['choices' => ['host_id' => [4 => ['not a label']]]] + $page]] as $override) {
            try {
                $read();
                self::fail('An invalid worker response reached the preview.');
            } catch (\RuntimeException $error) {
                self::assertMatchesRegularExpression('/could not be confirmed|Invalid preview/', $error->getMessage());
            }
        }
    }
}
