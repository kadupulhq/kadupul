<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Settings;

/**
 * One settings tab as the worker read it after every config_settings hook.
 * Labels and notices arrive already translated by the legacy catalog, in the
 * signed-in user's language, exactly as settings.php printed them.
 */
final readonly class SettingsPage
{
    /** The tabs settings.php itself defines; any other tab came from a plugin. */
    public const array SYSTEM_TABS = ['general', 'path', 'snmp', 'poller', 'data', 'visual', 'authentication', 'boost', 'spikes', 'mail'];
    private const int TABS_MAX = 200;
    private const int FIELDS_MAX = 2000;

    /**
     * @param array<string, string> $tabs tab key => label, in menu order
     * @param list<SettingsField> $fields
     * @param array<string, string> $labels translated page chrome: title, save, test_email, test_email_results, local_paths
     */
    public function __construct(
        public array $tabs,
        public string $tab,
        public array $fields,
        public array $labels,
        public bool $localPaths,
    ) {
        if ($tabs === [] || count($tabs) > self::TABS_MAX || !isset($tabs[$tab]) || count($fields) > self::FIELDS_MAX) {
            throw new \InvalidArgumentException('Invalid settings page.');
        }
        foreach ($tabs as $key => $label) {
            if (!self::isTab($key)) {
                throw new \InvalidArgumentException('Invalid settings page.');
            }
        }
        foreach (['title', 'save', 'test_email', 'test_email_results', 'local_paths'] as $label) {
            if (!is_string($labels[$label] ?? null)) {
                throw new \InvalidArgumentException('Invalid settings page.');
            }
        }
    }

    public static function isTab(mixed $tab): bool
    {
        return is_string($tab) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $tab) === 1;
    }

    public static function fromArray(mixed $page): self
    {
        if (!is_array($page) || array_keys($page) !== ['tabs', 'tab', 'fields', 'labels', 'local_paths']
            || !is_array($page['tabs']) || !is_string($page['tab']) || !is_array($page['fields']) || !array_is_list($page['fields'])
            || !is_array($page['labels']) || !is_bool($page['local_paths'])) {
            throw new \InvalidArgumentException('Invalid settings page.');
        }
        $tabs = [];
        foreach ($page['tabs'] as $key => $label) {
            // PHP turns numeric tab keys into integers; a tab name is text either way.
            $tabs[(string) $key] = is_string($label) ? $label : throw new \InvalidArgumentException('Invalid settings page.');
        }
        $labels = [];
        foreach ($page['labels'] as $key => $label) {
            if (is_string($key) && is_string($label)) {
                $labels[$key] = $label;
            }
        }

        return new self($tabs, $page['tab'], array_map(SettingsField::fromArray(...), $page['fields']), $labels, $page['local_paths']);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'tabs' => $this->tabs, 'tab' => $this->tab,
            'fields' => array_map(static fn(SettingsField $field): array => $field->toArray(), $this->fields),
            'labels' => $this->labels, 'local_paths' => $this->localPaths,
        ];
    }

    public function isPluginTab(string $tab): bool
    {
        return !in_array($tab, self::SYSTEM_TABS, true);
    }

    /** The fields of this tab the browser submits, by request name. */
    public function hasField(string $name): bool
    {
        return array_any($this->fields, static fn(SettingsField $field): bool => $field->name === $name
            || array_any($field->items, static fn(array $item): bool => $item['name'] === $name));
    }
}
