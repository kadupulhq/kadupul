<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Domain\Settings\SettingsChange;
use Kadupul\Platform\Domain\Settings\SettingsPage;
use Kadupul\Platform\Domain\Settings\SettingsPaths;
use Kadupul\Platform\Infrastructure\Legacy\SettingsBackend;
use Kadupul\Platform\Infrastructure\Legacy\SettingsRuntime;
use PHPUnit\Framework\TestCase;

final class SettingsRuntimeTest extends TestCase
{
    /** @var array<string, string> */
    private array $stored = [];
    /** @var array<string, string> */
    private array $local = [];
    private int $collectors = 1;
    /** @var list<SettingsChange> */
    private array $saved = [];
    /** @var list<list<array{name: string, value: string}>> */
    private array $replicated = [];
    /** @var array<int, string> */
    private array $outcomes = [];
    private bool $hookFails = false;
    private int $forgotten = 0;
    /** @var list<string> */
    private array $events = [];

    public function testAPluginTabRendersAndSavesLikeACoreTab(): void
    {
        $settings = self::settings();
        $settings['fixture'] = [
            'fixture_header' => ['friendly_name' => 'Fixture <b>plugin</b>', 'method' => 'spacer'],
            'fixture_mode' => ['friendly_name' => 'Mode', 'description' => 'Pick &amp; save<br>twice', 'method' => 'drop_array', 'default' => 'slow',
                'array' => ['slow' => 'Slow', 'fast' => 'Fast']],
            'fixture_limit' => ['friendly_name' => 'Limit', 'method' => 'textbox', 'max_length' => 4, 'default' => '10', 'filter' => FILTER_VALIDATE_INT],
        ];
        $tabs = ['general' => 'General', 'fixture' => 'Fixture <Plugin>'];
        $this->stored = ['fixture_limit' => '20'];

        $page = $this->runtime()->page($settings, $tabs, 'fixture', self::noTemplates());
        self::assertSame(['general' => 'General', 'fixture' => 'Fixture'], $page->tabs);
        self::assertTrue($page->isPluginTab('fixture'));
        self::assertSame(['Fixture plugin', 'Mode', 'Limit'], array_map(static fn($field): string => $field->label, $page->fields));
        self::assertSame("Pick & save\ntwice", $page->fields[1]->description);
        self::assertSame('slow', $page->fields[1]->value);
        self::assertSame('20', $page->fields[2]->value);
        self::assertSame($page->toArray(), SettingsPage::fromArray(json_decode(json_encode($page->toArray(), JSON_THROW_ON_ERROR), true))->toArray());

        self::assertSame('invalid', $this->runtime()->save($settings, 'fixture', ['fixture_mode' => 'turbo', 'fixture_limit' => '30'], $this->paths(), self::noTemplates())['status']);
        self::assertSame('invalid', $this->runtime()->save($settings, 'fixture', ['fixture_mode' => 'fast', 'fixture_limit' => 'many'], $this->paths(), self::noTemplates())['status']);
        self::assertSame([], $this->saved);
        $result = $this->runtime()->save($settings, 'fixture', ['fixture_mode' => 'fast', 'fixture_limit' => '30'], $this->paths(), self::noTemplates());
        self::assertSame('saved', $result['status']);
        self::assertSame([['name' => 'fixture_mode', 'value' => 'fast', 'local' => false], ['name' => 'fixture_limit', 'value' => '30', 'local' => false]], $this->saved[0]->writes);
        self::assertSame(['save', 'hook', 'forget'], $this->events);
    }

    public function testStoredSecretsNeverLeaveTheWorker(): void
    {
        $this->stored = ['settings_smtp_password' => 'stored-smtp', 'oauth2_client_secret' => 'stored-oauth', 'site' => 'NOC'];
        $page = $this->runtime()->page(self::settings(), ['general' => 'General'], 'general', self::noTemplates());
        $answer = json_encode($page->toArray(), JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('stored-smtp', $answer);
        self::assertStringNotContainsString('stored-oauth', $answer);
        self::assertSame(['settings_smtp_password', 'oauth2_client_secret'], array_values(array_map(
            static fn($field): string => $field->name,
            array_filter($page->fields, static fn($field): bool => $field->secret)
        )));
        // A save with the secrets left blank keeps them.
        $this->runtime()->save(
            self::settings(),
            'general',
            ['site' => 'NOC', 'settings_smtp_password' => '', 'settings_smtp_password_confirm' => '', 'oauth2_client_secret' => ''],
            $this->paths(),
            self::noTemplates()
        );
        self::assertSame(['site'], array_column($this->saved[0]->writes, 'name'));
    }

    public function testDefaultsFollowDrawEditControl(): void
    {
        $this->stored = ['text_saved_blank' => '', 'choice_saved_blank' => '', 'multi' => 'a,b'];
        $settings = ['general' => [
            'text_unsaved' => ['method' => 'textbox', 'default' => 'dflt'],
            'text_saved_blank' => ['method' => 'textbox', 'default' => 'dflt'],
            'choice_saved_blank' => ['method' => 'drop_array', 'default' => 'x', 'array' => ['x' => 'X', 'y' => 'Y'], 'none_value' => 'None'],
            'check_unsaved' => ['method' => 'checkbox', 'default' => 'on'],
            'multi' => ['method' => 'drop_multi', 'array' => ['a' => 'A', 'b' => 'B']],
            'broken' => 'not a declaration',
            'bad name' => ['method' => 'textbox'],
        ]];
        $fields = $this->runtime()->page($settings, ['general' => 'General'], 'general', self::noTemplates())->fields;

        self::assertSame(
            ['text_unsaved' => 'dflt', 'text_saved_blank' => '', 'choice_saved_blank' => 'x', 'check_unsaved' => 'on', 'multi' => ['a', 'b']],
            array_combine(array_map(static fn($field): string => $field->name, $fields), array_map(static fn($field): string|array|null => $field->value, $fields))
        );
        self::assertSame([['value' => '0', 'label' => 'None'], ['value' => 'x', 'label' => 'X'], ['value' => 'y', 'label' => 'Y']], $fields[2]->options);
    }

    public function testCollectorRulesApplyToThePathAndBoostTabs(): void
    {
        $settings = ['path' => [
            'path_rrdtool' => ['method' => 'filepath', 'file_type' => 'binary'],
            'path_rra' => ['method' => 'dirpath'],
            'logrotate_enabled' => ['method' => 'checkbox'],
        ], 'boost' => ['boost_redirect' => ['method' => 'checkbox'], 'boost_rrd_update_enable' => ['method' => 'checkbox'], 'boost_other' => ['method' => 'checkbox']]];
        $tabs = ['path' => 'Paths', 'boost' => 'Boost'];
        $this->stored = ['path_rra' => '/main/rra'];
        $this->local = ['path_rra' => '/local/rra'];
        $this->collectors = 3;

        $page = (new SettingsRuntime($this->backend(), 2, true))->page($settings, $tabs, 'path', self::noTemplates());
        self::assertTrue($page->localPaths);
        self::assertSame(['path_rrdtool' => 'other', 'path_rra' => 'dirpath'], array_combine(
            array_map(static fn($field): string => $field->name, $page->fields),
            array_map(static fn($field): string => $field->method, $page->fields)
        ));
        self::assertSame('/local/rra', $page->fields[1]->value);
        self::assertFalse((new SettingsRuntime($this->backend(), 1))->page($settings, $tabs, 'path', self::noTemplates())->localPaths);

        $boost = $this->runtime()->page($settings, $tabs, 'boost', self::noTemplates())->fields;
        self::assertSame([true, true, false], array_map(static fn($field): bool => $field->locked, $boost));
        self::assertSame('on', $boost[0]->value);
        $this->collectors = 1;
        self::assertSame([false, false, false], array_map(static fn($field): bool => $field->locked, $this->runtime()->page($settings, $tabs, 'boost', self::noTemplates())->fields));

        $result = (new SettingsRuntime($this->backend(), 2, true))->save($settings, 'path', ['path_rra' => '/var/lib/rra'], $this->paths(), self::noTemplates());
        self::assertSame('saved', $result['status']);
        self::assertSame([['name' => 'path_rra', 'value' => '/var/lib/rra', 'local' => true]], $this->saved[0]->writes);
        self::assertSame('Path variables on this page were only saved locally.', $result['messages'][0]['text']);
        // A remote collector never replicates to the others.
        self::assertSame([], $this->replicated);
    }

    public function testReplicationOutcomesAreReportedPerCollector(): void
    {
        $this->outcomes = [2 => 'replicated', 3 => 'skipped', 4 => 'failed'];
        $result = $this->runtime()->save(self::settings(), 'general', ['site' => 'NOC'], $this->paths(), self::noTemplates());

        self::assertSame([[['name' => 'site', 'value' => 'NOC']]], $this->replicated);
        self::assertSame([
            ['level' => 'warning', 'text' => 'Settings save to Data Collector 3 skipped due to heartbeat.'],
            ['level' => 'error', 'text' => 'Settings save to Data Collector 4 Failed.'],
            ['level' => 'info', 'text' => 'Save Successful. Settings replicated to Remote Data Collectors.'],
        ], $result['messages']);
        self::assertFalse($result['followup']);
    }

    public function testAFailedHookIsReportedAfterTheCommittedSave(): void
    {
        $this->hookFails = true;
        $result = $this->runtime()->save(self::settings(), 'general', ['site' => 'NOC'], $this->paths(), self::noTemplates());

        self::assertSame('saved', $result['status']);
        self::assertTrue($result['followup']);
        self::assertSame(['save', 'hook', 'forget'], $this->events);
        self::assertSame([['level' => 'info', 'text' => 'Save Successful.']], $result['messages']);
    }

    public function testARefusedSaveExplainsEachProblemAndWritesNothing(): void
    {
        $settings = ['poller' => [
            'poller_interval' => ['method' => 'drop_array', 'array' => ['60' => '1', '300' => '5']],
            'cron_interval' => ['method' => 'drop_array', 'array' => ['60' => '1', '300' => '5']],
            'path_rra' => ['method' => 'dirpath'],
        ]];
        $result = $this->runtime()->save($settings, 'poller', ['poller_interval' => '300', 'cron_interval' => '60', 'path_rra' => '/missing'], $this->paths(), self::noTemplates());

        self::assertSame(['status' => 'invalid', 'messages' => [
            ['level' => 'error', 'text' => 'Some settings not saved. Check messages below.  Check red fields for errors.'],
            ['level' => 'error', 'text' => 'The directory highlighted does not exist.  Please enter a valid directory.'],
            ['level' => 'error', 'text' => 'Poller Interval must be less than Cron Interval'],
        ], 'invalid' => ['path_rra', 'cron_interval'], 'followup' => false], $result);
        self::assertSame([], $this->saved);
        self::assertSame([], $this->events);
    }

    public function testTheSpikesTabUsesTheCachedTemplateList(): void
    {
        $settings = ['spikes' => ['spikekill_templates' => ['method' => 'drop_multi', 'array' => []]]];
        $calls = 0;
        $templates = static function () use (&$calls): array {
            ++$calls;

            return ['4' => 'Traffic'];
        };
        $field = $this->runtime()->page($settings, ['spikes' => 'Spikes'], 'spikes', $templates)->fields[0];

        self::assertSame([['value' => '4', 'label' => 'Traffic']], $field->options);
        self::assertSame(1, $calls);
    }

    public function testTabChoiceAndTheTestEmailReport(): void
    {
        $tabs = ['general' => 'General', 'mail' => 'Mail'];
        self::assertSame('mail', SettingsRuntime::chooseTab($tabs, 'mail', 'general'));
        self::assertSame('mail', SettingsRuntime::chooseTab($tabs, null, 'mail'));
        self::assertSame('general', SettingsRuntime::chooseTab($tabs, null, ['mail']));
        self::assertSame('general', SettingsRuntime::chooseTab($tabs, 'removed', null));
        self::assertSame(
            ['Checking Configuration...', 'Method: SMTP', 'Error: <script>x</script> & more'],
            SettingsRuntime::textLines("<b>Checking Configuration...</b><br><br>\n<p>Method: SMTP</p><div>Error: &lt;script&gt;x&lt;/script&gt; &amp; more</div>")
        );
    }

    private function runtime(): SettingsRuntime
    {
        return new SettingsRuntime($this->backend(), 1);
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    private static function settings(): array
    {
        return ['general' => [
            'site' => ['friendly_name' => 'Site', 'method' => 'textbox', 'max_length' => 100],
            'settings_smtp_password' => ['friendly_name' => 'SMTP Password', 'method' => 'textbox_password'],
            'oauth2_client_secret' => ['friendly_name' => 'Client Secret', 'method' => 'textbox'],
        ]];
    }

    /** @return \Closure(): array<string, string> */
    private static function noTemplates(): \Closure
    {
        return static fn(): array => [];
    }

    private function paths(): SettingsPaths
    {
        return new class implements SettingsPaths {
            public function isDirectory(string $path): bool
            {
                return $path === '/var/lib/rra';
            }

            public function exists(string $path): bool
            {
                return false;
            }
        };
    }

    private function backend(): SettingsBackend
    {
        return new class ($this) implements SettingsBackend {
            public function __construct(private SettingsRuntimeTest $test) {}

            public function stored(string $name, bool $local): ?string
            {
                return $this->test->storedValue($name, $local);
            }

            public function rows(string $sql): array
            {
                return [];
            }

            public function languages(): array
            {
                return ['en-US' => 'English'];
            }

            public function collectors(): int
            {
                return $this->test->collectorCount();
            }

            public function save(SettingsChange $change): void
            {
                $this->test->record('save', $change);
            }

            public function afterSave(): void
            {
                $this->test->record('hook');
            }

            public function replicate(array $rows): array
            {
                return $this->test->replicateRows($rows);
            }

            public function forgetCachedSettings(): void
            {
                $this->test->record('forget');
            }

            public function phrases(string $tabLabel): array
            {
                return ['title' => 'Settings (' . $tabLabel . ')', 'save' => 'Save', 'test_email' => 'Send a Test Email', 'test_email_results' => 'Test Email Results',
                    'local_paths' => 'NOTE: local', 'interval' => 'Poller Interval must be less than Cron Interval'];
            }

            public function translate(string $message, int|string ...$arguments): string
            {
                return vsprintf($message, $arguments);
            }
        };
    }

    public function storedValue(string $name, bool $local): ?string
    {
        return $local ? $this->local[$name] ?? null : $this->stored[$name] ?? null;
    }

    public function collectorCount(): int
    {
        return $this->collectors;
    }

    public function record(string $event, ?SettingsChange $change = null): void
    {
        $this->events[] = $event;
        if ($change !== null) {
            $this->saved[] = $change;
        }
        if ($event === 'hook' && $this->hookFails) {
            throw new \RuntimeException('hook failed');
        }
    }

    /**
     * @param list<array{name: string, value: string}> $rows
     * @return array<int, string>
     */
    public function replicateRows(array $rows): array
    {
        $this->replicated[] = $rows;

        return $this->outcomes;
    }
}
