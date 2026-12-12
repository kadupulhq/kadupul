<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;
use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerDenied;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyUtilityExtensions;
use Kadupul\Platform\Infrastructure\Legacy\LegacyUtilityMaintenance;
use Kadupul\Platform\Infrastructure\Legacy\UtilityFragments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegacyUtilityAdaptersTest extends TestCase
{
    private const array POLICY = ['Content-Security-Policy' => "default-src 'self'"];
    /** The shape of CactiSecureHeaders::getNonce(). */
    private const string NONCE = 'AbCdEfGhIjKlMnOpQrSt_-12';

    private string $directory;
    /** @var array<string, mixed>|\Throwable */
    private array|\Throwable $result = [];
    /** @var list<array{string, array<string, mixed>, int, float, bool, BrowserWorkerMode}> */
    private array $runs = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/utility-adapters-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/include', 0700, true);
        file_put_contents($this->directory . '/include/config.php', "<?php\n\$url_path = '/monitoring/';\n");
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/include/config.php');
        rmdir($this->directory . '/include');
        rmdir($this->directory);
    }

    public static function destinations(): iterable
    {
        yield 'relative' => ['plugins/demo/tool.php?x=1', ['/monitoring/plugins/demo/tool.php?x=1', true]];
        yield 'legacy page' => ['utilities.php?action=demo', ['/monitoring/utilities.php?action=demo', true]];
        yield 'root relative' => ['/monitoring/clog.php', ['/monitoring/clog.php', true]];
        yield 'root relative outside the installation' => ['/other/tool.php', ['/other/tool.php', false]];
        yield 'prefix that is not a directory' => ['/monitoring2/tool.php', ['/monitoring2/tool.php', false]];
        yield 'https' => ['https://example.test/x', ['https://example.test/x', false]];
        yield 'http upper' => ['HTTP://example.test', ['HTTP://example.test', false]];
        foreach (['', 'javascript:alert(1)', 'JavaScript:x', 'data:text/html,x', 'vbscript:x', '//example.test/x', '/\\example.test', "plugins/x\n.php", 'plugins/x .php', "\tjavascript:x", 'https:///x', 'http:example.test', "x\x7f"] as $link) {
            yield 'refused ' . bin2hex($link) => [$link, [null, false]];
        }
    }

    /** @param array{?string, bool} $expected */
    #[DataProvider('destinations')]
    public function testDestinationAdmitsOnlyInstallationPathsAndHttpUrls(string $link, array $expected): void
    {
        self::assertSame($expected, LegacyUtilityExtensions::destination($link, '/monitoring'));
    }

    public function testMenuEnvelopeBecomesTheReadModel(): void
    {
        $this->result = self::menu();
        $page = $this->extensions()->page(42, '');
        self::assertSame([['legacy-utilities.php', ['page_path' => '/monitoring/utilities.php', 'mode' => 'page', 'action' => ''], 42, 60.0, true, BrowserWorkerMode::Read]], $this->runs);
        self::assertNull($page->document);
        self::assertSame('Kadupul System Utilities', $page->heading);
        self::assertSame(['_csrf_token', 'page-token_1'], [$page->csrfName, $page->csrfToken]);
        self::assertSame(self::NONCE, $page->nonce);
        self::assertSame([['text' => 'Purged.', 'error' => false]], $page->messages);
        $entries = $page->sections[0]->entries;
        self::assertSame(['/monitoring/app.php/utilities/system/summary', false, null], [$entries[0]->href, $entries[0]->post, $entries[0]->operation]);
        self::assertSame(UtilityOperation::PollerCache, $entries[1]->operation);
        self::assertSame(['textWarning', 'Slow.'], [$entries[1]->noteClass, $entries[1]->note]);
        // A plugin's POST link that only resembles a maintenance link is not a Symfony form.
        self::assertNull($entries[2]->operation);
        self::assertSame(['https://example.test/x', false], [$entries[3]->href, $entries[3]->local]);
        self::assertNull($entries[4]->href);
        // utilities.php refuses every POST, so a plugin POST entry aimed at it renders as text.
        self::assertSame(['/monitoring/utilities.php?action=demo', false], [$entries[5]->href, $entries[5]->local]);
        self::assertSame(['/monitoring/utilities.php?action=demo', true], [$entries[6]->href, $entries[6]->local]);
        self::assertFalse($entries[7]->local, 'dot segments still lead to utilities.php');
        self::assertFalse($entries[8]->local, 'the compatibility route refuses POST too');
        // A URL PHP cannot parse has no path to be utilities.php; it stays the remote link it was.
        self::assertSame(['http://example.test:99999/x', false], [$entries[9]->href, $entries[9]->local]);
        self::assertFalse($page->hasPluginMarkup());
        self::assertSame(self::POLICY, $page->policies);
    }

    public function testPluginDocumentAndTechnicalSupportFragments(): void
    {
        $this->result = ['document' => '<p>plugin</p>', 'policies' => self::POLICY];
        $page = $this->extensions()->page(42, 'demo');
        self::assertSame('<p>plugin</p>', $page->document);
        self::assertTrue($page->hasPluginMarkup());
        $this->result = ['tabs' => '<li>t</li>', 'version' => '', 'policies' => self::POLICY];
        $tech = $this->extensions()->technicalSupport(42, 'summary');
        self::assertSame(['<li>t</li>', ''], [$tech->tabs, $tech->versionRows]);
        self::assertFalse($tech->isEmpty());
        self::assertSame(['mode' => 'tech', 'tab' => 'summary'], array_diff_key($this->runs[1][1], ['page_path' => true]));
        // Only a utilities_action page reads the client's query.
        self::assertFalse($this->runs[1][4]);
    }

    public function testDeviceSuggestionsKeepTheirValuesAndIdTypes(): void
    {
        $this->result = ['hosts' => [['label' => 'R &lt;b&gt;', 'value' => 'R &lt;b&gt;', 'id' => 2], ['label' => 'Any', 'value' => 'Any', 'id' => '-1']]];
        self::assertSame([['label' => 'R &lt;b&gt;', 'value' => 'R &lt;b&gt;', 'id' => 2], ['label' => 'Any', 'value' => 'Any', 'id' => '-1']], $this->extensions()->deviceSuggestions(42, 'R', true));
        self::assertSame(['mode' => 'hosts', 'term' => 'R', 'any' => true], array_diff_key($this->runs[0][1], ['page_path' => true]));
        // Only a utilities_action page reads the client's query.
        self::assertFalse($this->runs[0][4]);
    }

    public static function malformed(): iterable
    {
        $menu = self::menu();
        yield 'no policy' => ['page', ['policies' => []] + $menu];
        yield 'foreign header' => ['page', ['policies' => ['Set-Cookie' => 'x']] + $menu];
        yield 'header injection' => ['page', ['policies' => ['Content-Security-Policy' => "x\r\nSet-Cookie: y"]] + $menu];
        yield 'sections shape' => ['page', ['sections' => ['a' => []]] + $menu];
        yield 'empty section' => ['page', ['sections' => [['header' => 'x', 'entries' => []]]] + $menu];
        yield 'entry post' => ['page', ['sections' => [['header' => 'x', 'entries' => [['title' => 'x', 'description' => '', 'link' => 'x', 'post' => 'yes', 'note' => '', 'note_class' => '']]]]] + $menu];
        yield 'entry title' => ['page', ['sections' => [['header' => 'x', 'entries' => [['title' => ['x'], 'description' => '', 'link' => 'x', 'post' => false, 'note' => '', 'note_class' => '']]]]] + $menu];
        yield 'message' => ['page', ['messages' => [['text' => 'x', 'error' => 1]]] + $menu];
        yield 'csrf name' => ['page', ['csrf' => ['name' => 'a b', 'token' => 'x']] + $menu];
        yield 'csrf token' => ['page', ['csrf' => ['name' => 'a', 'token' => "x\ny"]] + $menu];
        yield 'csrf half' => ['page', ['csrf' => ['name' => '', 'token' => 'x']] + $menu];
        yield 'csrf empty' => ['page', ['csrf' => ['name' => '', 'token' => '']] + $menu];
        yield 'no nonce' => ['page', array_diff_key($menu, ['nonce' => true])];
        yield 'nonce' => ['page', ['nonce' => substr(self::NONCE, 1) . '+'] + $menu];
        yield 'fragment' => ['page', ['before' => str_repeat('x', UtilityFragments::LIMIT * 2 + 1)] + $menu];
        yield 'document' => ['page', ['document' => 5, 'policies' => self::POLICY]];
        yield 'tabs' => ['tech', ['tabs' => null, 'version' => '', 'policies' => self::POLICY]];
        yield 'hosts' => ['hosts', ['hosts' => ['a' => []]]];
        yield 'host id' => ['hosts', ['hosts' => [['label' => 'x', 'value' => 'x', 'id' => 1.5]]]];
        yield 'host label' => ['hosts', ['hosts' => [['label' => null, 'value' => 'x', 'id' => 1]]]];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('malformed')]
    public function testMalformedEnvelopesAreFailures(string $mode, array $result): void
    {
        $this->result = $result;
        $this->expectException(\RuntimeException::class);
        match ($mode) {
            'page' => $this->extensions()->page(42, ''),
            'tech' => $this->extensions()->technicalSupport(42, 'summary'),
            default => $this->extensions()->deviceSuggestions(42, '', true),
        };
    }

    public function testWorkerRealmDenialIsAnAuthorizationOutcome(): void
    {
        $this->result = new BrowserWorkerDenied();
        try {
            $this->extensions()->page(42, '');
            self::fail('A worker denial must not be a generic failure.');
        } catch (RrdCheckAccessDenied $denied) {
            self::assertFalse($denied->unauthenticated);
        }
        $this->expectException(RrdCheckAccessDenied::class);
        $this->maintenance()->run(42, UtilityOperation::UserLog);
    }

    public function testMaintenanceRunsAsAPostWorkerAndRequiresAConfirmedOutcome(): void
    {
        $this->result = ['outcome' => 'done'];
        $this->maintenance()->run(42, UtilityOperation::PollerCache);
        $this->maintenance()->run(42, UtilityOperation::SnmpNotifications);
        self::assertSame([
            ['legacy-utilities-maintenance.php', ['page_path' => '/monitoring/utilities.php', 'operation' => 'poller-cache'], 42, 3600.0, false, BrowserWorkerMode::Mutation],
            ['legacy-utilities-maintenance.php', ['page_path' => '/monitoring/utilities.php', 'operation' => 'snmp-notifications'], 42, 300.0, false, BrowserWorkerMode::Mutation],
        ], $this->runs);
        foreach ([[], ['outcome' => 'failed'], ['outcome' => true]] as $result) {
            $this->result = $result;
            try {
                $this->maintenance()->run(42, UtilityOperation::UserLog);
                self::fail('An unconfirmed outcome must not be reported as done.');
            } catch (\RuntimeException $error) {
                self::assertNotInstanceOf(RrdCheckAccessDenied::class, $error);
            }
        }
        $this->result = new \RuntimeException('worker timed out');
        $this->expectException(\RuntimeException::class);
        $this->maintenance()->run(42, UtilityOperation::UserLog);
    }

    public function testOperationsMapToTheirLegacyActionsAndLinks(): void
    {
        foreach (UtilityOperation::cases() as $operation) {
            self::assertSame($operation, UtilityOperation::fromLink(UtilityOperation::LINK_PREFIX . $operation->value));
        }
        self::assertNull(UtilityOperation::fromLink('app.php/utilities/maintenance/poller-cache?x=1'));
        self::assertNull(UtilityOperation::fromLink('plugins/x/app.php/utilities/maintenance/poller-cache'));
        self::assertSame(['clear_poller_cache', 'rebuild_resource_cache', 'purge_data_source_statistics', 'rebuild_snmpagent_cache', 'clear_user_log', 'view_snmpagent_events'], array_map(static fn(UtilityOperation $operation): string => $operation->legacyAction(), UtilityOperation::cases()));
    }

    /** @return array<string, mixed> */
    private static function menu(): array
    {
        $entry = static fn(string $title, string $link, bool $post, string $note = '', string $class = ''): array => ['title' => $title, 'description' => 'd', 'link' => $link, 'post' => $post, 'note' => $note, 'note_class' => $class];

        return [
            'heading' => 'Kadupul System Utilities',
            'sections' => [['header' => 'Technical Information', 'entries' => [
                $entry('Technical Support', 'app.php/utilities/system/summary', false),
                $entry('Rebuild Poller Cache', 'app.php/utilities/maintenance/poller-cache', true, 'Slow.', 'textWarning'),
                $entry('Plugin', 'plugins/demo/app.php/utilities/maintenance/poller-cache', true),
                $entry('Remote', 'https://example.test/x', true),
                $entry('Script', 'javascript:alert(1)', false),
                $entry('Legacy POST', 'utilities.php?action=demo', true),
                $entry('Legacy GET', 'utilities.php?action=demo', false),
                $entry('Dotted POST', './plugins/../utilities.php?action=demo', true),
                $entry('Route POST', 'app.php/utilities/legacy?action=demo', true),
                $entry('Unparseable POST', 'http://example.test:99999/x', true),
            ]]],
            'messages' => [['text' => 'Purged.', 'error' => false]],
            'csrf' => ['name' => '_csrf_token', 'token' => 'page-token_1'],
            'nonce' => self::NONCE,
            'before' => '',
            'after' => '',
            'policies' => self::POLICY,
        ];
    }

    private function runner(): BrowserWorkerRunner
    {
        $runner = $this->createMock(BrowserWorkerRunner::class);
        $runner->method('run')->willReturnCallback(function (string $script, array $entry, int $actorId, float $timeout, bool $forward, BrowserWorkerMode $mode): array {
            $this->runs[] = [$script, $entry, $actorId, $timeout, $forward, $mode];
            if ($this->result instanceof \Throwable) {
                throw $this->result;
            }
            return $this->result;
        });

        return $runner;
    }

    private function extensions(): LegacyUtilityExtensions
    {
        return new LegacyUtilityExtensions($this->runner(), new InstallationConfiguration($this->directory));
    }

    private function maintenance(): LegacyUtilityMaintenance
    {
        return new LegacyUtilityMaintenance($this->runner(), new InstallationConfiguration($this->directory));
    }
}
