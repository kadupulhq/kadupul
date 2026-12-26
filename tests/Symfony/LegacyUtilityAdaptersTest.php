<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyUtilityAdapters;

use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;
use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerDenied;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyUtilityExtensions;
use Kadupul\Platform\Infrastructure\Legacy\LegacyUtilityMaintenance;
use Kadupul\Platform\Infrastructure\Legacy\UtilityFragments;

const POLICY = ['Content-Security-Policy' => "default-src 'self'"];
/** The shape of CactiSecureHeaders::getNonce(). */
const NONCE = 'AbCdEfGhIjKlMnOpQrSt_-12';

beforeEach(function (): void {
    $this->result = [];
    $this->runs = [];
    $this->directory = sys_get_temp_dir() . '/utility-adapters-' . bin2hex(random_bytes(8));
    mkdir($this->directory . '/include', 0700, true);
    file_put_contents($this->directory . '/include/config.php', "<?php\n\$url_path = '/monitoring/';\n");
});

afterEach(function (): void {
    unlink($this->directory . '/include/config.php');
    rmdir($this->directory . '/include');
    rmdir($this->directory);
});

dataset('destinations', function (): iterable {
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
});

test('destination admits only installation paths and http urls', function (string $link, array $expected): void {
    expect(LegacyUtilityExtensions::destination($link, '/monitoring'))->toBe($expected);
})->with('destinations');

test('menu envelope becomes the read model', function (): void {
    $this->result = menu();
    $page = extensions()->page(42, '');
    expect($this->runs)->toBe([['legacy-utilities.php', ['page_path' => '/monitoring/utilities.php', 'mode' => 'page', 'action' => ''], 42, 60.0, true, BrowserWorkerMode::Read]])
        ->and($page->document)->toBeNull()
        ->and($page->heading)->toBe('Kadupul System Utilities')
        ->and([$page->csrfName, $page->csrfToken])->toBe(['_csrf_token', 'page-token_1'])
        ->and($page->nonce)->toBe(NONCE)
        ->and($page->messages)->toBe([['text' => 'Purged.', 'error' => false]]);
    $entries = $page->sections[0]->entries;
    expect([$entries[0]->href, $entries[0]->post, $entries[0]->operation])->toBe(['/monitoring/app.php/utilities/system/summary', false, null])
        ->and($entries[1]->operation)->toBe(UtilityOperation::PollerCache)
        ->and([$entries[1]->noteClass, $entries[1]->note])->toBe(['textWarning', 'Slow.']);
    // A plugin's POST link that only resembles a maintenance link is not a Symfony form.
    expect($entries[2]->operation)->toBeNull()
        ->and([$entries[3]->href, $entries[3]->local])->toBe(['https://example.test/x', false])
        ->and($entries[4]->href)->toBeNull();
    // utilities.php refuses every POST, so a plugin POST entry aimed at it renders as text.
    expect([$entries[5]->href, $entries[5]->local])->toBe(['/monitoring/utilities.php?action=demo', false])
        ->and([$entries[6]->href, $entries[6]->local])->toBe(['/monitoring/utilities.php?action=demo', true])
        ->and($entries[7]->local)->toBeFalse('dot segments still lead to utilities.php')
        ->and($entries[8]->local)->toBeFalse('the compatibility route refuses POST too');
    // A URL PHP cannot parse has no path to be utilities.php; it stays the remote link it was.
    expect([$entries[9]->href, $entries[9]->local])->toBe(['http://example.test:99999/x', false])
        ->and($page->hasPluginMarkup())->toBeFalse()
        ->and($page->policies)->toBe(POLICY);
});

test('plugin document and technical support fragments', function (): void {
    $this->result = ['document' => '<p>plugin</p>', 'policies' => POLICY];
    $page = extensions()->page(42, 'demo');
    expect($page->document)->toBe('<p>plugin</p>')
        ->and($page->hasPluginMarkup())->toBeTrue();
    $this->result = ['tabs' => '<li>t</li>', 'version' => '', 'policies' => POLICY];
    $tech = extensions()->technicalSupport(42, 'summary');
    expect([$tech->tabs, $tech->versionRows])->toBe(['<li>t</li>', ''])
        ->and($tech->isEmpty())->toBeFalse()
        ->and(array_diff_key($this->runs[1][1], ['page_path' => true]))->toBe(['mode' => 'tech', 'tab' => 'summary']);
    // Only a utilities_action page reads the client's query.
    expect($this->runs[1][4])->toBeFalse();
});

test('device suggestions keep their values and id types', function (): void {
    $this->result = ['hosts' => [['label' => 'R &lt;b&gt;', 'value' => 'R &lt;b&gt;', 'id' => 2], ['label' => 'Any', 'value' => 'Any', 'id' => '-1']]];
    expect(extensions()->deviceSuggestions(42, 'R', true))->toBe([['label' => 'R &lt;b&gt;', 'value' => 'R &lt;b&gt;', 'id' => 2], ['label' => 'Any', 'value' => 'Any', 'id' => '-1']])
        ->and(array_diff_key($this->runs[0][1], ['page_path' => true]))->toBe(['mode' => 'hosts', 'term' => 'R', 'any' => true]);
    // Only a utilities_action page reads the client's query.
    expect($this->runs[0][4])->toBeFalse();
});

dataset('malformed', function (): iterable {
    $menu = menu();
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
    yield 'nonce' => ['page', ['nonce' => substr(NONCE, 1) . '+'] + $menu];
    yield 'fragment' => ['page', ['before' => str_repeat('x', UtilityFragments::LIMIT * 2 + 1)] + $menu];
    yield 'document' => ['page', ['document' => 5, 'policies' => POLICY]];
    yield 'tabs' => ['tech', ['tabs' => null, 'version' => '', 'policies' => POLICY]];
    yield 'hosts' => ['hosts', ['hosts' => ['a' => []]]];
    yield 'host id' => ['hosts', ['hosts' => [['label' => 'x', 'value' => 'x', 'id' => 1.5]]]];
    yield 'host label' => ['hosts', ['hosts' => [['label' => null, 'value' => 'x', 'id' => 1]]]];
});

test('malformed envelopes are failures', function (string $mode, array $result): void {
    $this->result = $result;
    $this->expectException(\RuntimeException::class);
    match ($mode) {
        'page' => extensions()->page(42, ''),
        'tech' => extensions()->technicalSupport(42, 'summary'),
        default => extensions()->deviceSuggestions(42, '', true),
    };
})->with('malformed');

test('worker realm denial is an authorization outcome', function (): void {
    $this->result = new BrowserWorkerDenied();
    expect(fn() => extensions()->page(42, ''))->toThrow(function (RrdCheckAccessDenied $denied): void {
        expect($denied->unauthenticated)->toBeFalse();
    }, message: 'A worker denial must not be a generic failure.');
    $this->expectException(RrdCheckAccessDenied::class);
    maintenance()->run(42, UtilityOperation::UserLog);
});

test('maintenance runs as a post worker and requires a confirmed outcome', function (): void {
    $this->result = ['outcome' => 'done'];
    maintenance()->run(42, UtilityOperation::PollerCache);
    maintenance()->run(42, UtilityOperation::SnmpNotifications);
    expect($this->runs)->toBe([
        ['legacy-utilities-maintenance.php', ['page_path' => '/monitoring/utilities.php', 'operation' => 'poller-cache'], 42, 3600.0, false, BrowserWorkerMode::Mutation],
        ['legacy-utilities-maintenance.php', ['page_path' => '/monitoring/utilities.php', 'operation' => 'snmp-notifications'], 42, 300.0, false, BrowserWorkerMode::Mutation],
    ]);
    foreach ([[], ['outcome' => 'failed'], ['outcome' => true]] as $result) {
        $this->result = $result;
        expect(fn() => maintenance()->run(42, UtilityOperation::UserLog))->toThrow(function (\RuntimeException $error): void {
            expect($error)->not->toBeInstanceOf(RrdCheckAccessDenied::class);
        }, message: 'An unconfirmed outcome must not be reported as done.');
    }
    $this->result = new \RuntimeException('worker timed out');
    $this->expectException(\RuntimeException::class);
    maintenance()->run(42, UtilityOperation::UserLog);
});

test('operations map to their legacy actions and links', function (): void {
    foreach (UtilityOperation::cases() as $operation) {
        expect(UtilityOperation::fromLink(UtilityOperation::LINK_PREFIX . $operation->value))->toBe($operation);
    }
    expect(UtilityOperation::fromLink('app.php/utilities/maintenance/poller-cache?x=1'))->toBeNull()
        ->and(UtilityOperation::fromLink('plugins/x/app.php/utilities/maintenance/poller-cache'))->toBeNull()
        ->and(array_map(static fn(UtilityOperation $operation): string => $operation->legacyAction(), UtilityOperation::cases()))->toBe(['clear_poller_cache', 'rebuild_resource_cache', 'purge_data_source_statistics', 'rebuild_snmpagent_cache', 'clear_user_log', 'view_snmpagent_events']);
});

/** @return array<string, mixed> */
function menu(): array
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
        'nonce' => NONCE,
        'before' => '',
        'after' => '',
        'policies' => POLICY,
    ];
}

function runner(): BrowserWorkerRunner
{
    $runner = test()->createMock(BrowserWorkerRunner::class);
    $runner->method('run')->willReturnCallback(function (string $script, array $entry, int $actorId, float $timeout, bool $forward, BrowserWorkerMode $mode): array {
        test()->runs = [...test()->runs, [$script, $entry, $actorId, $timeout, $forward, $mode]];
        if (test()->result instanceof \Throwable) {
            throw test()->result;
        }
        return test()->result;
    });

    return $runner;
}

function extensions(): LegacyUtilityExtensions
{
    return new LegacyUtilityExtensions(runner(), new InstallationConfiguration(test()->directory));
}

function maintenance(): LegacyUtilityMaintenance
{
    return new LegacyUtilityMaintenance(runner(), new InstallationConfiguration(test()->directory));
}
