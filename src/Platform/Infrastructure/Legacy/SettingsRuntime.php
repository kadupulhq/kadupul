<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Domain\Settings\SettingsChange;
use Kadupul\Platform\Domain\Settings\SettingsField;
use Kadupul\Platform\Domain\Settings\SettingsPage;
use Kadupul\Platform\Domain\Settings\SettingsPaths;
use Kadupul\Platform\Domain\Settings\SettingsSubmission;

/**
 * settings.php's page and save rules, run inside the settings worker after
 * include/global_settings.php and every config_settings hook have built
 * $settings and $tabs.
 */
final readonly class SettingsRuntime
{
    private const array SIMPLE_DEFAULTS = ['textbox', 'filepath', 'dirpath', 'font', 'textbox_password', 'checkbox'];
    private const array LOG_ROTATION = ['logrotate_enabled', 'logrotate_frequency', 'logrotate_retain'];
    private const array BOOST_LOCKED = ['boost_rrd_update_enable', 'boost_redirect'];
    /** settings.php's raise_message() texts, by message ID. */
    public const array MESSAGES = [
        1 => 'Save Successful.',
        SettingsChange::INPUT => 'Save Failed due to field input errors (Check red fields).',
        SettingsChange::PASSWORDS => 'Passwords do not match, please retype.',
        SettingsChange::DIRECTORY => 'The directory highlighted does not exist.  Please enter a valid directory.',
        SettingsChange::LOG_EXTENSION => 'The Kadupul log file must have the extension \'.log\'',
        35 => 'Some settings not saved. Check messages below.  Check red fields for errors.',
        SettingsChange::FILE => 'The file highlighted does not exist.  Please enter a valid file name.',
        42 => 'Save Successful. Settings replicated to Remote Data Collectors.',
    ];

    public function __construct(
        private SettingsBackend $backend,
        private int $collectorId,
        private bool $logRotationDisabled = false,
    ) {}

    /**
     * @param array<string, mixed> $settings the global $settings
     * @param array<string, mixed> $tabs the global $tabs
     * @param \Closure(): array<string, string> $spikeTemplates the Spikes tab's template choices, as settings.php cached them
     */
    public function page(array $settings, array $tabs, string $tab, \Closure $spikeTemplates): SettingsPage
    {
        $labels = [];
        foreach ($tabs as $key => $label) {
            $labels[$key] = self::plain($label);
        }
        $fields = $this->fields($settings, $tab, $spikeTemplates);

        $phrases = $this->backend->phrases($labels[$tab] ?? $tab);
        $chrome = [];
        foreach (['title', 'save', 'test_email', 'test_email_results', 'local_paths'] as $key) {
            $chrome[$key] = $phrases[$key] ?? throw new \RuntimeException('Missing settings phrase.');
        }

        return new SettingsPage($labels, $tab, $fields, $chrome, $this->collectorId > 1 && $tab === 'path');
    }

    /**
     * The tab settings.php opens: the requested one, else the one this session
     * last opened, else the first; a tab that no longer exists falls back to the first.
     *
     * @param array<string, mixed> $tabs
     */
    public static function chooseTab(array $tabs, ?string $requested, mixed $remembered): string
    {
        $keys = array_map('strval', array_keys($tabs));
        if ($keys === []) {
            throw new \RuntimeException('No settings tabs are defined.');
        }
        $tab = $requested ?? (is_string($remembered) ? $remembered : $keys[0]);

        return in_array($tab, $keys, true) ? $tab : $keys[0];
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, string|list<string>> $posted
     * @return array{status: string, messages: list<array{level: string, text: string}>, invalid: list<string>, followup: bool}
     */
    public function save(array $settings, string $tab, array $posted, SettingsPaths $paths, \Closure $spikeTemplates): array
    {
        $fields = $this->fields($settings, $tab, $spikeTemplates);
        $fontMethod = $posted['font_method'] ?? $this->backend->stored('font_method', false) ?? '';
        $submission = new SettingsSubmission(
            $paths,
            fn(string $name): bool => $this->collectorId > 1 && $tab === 'path' && self::isPathSetting($name),
            $this->backend->usableRegex(...),
        );
        $change = $submission->evaluate($fields, $posted, is_string($fontMethod) ? $fontMethod : '');
        if (!$change->valid()) {
            $messages = [['level' => 'error', 'text' => $this->message(35)]];
            foreach ($change->errors as $code) {
                $messages[] = ['level' => 'error', 'text' => $code === SettingsChange::INTERVAL
                    ? $this->backend->phrases($tab)['interval'] ?? throw new \RuntimeException('Missing settings phrase.')
                    : $this->message((int) $code)];
            }
            return ['status' => 'invalid', 'messages' => $messages, 'invalid' => $change->invalid, 'followup' => false];
        }

        $this->backend->save($change);
        $followup = false;
        try {
            $this->backend->afterSave();
        } catch (\Throwable) {
            // The rows are committed; the page says so instead of reporting the save as uncertain.
            $followup = true;
        }
        $messages = [];
        if ($this->collectorId > 1 && $tab === 'path') {
            $messages[] = ['level' => 'info', 'text' => $this->backend->translate('Path variables on this page were only saved locally.')];
        }
        $replicated = $this->collectorId === 1 ? $change->replicated() : [];
        $outcomes = $replicated === [] ? [] : $this->backend->replicate($replicated);
        foreach ($outcomes as $collector => $outcome) {
            if ($outcome === 'skipped') {
                $messages[] = ['level' => 'warning', 'text' => $this->backend->translate('Settings save to Data Collector %d skipped due to heartbeat.', $collector)];
            } elseif ($outcome !== 'replicated') {
                $messages[] = ['level' => 'error', 'text' => $this->backend->translate('Settings save to Data Collector %d Failed.', $collector)];
            }
        }
        $messages[] = ['level' => 'info', 'text' => $this->message($outcomes === [] ? 1 : 42)];
        $this->backend->forgetCachedSettings();

        return ['status' => 'saved', 'messages' => $messages, 'invalid' => [], 'followup' => $followup];
    }

    /**
     * email_test()'s HTML report as plain lines, so the page can show it
     * escaped instead of inserting markup.
     *
     * @return list<string>
     */
    public static function textLines(string $html): array
    {
        $text = preg_replace('#<br\s*/?>|</(?:p|div|tr|table|center|h[1-6])>#i', "\n", $html) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = [];
        $split = preg_split('/\R/u', $text);
        foreach ($split === false ? [] : $split as $line) {
            $line = trim($line);
            if ($line !== '' && count($lines) < 500) {
                $lines[] = mb_substr($line, 0, 2000, 'UTF-8');
            }
        }

        return $lines;
    }

    /** is_remote_path_setting() without the collector check, which the caller makes. */
    public static function isPathSetting(string $name): bool
    {
        return str_contains($name, 'path_') || str_contains($name, '_path');
    }

    /**
     * @param array<string, mixed> $settings
     * @return list<SettingsField>
     */
    private function fields(array $settings, string $tab, \Closure $spikeTemplates): array
    {
        $declarations = $settings[$tab] ?? [];
        if (!is_array($declarations)) {
            throw new \RuntimeException('Invalid settings declaration.');
        }
        if ($tab === 'path' && $this->logRotationDisabled) {
            // A package maintainer that rotates logs itself removes these rows.
            $declarations = array_diff_key($declarations, array_flip(self::LOG_ROTATION));
        }
        $collectors = null;
        $fields = [];
        foreach ($declarations as $name => $declaration) {
            $name = (string) $name;
            if (!is_array($declaration) || !is_string($declaration['method'] ?? null) || !SettingsField::isName($name)) {
                // draw_edit_form() would fail on these too; skip rather than break the tab.
                continue;
            }
            if ($tab === 'path' && $name === 'path_rrdtool' && $this->collectorId > 1) {
                // RRDtool is not required on remote data collectors.
                $declaration['method'] = 'other';
            }
            if ($tab === 'spikes' && $name === 'spikekill_templates') {
                $declaration['array'] = $spikeTemplates();
            }
            $locked = false;
            if ($tab === 'boost' && in_array($name, self::BOOST_LOCKED, true)) {
                // More than one collector needs Boost. settings.php wrote both on
                // whenever the tab was viewed; here an enabled box cannot be
                // cleared, and nothing is written unless the admin saves.
                $collectors ??= $this->backend->collectors();
                $locked = $collectors > 1 && $this->backend->stored($name, false) === 'on';
            }
            $fields[] = $this->field($name, $declaration, $tab, $locked);
        }

        return $fields;
    }

    /** @param array<mixed> $declaration */
    private function field(string $name, array $declaration, string $tab, bool $locked): SettingsField
    {
        $method = self::scalar($declaration['method']);
        $local = $this->collectorId > 1 && $tab === 'path' && self::isPathSetting($name);
        $default = self::scalar($declaration['default'] ?? '');
        $secret = $method === 'textbox_password' || $method === 'textbox' && preg_match('/(?:\A|_)secret\z/D', $name) === 1;
        $stored = $method === 'spacer' || $method === 'checkbox_group' ? null : $this->backend->stored($name, $local);
        $items = [];
        if ($method === 'checkbox_group' && is_array($declaration['items'] ?? null)) {
            foreach ($declaration['items'] as $item => $member) {
                if (is_array($member) && SettingsField::isName((string) $item)) {
                    $memberStored = $this->backend->stored((string) $item, $local);
                    $items[] = ['name' => (string) $item, 'label' => self::plain($member['friendly_name'] ?? ''),
                        'value' => $locked ? 'on' : self::effective($memberStored, self::scalar($member['default'] ?? ''), true)];
                }
            }
        }
        $value = match (true) {
            $secret || $method === 'spacer' || $method === 'checkbox_group' => null,
            $locked => 'on',
            $method === 'drop_multi' => $this->multiple($declaration, $stored),
            default => self::effective($stored, $default, in_array($method, self::SIMPLE_DEFAULTS, true)),
        };
        $filter = is_int($declaration['filter'] ?? null) ? $declaration['filter'] : null;
        $filterOptions = [];
        foreach (is_array($declaration['options'] ?? null) ? $declaration['options'] : [] as $key => $option) {
            if (is_string($key)) {
                $filterOptions[$key] = $option;
            }
        }

        return new SettingsField(
            $name,
            $method,
            self::plain($declaration['friendly_name'] ?? ''),
            self::plain($declaration['description'] ?? ''),
            $value,
            $secret ? '' : ($stored ?? ''),
            $this->options($method, $declaration),
            $items,
            is_numeric($declaration['max_length'] ?? null) ? (int) $declaration['max_length'] : null,
            $secret,
            $filter,
            $filterOptions,
            ($declaration['file_type'] ?? null) === 'binary',
            $locked,
            is_numeric($declaration['textarea_rows'] ?? null) ? max(1, min(100, (int) $declaration['textarea_rows'])) : 5,
            is_numeric($declaration['textarea_cols'] ?? null) ? max(1, min(500, (int) $declaration['textarea_cols'])) : 50,
            (bool) ($declaration['regex'] ?? false),
        );
    }

    /**
     * The value draw_edit_control() shows: text boxes and checkboxes use the
     * default only for a setting never saved; drop-downs and text areas use it
     * whenever the stored value is empty.
     */
    private static function effective(?string $stored, string $default, bool $simple): string
    {
        if ($simple) {
            return $stored === null ? $default : $stored;
        }

        return $stored === null || $stored === '' ? $default : $stored;
    }

    /**
     * @param array<mixed> $declaration
     * @return list<string>
     */
    private function multiple(array $declaration, ?string $stored): array
    {
        if (is_string($declaration['sql'] ?? null)) {
            return array_map(static fn(array $row): string => self::scalar($row['id'] ?? ''), $this->backend->rows($declaration['sql']));
        }
        $value = $stored ?? self::scalar($declaration['value'] ?? '');

        return $value === '' ? [] : explode(',', $value);
    }

    /**
     * @param array<mixed> $declaration
     * @return list<array{value: string, label: string}>|null
     */
    private function options(string $method, array $declaration): ?array
    {
        $options = [];
        if (in_array($method, ['drop_array', 'drop_sql', 'drop_files', 'drop_language', 'drop_callback'], true) && isset($declaration['none_value'])) {
            $options[] = ['value' => '0', 'label' => self::plain($declaration['none_value'])];
        }
        switch ($method) {
            case 'drop_array':
            case 'drop_multi':
                foreach (is_array($declaration['array'] ?? null) ? $declaration['array'] : [] as $key => $label) {
                    $options[] = ['value' => (string) $key, 'label' => self::plain($label)];
                }
                break;
            case 'drop_sql':
                foreach (is_string($declaration['sql'] ?? null) ? $this->backend->rows($declaration['sql']) : [] as $row) {
                    $options[] = ['value' => self::scalar($row['id'] ?? ''), 'label' => self::plain($row['name'] ?? '')];
                }
                break;
            case 'drop_language':
                foreach ($this->backend->languages() as $key => $label) {
                    $options[] = ['value' => $key, 'label' => $this->backend->translate($label)];
                }
                break;
            case 'drop_files':
                $options = [...$options, ...self::files($declaration)];
                break;
            case 'drop_callback':
                // Legacy offered these through an autocomplete over the same query.
                foreach (is_string($declaration['sql'] ?? null) ? $this->backend->rows($declaration['sql']) : [] as $row) {
                    $options[] = ['value' => self::scalar($row['id'] ?? ''), 'label' => self::plain($row['name'] ?? '')];
                }
                break;
            case 'drop_color':
                $options[] = ['value' => '0', 'label' => $this->backend->translate('None')];
                foreach ($this->backend->colors() as $id => $hex) {
                    $options[] = ['value' => (string) $id, 'label' => $hex];
                }
                break;
            case 'drop_tree':
                $options[] = ['value' => '0', 'label' => '[root]'];
                foreach ($this->backend->treeBranches(is_numeric($declaration['tree_id'] ?? null) ? (int) $declaration['tree_id'] : 0) as $id => $title) {
                    $options[] = ['value' => (string) $id, 'label' => self::plain($title)];
                }
                break;
            case 'radio':
                foreach (is_array($declaration['items'] ?? null) ? $declaration['items'] : [] as $radio) {
                    if (is_array($radio)) {
                        $options[] = ['value' => self::scalar($radio['radio_value'] ?? ''), 'label' => self::plain($radio['radio_caption'] ?? '')];
                    }
                }
                break;
            default:
                return null;
        }

        return $options;
    }

    /**
     * The readable files draw_edit_control() lists for drop_files.
     *
     * @param array<mixed> $declaration
     * @return list<array{value: string, label: string}>
     */
    private static function files(array $declaration): array
    {
        $directory = $declaration['directory'] ?? null;
        $exclusions = is_array($declaration['exclusions'] ?? null) ? $declaration['exclusions'] : [];
        if (!is_string($directory) || !is_dir($directory) || !is_readable($directory)) {
            return [];
        }
        $options = [];
        $files = scandir($directory);
        foreach ($files === false ? [] : $files as $file) {
            if ($file !== '.' && $file !== '..' && is_readable($directory . '/' . $file) && !in_array($file, $exclusions, true)) {
                $options[] = ['value' => basename($file), 'label' => basename($file)];
            }
        }

        return $options;
    }

    private function message(int $code): string
    {
        return $this->backend->translate(self::MESSAGES[$code] ?? self::MESSAGES[SettingsChange::INPUT]);
    }

    /** Declaration text as plain text: tags removed and entities decoded, so Twig escapes it once. */
    private static function plain(mixed $text): string
    {
        $text = self::scalar($text);
        $text = preg_replace('#<br\s*/?>#i', "\n", $text) ?? '';

        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
