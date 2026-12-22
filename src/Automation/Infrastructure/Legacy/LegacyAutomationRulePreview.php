<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Legacy;

use Kadupul\Automation\Application\Port\AutomationRulePreview;
use Kadupul\Automation\Domain\RulePreviewFilters;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(AutomationRulePreview::class)]
final readonly class LegacyAutomationRulePreview implements AutomationRulePreview
{
    public function __construct(private BrowserWorkerRunner $runner, private LegacyConfiguration $configuration) {}

    public function read(int $actor, string $family, int $rule, string $panel, RulePreviewFilters $filters): ?array
    {
        $script = match ($family) {
            'graph' => 'legacy-graph-rule-preview.php',
            'tree' => 'legacy-tree-rule-preview.php',
            default => throw new \InvalidArgumentException('Unknown rule family.'),
        };
        $nonce = bin2hex(random_bytes(16));
        $base = $this->configuration->values()['url_path'] ?? '/';
        $reply = $this->runner->run($script, [
            'page_path' => rtrim(is_string($base) ? $base : '/', '/') . '/automation_' . $family . '_rules.php',
            'rule' => $rule, 'panel' => $panel, 'options' => $filters->query(), 'nonce' => $nonce,
        ], $actor, 60.0, false);
        if (($reply['actor'] ?? null) !== $actor || ($reply['rule'] ?? null) !== $rule || ($reply['panel'] ?? null) !== $panel || ($reply['nonce'] ?? null) !== $nonce || !array_key_exists('page', $reply)) {
            throw new \RuntimeException('The preview could not be confirmed.');
        }
        $page = $reply['page'];
        if ($page === null) {
            return null;
        }
        if (!is_array($page) || !is_array($page['columns'] ?? null) || !array_is_list($page['columns']) || array_filter($page['columns'], 'is_string') !== $page['columns']
            || !is_int($page['per_page'] ?? null) || $page['per_page'] < 1 || $page['per_page'] > 5000 || $filters->rows !== -1 && $page['per_page'] !== $filters->rows
            || !is_int($page['total'] ?? null) || $page['total'] < 0 || !is_array($page['rows'] ?? null) || !array_is_list($page['rows']) || count($page['rows']) > $page['per_page']) {
            throw new \RuntimeException('Invalid preview data.');
        }
        $rows = [];
        foreach ($page['rows'] as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== count($page['columns']) || array_filter($row, 'is_string') !== $row) {
                throw new \RuntimeException('Invalid preview row.');
            }
            $rows[] = $row;
        }
        $links = [];
        if (!is_array($page['links'] ?? null) || !array_is_list($page['links']) || count($page['links']) !== count($rows)) {
            throw new \RuntimeException('Invalid preview links.');
        }
        foreach ($page['links'] as $ids) {
            if (!is_array($ids) || !is_int($ids['device'] ?? null) || !is_int($ids['graph'] ?? null) || $ids['device'] < 0 || $ids['graph'] < 0) {
                throw new \RuntimeException('Invalid preview link identifiers.');
            }
            $links[] = ['device' => $ids['device'], 'graph' => $ids['graph']];
        }
        $choices = [];
        if (!is_array($page['choices'] ?? null)) {
            throw new \RuntimeException('Invalid preview choices.');
        }
        foreach ($page['choices'] as $name => $options) {
            if (!in_array($name, ['host_id', 'host_template_id', 'template_id'], true) || !is_array($options)) {
                throw new \RuntimeException('Invalid preview choices.');
            }
            $choices[$name] = [];
            foreach ($options as $id => $label) {
                if (!is_int($id) || !is_string($label)) {
                    throw new \RuntimeException('Invalid preview choice.');
                }
                $choices[$name][$id] = $label;
            }
        }
        return ['columns' => $page['columns'], 'rows' => $rows, 'total' => $page['total'], 'per_page' => $page['per_page'], 'links' => $links, 'choices' => $choices];
    }
}
