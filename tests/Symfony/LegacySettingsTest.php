<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Domain\Settings\SettingsField;
use Kadupul\Platform\Domain\Settings\SettingsPage;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacySettings;
use PHPUnit\Framework\TestCase;

/**
 * A save or test email arrives as a POST, and LegacyBrowserWorkerRunner
 * refuses a read-mode worker during a POST. Each POST operation must run one
 * mutation worker and take the page it shows from that worker's answer.
 */
abstract class LegacySettingsFixture extends TestCase
{
    protected string $directory;

    /** @var list<array{string, string, BrowserWorkerMode}> */
    protected array $runs = [];

    /** @var array<string, mixed> */
    protected array $answer = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/kadupul-legacy-settings-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/include', 0700, true);
        file_put_contents($this->directory . '/include/config.php', "<?php\n\$url_path = '/kadupul/';\n");
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/include/config.php');
        rmdir($this->directory . '/include');
        rmdir($this->directory);
    }

    protected function settings(): LegacySettings
    {
        $runner = new class ($this) implements BrowserWorkerRunner {
            public function __construct(private LegacySettingsFixture $test) {}

            public function run(string $script, #[\SensitiveParameter] array $entry, int $actorId, float $timeout = 60, bool $forwardRequest = true, BrowserWorkerMode $mode = BrowserWorkerMode::Read): array
            {
                return $this->test->record($script, $entry, $mode);
            }
        };

        return new LegacySettings($runner, new InstallationConfiguration($this->directory));
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public function record(string $script, array $entry, BrowserWorkerMode $mode): array
    {
        self::assertIsString($entry['operation'] ?? null);
        self::assertSame('/kadupul/settings.php', $entry['page_path']);
        $this->runs[] = [$script, $entry['operation'], $mode];

        return $this->answer;
    }

    /** @return array<string, mixed> */
    protected static function page(string $tab): array
    {
        return (new SettingsPage(['data' => 'Data', 'mail' => 'Mail'], $tab, [
            new SettingsField('storage_location', 'drop_array', 'Location', '', '1', '1', [['value' => '0', 'label' => 'Local'], ['value' => '1', 'label' => 'RRDtool Proxy Server']]),
        ], ['title' => 'Settings', 'save' => 'Save', 'test_email' => 'Send', 'test_email_results' => 'Results', 'local_paths' => 'Local'], false))->toArray();
    }
}

pest()->extend(LegacySettingsFixture::class);

test('a save takes the stored tab from its own mutation worker', function (): void {
    $this->answer = ['result' => ['status' => 'saved', 'messages' => [['level' => 'info', 'text' => 'Save Successful.']], 'invalid' => [], 'followup' => false],
        'page' => self::page('data')];
    $result = $this->settings()->save(7, 'data', ['storage_location' => '1']);

    expect($this->runs)->toBe([['legacy-settings.php', 'save', BrowserWorkerMode::Mutation]]);
    expect($result->page?->tab)->toBe('data');
    expect($result->page->fields[0]->value)->toBe('1');
});

test('a refused save still carries the page', function (): void {
    $this->answer = ['result' => ['status' => 'invalid', 'messages' => [], 'invalid' => ['storage_location'], 'followup' => false], 'page' => self::page('data')];

    expect($this->settings()->save(7, 'data', ['storage_location' => '9'])->page?->tab)->toBe('data');
});

test('a missing tab has no page', function (): void {
    $this->answer = ['result' => ['status' => 'not_found', 'messages' => [], 'invalid' => [], 'followup' => false]];

    expect($this->settings()->save(7, 'removed', [])->page)->toBeNull();
});

test('a save answer without a page is not taken as saved', function (): void {
    $this->answer = ['result' => ['status' => 'saved', 'messages' => [], 'invalid' => [], 'followup' => false]];

    $this->expectException(\RuntimeException::class);
    $this->settings()->save(7, 'data', []);
});

test('the test email returns its report with the mail tab', function (): void {
    $this->answer = ['lines' => ['Checking Configuration...'], 'page' => self::page('mail')];
    $report = $this->settings()->sendTestEmail(7);

    expect($this->runs)->toBe([['legacy-settings.php', 'test_mail', BrowserWorkerMode::Mutation]]);
    expect($report->lines)->toBe(['Checking Configuration...']);
    expect($report->page->tab)->toBe('mail');
});

test('a malformed worker answer is refused instead of rendered', function (): void {
    $page = self::page('mail');
    $page['fields'][0]['secret'] = 'yes';
    foreach ([
        'read without a page' => [['status' => 'ok'], fn() => $this->settings()->page(7, null), 'invalid page'],
        'read with a malformed field' => [['page' => $page], fn() => $this->settings()->page(7, 'mail'), 'invalid page'],
        'report that is not a list' => [['lines' => ['a' => 'x'], 'page' => self::page('mail')], fn() => $this->settings()->sendTestEmail(7), 'invalid report'],
        'report line that is not text' => [['lines' => [1], 'page' => self::page('mail')], fn() => $this->settings()->sendTestEmail(7), 'invalid report'],
        'report without its page' => [['lines' => ['Checking Configuration...']], fn() => $this->settings()->sendTestEmail(7), 'invalid page'],
    ] as $case => [$answer, $call, $message]) {
        $this->answer = $answer;
        try {
            $call();
            self::fail('Accepted: ' . $case);
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toBe('The settings worker returned an ' . $message . '.', $case);
        }
    }
});
