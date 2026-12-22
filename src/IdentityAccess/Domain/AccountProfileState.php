<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain;

final readonly class AccountProfileState
{
    public const int FULL_NAME_MAX_LENGTH = 100;
    public const int EMAIL_MAX_LENGTH = 128;

    /**
     * @param array<string, string> $tabs
     * @param list<array{
     *     key: string,
     *     title: string,
     *     fields: list<array{
     *         name: string,
     *         label: string,
     *         description: string,
     *         kind: string,
     *         value: string,
     *         default: string,
     *         user_set: bool,
     *         max_length: int,
     *         choices: array<string, string>,
     *         items: list<array{name: string, label: string, checked: bool, user_set: bool}>
     *     }>
     * }> $sections
     */
    public function __construct(
        public int $userId,
        public string $username,
        public string $fullName,
        public string $emailAddress,
        public string $currentTab,
        public array $tabs,
        public bool $canEditGraphSettings,
        public bool $canLogoutEverywhere,
        public bool $isLocalAccount,
        public array $sections,
        public ?string $pluginHtml,
        public ?string $pluginCsrfToken = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $tabs = [];
        if (is_array($payload['tabs'] ?? null)) {
            foreach ($payload['tabs'] as $tk => $tv) {
                if (is_scalar($tv)) {
                    $tabs[(string) $tk] = (string) $tv;
                }
            }
        }
        if ($tabs === []) {
            $tabs = ['general' => 'General'];
        }

        $sections = [];
        if (is_array($payload['sections'] ?? null)) {
            foreach ($payload['sections'] as $sec) {
                if (!is_array($sec) || !is_scalar($sec['key'] ?? null)) {
                    continue;
                }
                $fields = [];
                if (is_array($sec['fields'] ?? null)) {
                    foreach ($sec['fields'] as $f) {
                        if (!is_array($f) || !is_scalar($f['name'] ?? null)) {
                            continue;
                        }
                        $choices = [];
                        if (is_array($f['choices'] ?? null)) {
                            foreach ($f['choices'] as $ck => $cv) {
                                if (is_scalar($cv)) {
                                    $choices[(string) $ck] = (string) $cv;
                                }
                            }
                        }
                        $items = [];
                        if (is_array($f['items'] ?? null)) {
                            foreach ($f['items'] as $it) {
                                if (is_array($it) && is_scalar($it['name'] ?? null)) {
                                    $items[] = [
                                        'name' => (string) $it['name'],
                                        'label' => is_scalar($it['label'] ?? null) ? (string) $it['label'] : '',
                                        'checked' => (bool) ($it['checked'] ?? false),
                                        'user_set' => (bool) ($it['user_set'] ?? false),
                                    ];
                                }
                            }
                        }
                        $fields[] = [
                            'name' => (string) $f['name'],
                            'label' => is_scalar($f['label'] ?? null) ? (string) $f['label'] : '',
                            'description' => is_scalar($f['description'] ?? null) ? (string) $f['description'] : '',
                            'kind' => is_scalar($f['kind'] ?? null) ? (string) $f['kind'] : 'text',
                            'value' => is_scalar($f['value'] ?? null) ? (string) $f['value'] : '',
                            'default' => is_scalar($f['default'] ?? null) ? (string) $f['default'] : '',
                            'user_set' => (bool) ($f['user_set'] ?? false),
                            'max_length' => is_numeric($f['max_length'] ?? null) ? (int) $f['max_length'] : 255,
                            'choices' => $choices,
                            'items' => $items,
                        ];
                    }
                }
                if ($fields !== []) {
                    $sections[] = [
                        'key' => (string) $sec['key'],
                        'title' => is_scalar($sec['title'] ?? null) ? (string) $sec['title'] : '',
                        'fields' => $fields,
                    ];
                }
            }
        }

        $currentTab = is_scalar($payload['current_tab'] ?? null) ? (string) $payload['current_tab'] : 'general';
        if (!isset($tabs[$currentTab])) {
            $currentTab = 'general';
        }

        return new self(
            userId: is_numeric($payload['user_id'] ?? null) ? (int) $payload['user_id'] : 0,
            username: is_scalar($payload['username'] ?? null) ? (string) $payload['username'] : '',
            fullName: is_scalar($payload['full_name'] ?? null) ? (string) $payload['full_name'] : '',
            emailAddress: is_scalar($payload['email_address'] ?? null) ? (string) $payload['email_address'] : '',
            currentTab: $currentTab,
            tabs: $tabs,
            canEditGraphSettings: (bool) ($payload['can_edit_graph_settings'] ?? false),
            canLogoutEverywhere: (bool) ($payload['can_logout_everywhere'] ?? false),
            isLocalAccount: (bool) ($payload['is_local_account'] ?? false),
            sections: $sections,
            pluginHtml: is_string($payload['plugin_html'] ?? null) ? $payload['plugin_html'] : null,
            pluginCsrfToken: is_string($payload['plugin_csrf_token'] ?? null) && $payload['plugin_csrf_token'] !== '' ? $payload['plugin_csrf_token'] : null,
        );
    }
}
