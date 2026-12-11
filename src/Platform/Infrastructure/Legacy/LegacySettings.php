<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Application\Port\SettingsCatalog;
use Kadupul\Platform\Application\Port\SettingsEditor;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Domain\Settings\SettingsPage;
use Kadupul\Platform\Domain\Settings\SettingsSaveResult;
use Kadupul\Platform\Domain\Settings\SettingsTestEmail;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Settings through bin/legacy-settings.php: the declarations live in
 * include/global_settings.php and plugin config_settings hooks, and saving
 * must run the global_settings_update hooks, so the worker owns the one write
 * path and this side only checks the shape of what comes back.
 */
#[AsAlias(SettingsCatalog::class)]
#[AsAlias(SettingsEditor::class)]
final readonly class LegacySettings implements SettingsCatalog, SettingsEditor
{
    private const string WORKER = 'legacy-settings.php';

    public function __construct(
        private BrowserWorkerRunner $runner,
        private InstallationConfiguration $configuration,
    ) {}

    #[\Override]
    public function page(int $actorId, ?string $tab): SettingsPage
    {
        $answer = $this->runner->run(self::WORKER, $this->entry('page', $tab, []), $actorId);
        try {
            return SettingsPage::fromArray($answer['page'] ?? null);
        } catch (\InvalidArgumentException $error) {
            throw new \RuntimeException('The settings worker returned an invalid page.', 0, $error);
        }
    }

    #[\Override]
    public function save(int $actorId, string $tab, array $fields): SettingsSaveResult
    {
        // An empty map must still travel as a JSON object of field names.
        $answer = $this->runner->run(self::WORKER, $this->entry('save', $tab, $fields), $actorId, 120, true, BrowserWorkerMode::Mutation);
        try {
            $result = SettingsSaveResult::fromArray($answer['result'] ?? null);

            return $result->status === 'not_found' ? $result : $result->withPage(SettingsPage::fromArray($answer['page'] ?? null));
        } catch (\InvalidArgumentException $error) {
            throw new \RuntimeException('The settings worker returned an invalid result.', 0, $error);
        }
    }

    #[\Override]
    public function sendTestEmail(int $actorId): SettingsTestEmail
    {
        $answer = $this->runner->run(self::WORKER, $this->entry('test_mail', null, []), $actorId, 120, true, BrowserWorkerMode::Mutation);
        $lines = $answer['lines'] ?? null;
        if (!is_array($lines) || !array_is_list($lines) || count($lines) > 500 || array_any($lines, static fn(mixed $line): bool => !is_string($line))) {
            throw new \RuntimeException('The settings worker returned an invalid report.');
        }
        try {
            /** @var list<string> $lines */
            return new SettingsTestEmail($lines, SettingsPage::fromArray($answer['page'] ?? null));
        } catch (\InvalidArgumentException $error) {
            throw new \RuntimeException('The settings worker returned an invalid page.', 0, $error);
        }
    }

    /**
     * @param array<string, string|list<string>> $fields
     * @return array<string, mixed>
     */
    private function entry(string $operation, ?string $tab, array $fields): array
    {
        return [
            'page_path' => $this->configuration->urlPath() . '/settings.php',
            'operation' => $operation,
            'tab' => $tab,
            'fields' => $fields === [] ? new \stdClass() : $fields,
        ];
    }
}
