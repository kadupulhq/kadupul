<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Settings;

/**
 * Applies settings.php's save rules to one submitted tab.
 *
 * The rules follow the legacy save loop field by field, with three deliberate
 * differences: a save with any error writes nothing (legacy kept the valid
 * fields of a failed save); a drop-down value must be one of its choices or
 * the stored value; and a secret left blank keeps the stored value.
 */
final readonly class SettingsSubmission
{
    public const int VALUE_MAX = 4096;
    /** Log files Boost and the poller write to; legacy required the .log extension for them. */
    private const array LOG_FILES = ['path_cactilog', 'path_stderrlog', 'path_boost_log'];
    private const array FILTERED = ['textbox', 'font', 'drop_sql'];

    /**
     * @param \Closure(string): bool $local whether a Paths value stays on this collector (is_remote_path_setting())
     * @param \Closure(string): bool $usableRegex whether an expression can be applied as written, with its own delimiters (is_usable_regex($value, ''))
     */
    public function __construct(
        private SettingsPaths $paths,
        private \Closure $local,
        private \Closure $usableRegex,
    ) {}

    /**
     * @param list<SettingsField> $fields the tab's declarations, read on the server
     * @param array<string, string|list<string>> $posted the submitted request values
     * @param string $fontMethod the submitted font_method, or the stored one when the tab has none
     */
    public function evaluate(array $fields, array $posted, string $fontMethod): SettingsChange
    {
        $writes = [];
        $errors = [];
        $invalid = [];
        $clearAuthCache = false;
        $templateUser = null;
        $refuse = static function (int|string $code, string $name) use (&$errors, &$invalid): void {
            $errors[] = $code;
            $invalid[] = $name;
        };
        $write = function (string $name, string $value, bool $path = false) use (&$writes, $refuse): void {
            if (mb_strlen($value, 'UTF-8') > self::VALUE_MAX) {
                $refuse(SettingsChange::INPUT, $name);
                return;
            }
            $writes[] = ['name' => $name, 'value' => $value, 'local' => $path && ($this->local)($name)];
        };

        foreach ($fields as $field) {
            $name = $field->name;
            $submitted = array_key_exists($name, $posted);
            $value = self::text($posted[$name] ?? '');
            switch (true) {
                case $field->kind() === 'section' || $field->kind() === 'fixed' || $field->kind() === 'hidden':
                    // Nothing to save: spacers carry no value, and rows the page
                    // only displays keep what is stored.
                    break;
                case $field->regex && $value !== '' && !($this->usableRegex)($value):
                    // A field flagged 'regex' is applied as written, whatever its control; one that cannot be used is not saved.
                    $refuse(SettingsChange::INPUT, $name);
                    break;
                case $field->method === 'checkbox' && $field->locked:
                    // A locked box is already on and stays as stored.
                    break;
                case $field->method === 'checkbox':
                    $write($name, $submitted ? 'on' : '');
                    break;
                case $field->method === 'checkbox_group':
                    foreach ($field->items as $item) {
                        $write($item['name'], array_key_exists($item['name'], $posted) ? 'on' : '');
                    }
                    break;
                case $field->method === 'dirpath':
                    if ($value !== '' && (!self::plainPath($value) || !$this->paths->isDirectory($value))) {
                        $refuse(SettingsChange::DIRECTORY, $name);
                    } else {
                        $write($name, $value, true);
                    }
                    break;
                case $field->method === 'filepath':
                    if ($value !== '' && !self::plainPath($value)) {
                        $refuse(SettingsChange::FILE, $name);
                    } elseif ($field->binary && $value !== '' && !$this->paths->exists($value)) {
                        $refuse(SettingsChange::FILE, $name);
                    } elseif (in_array($name, self::LOG_FILES, true) && ($name !== 'path_boost_log' || $value !== '')
                        && pathinfo($value, PATHINFO_EXTENSION) !== 'log') {
                        // A blank Boost log turns its debug log off; the other two always name a .log file.
                        $refuse(SettingsChange::LOG_EXTENSION, $name);
                    } elseif ($name !== 'path_cactilog' && $name !== 'path_stderrlog' && $value !== '' && !self::validPathname($value)) {
                        $refuse(SettingsChange::FILE, $name);
                    } else {
                        $write($name, $value, true);
                    }
                    break;
                case $field->secret:
                    // Blank keeps the stored secret. The confirmation only exists for password fields.
                    if ($field->method === 'textbox_password' && $value !== self::text($posted[$name . '_confirm'] ?? '')) {
                        $refuse(SettingsChange::PASSWORDS, $name);
                    } elseif ($value !== '') {
                        $write($name, $value);
                    } elseif ($field->method !== 'textbox_password' && self::text($posted[$name . '_clear'] ?? '') === 'on') {
                        // settings.php saved a blanked text secret as empty; a typed value wins over the clear box.
                        // It skipped a blank textbox_password, so password fields have no clear box.
                        $write($name, '');
                    }
                    break;
                case $field->method === 'drop_multi':
                    $chosen = $submitted ? (is_array($posted[$name]) ? $posted[$name] : [$posted[$name]]) : [];
                    $allowed = array_merge(array_column($field->options ?? [], 'value'), is_array($field->value) ? $field->value : []);
                    if (array_any($chosen, static fn(string $choice): bool => !in_array($choice, $allowed, true))) {
                        $refuse(SettingsChange::INPUT, $name);
                    } else {
                        $write($name, implode(',', $chosen));
                    }
                    break;
                case !$submitted:
                    break;
                default:
                    if (is_array($posted[$name])) {
                        $refuse(SettingsChange::INPUT, $name);
                        break;
                    }
                    if ($field->method === 'textbox' && $field->maxLength !== null && $field->maxLength > 0 && mb_strlen($value, 'UTF-8') > $field->maxLength
                        || !$this->passesFilter($field, $value, $fontMethod) || !self::isChoice($field, $value)) {
                        $refuse(SettingsChange::INPUT, $name);
                        break;
                    }
                    $write($name, $value);
                    if ($name === 'auth_method' && $value === '2') {
                        // Web Basic authentication cannot use cached logins.
                        $clearAuthCache = true;
                    }
                    if ($name === 'user_template') {
                        $templateUser = preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) === 1 ? (int) $value : null;
                    }
            }
        }

        $cron = $posted['cron_interval'] ?? null;
        $poller = $posted['poller_interval'] ?? null;
        if (is_string($cron) && is_string($poller) && is_numeric($cron) && is_numeric($poller) && (int) $cron < (int) $poller) {
            $refuse(SettingsChange::INTERVAL, 'cron_interval');
        }
        if (array_key_exists('log_verbosity', $posted)) {
            // Legacy cleared the selective debug lists whenever the verbosity was saved without them.
            foreach (['selective_debug', 'selective_plugin_debug'] as $list) {
                if (!array_key_exists($list, $posted) && !array_any($writes, static fn(array $row): bool => $row['name'] === $list)) {
                    $write($list, '');
                }
            }
        }

        return new SettingsChange(
            $errors === [] ? $writes : [],
            array_values(array_unique($errors, SORT_REGULAR)),
            array_values(array_unique($invalid)),
            $errors === [] && $clearAuthCache,
            $errors === [] ? $templateUser : null,
        );
    }

    /** is_valid_pathname(), which settings.php applied to every other file path. */
    public static function validPathname(string $path): bool
    {
        return preg_match('/^([a-zA-Z0-9\_\.\-\\\:\/]+)$/', trim($path)) === 1;
    }

    /**
     * A filesystem path the save may look at: no stream wrapper such as
     * phar:// or http://, and no NUL byte, so a probe never opens anything.
     */
    private static function plainPath(string $path): bool
    {
        return !str_contains($path, "\0") && preg_match('#\A[A-Za-z][A-Za-z0-9+.-]*://#', $path) !== 1;
    }

    private function passesFilter(SettingsField $field, string $value, string $fontMethod): bool
    {
        if ($field->filter === null || !in_array($field->method, self::FILTERED, true)) {
            return true;
        }
        // Theme mode hides the font rows but still posts their stored values, so a
        // font removed from this server since it was saved must not block the save.
        if ($field->method === 'font' && $fontMethod === '1' && $value === $field->stored) {
            return true;
        }
        $result = $field->filterOptions === [] ? filter_var($value, $field->filter) : filter_var($value, $field->filter, $field->filterOptions);

        return $result !== false;
    }

    private static function isChoice(SettingsField $field, string $value): bool
    {
        if (!in_array($field->method, SettingsField::CHOICES, true) || $field->options === null) {
            return true;
        }
        // A stored value whose choice has since gone (a removed theme or
        // template) must not block saving the rest of the tab unchanged.
        return $value === $field->stored || in_array($value, array_column($field->options, 'value'), true);
    }

    /** @param string|list<string> $value */
    private static function text(string|array $value): string
    {
        return is_string($value) ? $value : '';
    }
}
