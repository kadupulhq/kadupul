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
final class LegacySettingsTest extends TestCase
{
    private string $directory;

    /** @var list<array{string, string, BrowserWorkerMode}> */
    private array $runs = [];

    /** @var array<string, mixed> */
    private array $answer = [];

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

    public function testASaveTakesTheStoredTabFromItsOwnMutationWorker(): void
    {
        $this->answer = ['result' => ['status' => 'saved', 'messages' => [['level' => 'info', 'text' => 'Save Successful.']], 'invalid' => [], 'followup' => false],
            'page' => self::page('data')];
        $result = $this->settings()->save(7, 'data', ['storage_location' => '1']);

        self::assertSame([['legacy-settings.php', 'save', BrowserWorkerMode::Mutation]], $this->runs);
        self::assertSame('data', $result->page?->tab);
        self::assertSame('1', $result->page->fields[0]->value);
    }

    public function testARefusedSaveStillCarriesThePage(): void
    {
        $this->answer = ['result' => ['status' => 'invalid', 'messages' => [], 'invalid' => ['storage_location'], 'followup' => false], 'page' => self::page('data')];

        self::assertSame('data', $this->settings()->save(7, 'data', ['storage_location' => '9'])->page?->tab);
    }

    public function testAMissingTabHasNoPage(): void
    {
        $this->answer = ['result' => ['status' => 'not_found', 'messages' => [], 'invalid' => [], 'followup' => false]];

        self::assertNull($this->settings()->save(7, 'removed', [])->page);
    }

    public function testASaveAnswerWithoutAPageIsNotTakenAsSaved(): void
    {
        $this->answer = ['result' => ['status' => 'saved', 'messages' => [], 'invalid' => [], 'followup' => false]];

        $this->expectException(\RuntimeException::class);
        $this->settings()->save(7, 'data', []);
    }

    public function testTheTestEmailReturnsItsReportWithTheMailTab(): void
    {
        $this->answer = ['lines' => ['Checking Configuration...'], 'page' => self::page('mail')];
        $report = $this->settings()->sendTestEmail(7);

        self::assertSame([['legacy-settings.php', 'test_mail', BrowserWorkerMode::Mutation]], $this->runs);
        self::assertSame(['Checking Configuration...'], $report->lines);
        self::assertSame('mail', $report->page->tab);
    }

    public function testAMalformedWorkerAnswerIsRefusedInsteadOfRendered(): void
    {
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
                self::assertSame('The settings worker returned an ' . $message . '.', $error->getMessage(), $case);
            }
        }
    }

    private function settings(): LegacySettings
    {
        $runner = new class ($this) implements BrowserWorkerRunner {
            public function __construct(private LegacySettingsTest $test) {}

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
    private static function page(string $tab): array
    {
        return (new SettingsPage(['data' => 'Data', 'mail' => 'Mail'], $tab, [
            new SettingsField('storage_location', 'drop_array', 'Location', '', '1', '1', [['value' => '0', 'label' => 'Local'], ['value' => '1', 'label' => 'RRDtool Proxy Server']]),
        ], ['title' => 'Settings', 'save' => 'Save', 'test_email' => 'Send', 'test_email_results' => 'Results', 'local_paths' => 'Local'], false))->toArray();
    }
}
