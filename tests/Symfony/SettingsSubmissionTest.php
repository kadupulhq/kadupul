<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Domain\Settings\SettingsChange;
use Kadupul\Platform\Domain\Settings\SettingsField;
use Kadupul\Platform\Domain\Settings\SettingsPaths;
use Kadupul\Platform\Domain\Settings\SettingsSubmission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SettingsSubmissionTest extends TestCase
{
    /** @var list<string> */
    private array $probes = [];
    /** @var list<string> the expressions the save asked about */
    private array $expressions = [];

    public function testAnUntouchedTabRewritesOnlyWhatTheBrowserSends(): void
    {
        $fields = [
            new SettingsField('header', 'spacer', 'Header', '', null, ''),
            new SettingsField('site', 'textbox', 'Site', '', 'NOC', 'NOC'),
            new SettingsField('enabled', 'checkbox', 'Enabled', '', 'on', 'on'),
            new SettingsField('smtp_password', 'textbox_password', 'Password', '', null, '', secret: true),
            new SettingsField('oauth_client_secret', 'textbox', 'Secret', '', null, '', secret: true),
            new SettingsField('system_flag', 'hidden', 'Flag', '', 'x', 'x'),
            new SettingsField('custom', 'custom', 'Custom', '', 'x', 'x'),
        ];
        $change = $this->submit($fields, ['site' => 'NOC', 'enabled' => 'on', 'smtp_password' => '', 'smtp_password_confirm' => '', 'oauth_client_secret' => '']);

        self::assertTrue($change->valid());
        // Blank secrets, display-only rows and hidden rows keep what is stored.
        self::assertSame([['name' => 'site', 'value' => 'NOC', 'local' => false], ['name' => 'enabled', 'value' => 'on', 'local' => false]], $change->writes);
        // A field the browser did not send is left alone, except checkboxes, which a browser omits when cleared.
        self::assertSame([['name' => 'enabled', 'value' => '', 'local' => false]], $this->submit($fields, [])->writes);
    }

    public function testSecretsAreWrittenOnlyWhenTypedAndConfirmed(): void
    {
        $fields = [new SettingsField('smtp_password', 'textbox_password', 'Password', '', null, '', secret: true),
            new SettingsField('oauth_client_secret', 'textbox', 'Secret', '', null, '', secret: true)];

        self::assertSame(
            [['name' => 'smtp_password', 'value' => 'n3w', 'local' => false], ['name' => 'oauth_client_secret', 'value' => 'abc', 'local' => false]],
            $this->submit($fields, ['smtp_password' => 'n3w', 'smtp_password_confirm' => 'n3w', 'oauth_client_secret' => 'abc'])->writes
        );
        // A text secret's clear box empties it; a typed value wins over the box; a blank one without it keeps the stored value.
        self::assertSame(
            [['name' => 'oauth_client_secret', 'value' => '', 'local' => false]],
            $this->submit($fields, ['oauth_client_secret' => '', 'oauth_client_secret_clear' => 'on'])->writes
        );
        self::assertSame(
            [['name' => 'oauth_client_secret', 'value' => 'abc', 'local' => false]],
            $this->submit($fields, ['oauth_client_secret' => 'abc', 'oauth_client_secret_clear' => 'on'])->writes
        );
        self::assertSame([], $this->submit($fields, ['oauth_client_secret' => ''])->writes);
        // A blank password is skipped as legacy did; a clear box sent anyway is ignored.
        self::assertSame([], $this->submit($fields, ['smtp_password' => '', 'smtp_password_confirm' => '', 'smtp_password_clear' => 'on'])->writes);

        $mismatch = $this->submit($fields, ['smtp_password' => 'n3w', 'smtp_password_confirm' => 'other', 'oauth_client_secret' => 'abc']);
        self::assertSame([SettingsChange::PASSWORDS], $mismatch->errors);
        self::assertSame(['smtp_password'], $mismatch->invalid);
        // Nothing from a refused save is written, not even the valid secret beside it.
        self::assertSame([], $mismatch->writes);
    }

    public function testCheckboxesAndGroupsFollowTheLegacyOnOrBlankRule(): void
    {
        $fields = [
            new SettingsField('group', 'checkbox_group', 'Group', '', null, '', items: [['name' => 'first', 'label' => 'First', 'value' => 'on'], ['name' => 'second', 'label' => 'Second', 'value' => '']]),
            new SettingsField('boost_redirect', 'checkbox', 'Boost', '', 'on', '', locked: true),
        ];

        // Each member is saved under its own name; a locked box keeps its stored value even when the browser omits it.
        self::assertSame(
            [['name' => 'first', 'value' => '', 'local' => false], ['name' => 'second', 'value' => 'on', 'local' => false]],
            $this->submit($fields, ['second' => 'on'])->writes
        );
    }

    /** @return iterable<string, array{string, string, list<int>, bool}> */
    public static function pathCases(): iterable
    {
        yield 'existing directory' => ['dirpath', '/var/lib/rra', [], true];
        yield 'missing directory' => ['dirpath', '/missing', [SettingsChange::DIRECTORY], true];
        yield 'blank directory' => ['dirpath', '', [], false];
        yield 'stream wrapper directory' => ['dirpath', 'phar:///tmp/x.phar', [SettingsChange::DIRECTORY], false];
        yield 'NUL in a directory' => ['dirpath', "/var/lib\0/rra", [SettingsChange::DIRECTORY], false];
        yield 'existing binary' => ['binary', '/usr/bin/rrdtool', [], true];
        yield 'missing binary' => ['binary', '/usr/bin/missing', [SettingsChange::FILE], true];
        yield 'remote binary' => ['binary', 'http://example.net/rrdtool', [SettingsChange::FILE], false];
        yield 'plain file with a space' => ['file', '/etc/kadupul/my file.txt', [SettingsChange::FILE], false];
        yield 'plain file' => ['file', '/etc/kadupul/file.txt', [], false];
    }

    /** @param list<int> $errors */
    #[DataProvider('pathCases')]
    public function testPathsAreProbedWithoutBeingOpened(string $kind, string $value, array $errors, bool $probed): void
    {
        $field = match ($kind) {
            'dirpath' => new SettingsField('path_rra', 'dirpath', 'RRA', '', '', ''),
            'binary' => new SettingsField('path_rrdtool', 'filepath', 'RRDtool', '', '', '', binary: true),
            default => new SettingsField('path_other', 'filepath', 'Other', '', '', ''),
        };
        $change = $this->submit([$field], [$field->name => $value]);

        self::assertSame($errors, $change->errors);
        self::assertSame($errors === [] ? [['name' => $field->name, 'value' => $value, 'local' => false]] : [], $change->writes);
        self::assertSame($probed ? [$value] : [], $this->probes);
    }

    /** @return iterable<string, array{string, string, list<int>}> */
    public static function logs(): iterable
    {
        yield 'log file' => ['path_cactilog', '/var/log/kadupul/cacti.log', []];
        yield 'log file with spaces' => ['path_cactilog', '/var/log/my logs/cacti.log', []];
        yield 'php file' => ['path_cactilog', '/var/www/kadupul/cacti.php', [SettingsChange::LOG_EXTENSION]];
        yield 'blank log' => ['path_stderrlog', '', [SettingsChange::LOG_EXTENSION]];
        yield 'blank boost log' => ['path_boost_log', '', []];
        yield 'boost log' => ['path_boost_log', '/var/log/kadupul/boost.log', []];
        yield 'upper case extension' => ['path_boost_log', '/var/log/kadupul/boost.LOG', [SettingsChange::LOG_EXTENSION]];
        yield 'log directory, other file' => ['path_boost_log', '/var/log/boost.log/boost.txt', [SettingsChange::LOG_EXTENSION]];
        yield 'boost log with a space' => ['path_boost_log', '/var/log/kadupul/boost log.log', [SettingsChange::FILE]];
    }

    /** @param list<int> $errors */
    #[DataProvider('logs')]
    public function testLogFilesMustEndInLog(string $name, string $value, array $errors): void
    {
        $change = $this->submit([new SettingsField($name, 'filepath', 'Log', '', '', '')], [$name => $value]);

        self::assertSame($errors, $change->errors);
        self::assertSame($errors === [] ? [$name] : [], array_column($change->writes, 'name'));
    }

    public function testPathsOnACollectorPathTabStayLocal(): void
    {
        $submission = new SettingsSubmission($this->paths(), static fn(string $name): bool => $name === 'path_rra', $this->usableRegex());
        $change = $submission->evaluate(
            [new SettingsField('path_rra', 'dirpath', 'RRA', '', '', ''), new SettingsField('site', 'textbox', 'Site', '', '', '')],
            ['path_rra' => '/var/lib/rra', 'site' => 'x'],
            ''
        );

        self::assertSame([['name' => 'path_rra', 'value' => '/var/lib/rra', 'local' => true], ['name' => 'site', 'value' => 'x', 'local' => false]], $change->writes);
        self::assertSame([['name' => 'site', 'value' => 'x']], $change->replicated());
    }

    public function testChoicesMustBeListedOrUnchanged(): void
    {
        $options = [['value' => '1', 'label' => 'One'], ['value' => '2', 'label' => 'Two']];
        $fields = [new SettingsField('choice', 'drop_array', 'Choice', '', '9', '9', $options),
            new SettingsField('many', 'drop_multi', 'Many', '', ['b'], 'b', [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']])];

        self::assertSame(
            [['name' => 'choice', 'value' => '2', 'local' => false], ['name' => 'many', 'value' => 'a,b', 'local' => false]],
            $this->submit($fields, ['choice' => '2', 'many' => ['a', 'b']])->writes
        );
        // A stored value whose choice has since gone can be saved back unchanged.
        self::assertTrue($this->submit($fields, ['choice' => '9', 'many' => 'b'])->valid());
        self::assertSame(['choice'], $this->submit($fields, ['choice' => '3'])->invalid);
        self::assertSame(['many'], $this->submit($fields, ['choice' => '1', 'many' => ['a', 'z']])->invalid);
        // An emptied multi-select is saved blank, as legacy did.
        self::assertSame([['name' => 'choice', 'value' => '1', 'local' => false], ['name' => 'many', 'value' => '', 'local' => false]], $this->submit($fields, ['choice' => '1'])->writes);
    }

    public function testTextIsCheckedForShapeLengthAndFilter(): void
    {
        $fields = [new SettingsField('size', 'textbox', 'Size', '', '', '', maxLength: 3, filter: FILTER_VALIDATE_INT, filterOptions: ['options' => ['min_range' => 1]]),
            new SettingsField('notes', 'textarea', 'Notes', '', '', '')];

        self::assertTrue($this->submit($fields, ['size' => '10', 'notes' => 'x'])->valid());
        foreach (['too long' => ['size' => '1000'], 'filter' => ['size' => '0'], 'not an integer' => ['size' => 'a'], 'array' => ['size' => ['1']],
            'wider than the column' => ['notes' => str_repeat('é', 4097)]] as $case => $posted) {
            self::assertSame([SettingsChange::INPUT], $this->submit($fields, $posted)->errors, $case);
        }
        self::assertTrue($this->submit($fields, ['notes' => str_repeat('é', 4096)])->valid());
    }

    public function testThemeModeKeepsAStoredFontTheServerNoLongerHas(): void
    {
        $font = new SettingsField(
            'title_font',
            'font',
            'Font',
            '',
            'Roboto',
            'Roboto',
            filter: FILTER_CALLBACK,
            filterOptions: ['options' => static fn(string $value): string|false => $value === 'DejaVu Sans' ? $value : false]
        );

        self::assertTrue((new SettingsSubmission($this->paths(), static fn(): bool => false, $this->usableRegex()))->evaluate([$font], ['title_font' => 'Roboto'], '1')->valid());
        self::assertSame([SettingsChange::INPUT], (new SettingsSubmission($this->paths(), static fn(): bool => false, $this->usableRegex()))->evaluate([$font], ['title_font' => 'Roboto'], '0')->errors);
        self::assertSame([SettingsChange::INPUT], (new SettingsSubmission($this->paths(), static fn(): bool => false, $this->usableRegex()))->evaluate([$font], ['title_font' => 'Roboto Mono'], '1')->errors);
    }

    public function testSideEffectsFollowTheSavedValues(): void
    {
        $fields = [new SettingsField('auth_method', 'drop_array', 'Method', '', '1', '1', [['value' => '1', 'label' => 'Builtin'], ['value' => '2', 'label' => 'Basic']]),
            new SettingsField('user_template', 'drop_sql', 'Template', '', '0', '0', [['value' => '0', 'label' => 'None'], ['value' => '5', 'label' => 'guest']])];

        $basic = $this->submit($fields, ['auth_method' => '2', 'user_template' => '5']);
        self::assertTrue($basic->clearAuthCache);
        self::assertSame(5, $basic->templateUser);
        $builtin = $this->submit($fields, ['auth_method' => '1', 'user_template' => '0']);
        self::assertFalse($builtin->clearAuthCache);
        self::assertNull($builtin->templateUser);
        // A refused save has no side effects either.
        $refused = $this->submit($fields, ['auth_method' => '2', 'user_template' => '7']);
        self::assertFalse($refused->clearAuthCache);
        self::assertNull($refused->templateUser);
    }

    public function testTheCronIntervalMayNotBeShorterThanThePollerInterval(): void
    {
        $options = [['value' => '60', 'label' => '1'], ['value' => '300', 'label' => '5']];
        $fields = [new SettingsField('poller_interval', 'drop_array', 'Poller', '', '300', '300', $options), new SettingsField('cron_interval', 'drop_array', 'Cron', '', '300', '300', $options)];

        self::assertTrue($this->submit($fields, ['poller_interval' => '60', 'cron_interval' => '300'])->valid());
        $refused = $this->submit($fields, ['poller_interval' => '300', 'cron_interval' => '60']);
        self::assertSame([SettingsChange::INTERVAL], $refused->errors);
        self::assertSame(['cron_interval'], $refused->invalid);
    }

    public function testSavingTheVerbosityClearsOmittedDebugLists(): void
    {
        $fields = [new SettingsField('log_verbosity', 'drop_array', 'Verbosity', '', '2', '2', [['value' => '2', 'label' => 'Low']]),
            new SettingsField('selective_debug', 'drop_multi', 'Debug', '', ['a'], 'a', [['value' => 'a', 'label' => 'A']])];

        self::assertSame([['name' => 'log_verbosity', 'value' => '2', 'local' => false], ['name' => 'selective_debug', 'value' => '', 'local' => false],
            ['name' => 'selective_plugin_debug', 'value' => '', 'local' => false]], $this->submit($fields, ['log_verbosity' => '2'])->writes);
    }

    public function testAnExpressionFieldSavesOnlyAUsableExpression(): void
    {
        $fields = [new SettingsField('clog_exclude', 'textarea', 'Exclusion Regex', '', '', '', regex: true),
            new SettingsField('site', 'textbox', 'Site', '', 'NOC', 'NOC')];

        self::assertSame([['name' => 'clog_exclude', 'value' => '/(Admin|Login)/', 'local' => false]], $this->submit($fields, ['clog_exclude' => '/(Admin|Login)/'])->writes);
        self::assertSame(['/(Admin|Login)/'], $this->expressions);

        // An expression that cannot be applied as written marks the field and writes nothing, even for valid neighbours.
        $refused = $this->submit($fields, ['clog_exclude' => 'Admin|Login', 'site' => 'Edge']);
        self::assertSame([[], [SettingsChange::INPUT], ['clog_exclude']], [$refused->writes, $refused->errors, $refused->invalid]);
        self::assertSame(['Admin|Login'], $this->expressions);

        // The flag holds whatever control the declaration uses.
        $hidden = $this->submit([new SettingsField('pattern_secret', 'textbox', 'Pattern', '', null, '', secret: true, regex: true)], ['pattern_secret' => 'Admin|Login']);
        self::assertSame([[], ['pattern_secret']], [$hidden->writes, $hidden->invalid]);

        // Clearing the expression turns the exclusion off without asking about it.
        self::assertSame([['name' => 'clog_exclude', 'value' => '', 'local' => false]], $this->submit($fields, ['clog_exclude' => ''])->writes);
        self::assertSame([], $this->expressions);
    }

    public function testAFieldWithoutTheExpressionFlagIsNotCheckedAsOne(): void
    {
        $fields = [new SettingsField('site', 'textbox', 'Site', '', 'NOC', 'NOC'), new SettingsField('notes', 'textarea', 'Notes', '', '', '')];

        self::assertSame(
            [['name' => 'site', 'value' => '(Admin|Login)', 'local' => false], ['name' => 'notes', 'value' => '[', 'local' => false]],
            $this->submit($fields, ['site' => '(Admin|Login)', 'notes' => '['])->writes
        );
        self::assertSame([], $this->expressions);
    }

    /**
     * @param list<SettingsField> $fields
     * @param array<string, string|list<string>> $posted
     */
    private function submit(array $fields, array $posted): SettingsChange
    {
        $this->probes = [];
        $this->expressions = [];

        return (new SettingsSubmission($this->paths(), static fn(): bool => false, $this->usableRegex()))->evaluate($fields, $posted, '0');
    }

    /** Stands in for is_usable_regex($value, ''): only a delimited expression is usable. */
    private function usableRegex(): \Closure
    {
        return function (string $expression): bool {
            $this->expressions[] = $expression;

            return preg_match('#\A/.+/[a-z]*\z#sD', $expression) === 1;
        };
    }

    private function paths(): SettingsPaths
    {
        return new class ($this->probes) implements SettingsPaths {
            /** @param list<string> $probes */
            public function __construct(private array &$probes) {}

            public function isDirectory(string $path): bool
            {
                $this->probes[] = $path;

                return $path === '/var/lib/rra';
            }

            public function exists(string $path): bool
            {
                $this->probes[] = $path;

                return $path === '/usr/bin/rrdtool';
            }
        };
    }
}
