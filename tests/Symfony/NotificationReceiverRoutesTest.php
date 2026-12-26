<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\NotificationReceiverRoutes;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\NotificationReceiverAccess;
use Kadupul\Platform\Application\Port\NotificationReceiverStore;
use Kadupul\Platform\Application\Query\NotificationReceiverAccessDenied;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\NotificationReceiver;
use Kadupul\Platform\Domain\NotificationReceiverChange;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const FIELDS = ['description' => 'NOC', 'hostname' => 'trap.example.net', 'max_log_size' => '31', 'snmp_version' => '2',
    'snmp_auth_protocol' => '[None]', 'snmp_priv_protocol' => '[None]', 'snmp_engine_id' => '', 'snmp_port' => '162', 'snmp_message_type' => '1', 'notes' => '',
    'snmp_community' => '', 'snmp_username' => '', 'snmp_password' => '', 'snmp_password_confirm' => '', 'snmp_priv_passphrase' => '', 'snmp_priv_passphrase_confirm' => '',
    'revision' => REVISION, '_token' => 'csrf-token'];

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->reads = 0;
    $this->writes = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(NotificationReceiverAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->denied ? throw new NotificationReceiverAccessDenied(false) : $this->actor);
    $container->set(NotificationReceiverAccess::class, $access);

    $receiver = new NotificationReceiver(7, 'Core <b>', 'trap.example.net', false, 31, 3, 'SHA', 'AES', '0x80001f88', 162, 2, 'notes', REVISION);
    $store = $this->createMock(NotificationReceiverStore::class);
    $store->method('defaults')->willReturnCallback(function (): array {
        $this->reads++;
        return ['description' => '', 'hostname' => '', 'disabled' => false, 'max_log_size' => 31, 'snmp_version' => 2, 'snmp_auth_protocol' => '[None]',
            'snmp_priv_protocol' => '[None]', 'snmp_engine_id' => '', 'snmp_port' => 161, 'snmp_message_type' => 1, 'notes' => ''];
    });
    $store->method('find')->willReturnCallback(function (int $id) use ($receiver): ?NotificationReceiver {
        $this->reads++;
        return $id === 7 ? $receiver : null;
    });
    $store->method('save')->willReturnCallback(function (int $actor, ?int $id, NotificationReceiverChange $change, ?string $revision): int {
        if ($revision === 'stale') {
            throw new \InvalidArgumentException('The notification receiver changed since you opened this form. Reload before saving.');
        }
        $this->writes[] = [$actor, $id, $change, $revision];
        return $id ?? 8;
    });
    $container->set(NotificationReceiverStore::class, $store);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach (['/utilities/notification-receivers/new', '/utilities/notification-receivers/7/edit'] as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path)
                ->and(post($path, ['notification_receiver' => FIELDS])->getStatusCode())->toBe($status, $path);
        }
    }
    expect($this->reads)->toBe(0)
        ->and($this->writes)->toBe([]);
});

test('editor escapes the receiver never renders credentials and links the legacy tabs', function (): void {
    $page = (string) get('/utilities/notification-receivers/7/edit')->getContent();
    expect($page)->toContain('Core &lt;b&gt;')
        ->not->toContain('Core <b>')
        ->toContain('<option value="keep" selected="selected">');
    foreach (['snmp_community', 'snmp_username', 'snmp_password', 'snmp_password_confirm', 'snmp_priv_passphrase', 'snmp_priv_passphrase_confirm'] as $field) {
        expect($page)->toMatch('/<input type="password"[^>]*name="notification_receiver\[' . $field . '\]"(?![^>]*value="[^"])/', $field);
    }
    expect($page)->toContain('href="/utilities/notification-receivers/7/notifications"')
        ->toContain('href="/utilities/notification-receivers/7/logs"')
        ->and(get('/utilities/notification-receivers/9/edit')->getStatusCode())->toBe(404)
        ->and(get('/utilities/notification-receivers/0/edit')->getStatusCode())->toBe(404)
        ->and(get('/utilities/notification-receivers/99999999999/edit')->getStatusCode())->toBe(404);
    // A new receiver has no stored credentials, so the choice and the other tabs are absent.
    $new = (string) get('/utilities/notification-receivers/new')->getContent();
    expect($new)->not->toContain('keep_credentials')
        ->not->toContain('/logs"');
    // An array where a flag is expected is ignored rather than raising an error.
    expect(get('/utilities/notification-receivers/7/edit?saved[]=1')->getStatusCode())->toBe(200)
        ->and((string) get('/utilities/notification-receivers/7/edit?saved=1')->getContent())->toContain('Notification receiver saved.');
});

test('invalid submissions are refused before the store', function (): void {
    $keep = ['keep_credentials' => 'keep'] + FIELDS;
    $v3 = ['keep_credentials' => 'replace', 'snmp_version' => '3', 'snmp_username' => 'trapper', 'snmp_engine_id' => '0x80001f88', 'snmp_auth_protocol' => 'SHA',
        'snmp_password' => 'authpass1', 'snmp_password_confirm' => 'authpass1'] + FIELDS;
    $cases = [
        'missing token' => array_diff_key($keep, ['_token' => true]),
        'extra field' => ['extra' => '1'] + $keep,
        'typed while keeping' => ['snmp_password' => 'typed-anyway', 'snmp_password_confirm' => 'typed-anyway'] + $keep,
        'empty hostname' => ['hostname' => ' '] + $keep,
        'hostname wider than the column' => ['hostname' => str_repeat('h', 101)] + $keep,
        'control character' => ['description' => "NOC\nRelay"] + $keep,
        'log size' => ['max_log_size' => '32'] + $keep,
        'port' => ['snmp_port' => '65536'] + $keep,
        'empty port' => ['snmp_port' => ''] + $keep,
        'message type' => ['snmp_message_type' => '3'] + $keep,
        'version' => ['snmp_version' => '0'] + $keep,
        'confirmation mismatch' => ['snmp_password_confirm' => 'authpass2'] + $v3,
        'v3 without engine ID' => ['snmp_engine_id' => ''] + $v3,
        'password without protocol' => ['snmp_auth_protocol' => '[None]'] + $v3,
        'short password' => ['snmp_password' => 'short', 'snmp_password_confirm' => 'short'] + $v3,
        'privacy without authentication' => ['snmp_password' => '', 'snmp_password_confirm' => '', 'snmp_auth_protocol' => '[None]', 'snmp_priv_protocol' => 'AES',
            'snmp_priv_passphrase' => 'privpass1', 'snmp_priv_passphrase_confirm' => 'privpass1'] + $v3,
    ];
    foreach ($cases as $name => $fields) {
        $response = post('/utilities/notification-receivers/7/edit', ['notification_receiver' => $fields]);
        expect($response->getStatusCode())->toBe(422, $name);
        foreach (['typed-anyway', 'authpass', 'privpass'] as $secret) {
            expect((string) $response->getContent())->not->toInclude($secret, $name);
        }
    }
    // A new receiver has nothing to keep.
    expect(post('/utilities/notification-receivers/new', ['notification_receiver' => $keep])->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([])
        ->and(post('/utilities/notification-receivers/7/edit', ['notification_receiver' => ['revision' => 'stale'] + $keep])->getStatusCode())->toBe(409);
});

test('valid submissions save through the store', function (): void {
    $saved = post('/utilities/notification-receivers/7/edit', ['notification_receiver' => ['keep_credentials' => 'keep', 'disabled' => '1', 'notes' => "line 1\nline 2"] + FIELDS]);
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/utilities/notification-receivers/7/edit?saved=1');
    [$actor, $id, $change, $revision] = $this->writes[0];
    expect([$actor, $id, $revision, $change->keepCredentials])->toBe([42, 7, REVISION, true])
        ->and(array_intersect_key($change->settings, ['disabled' => 1, 'snmp_port' => 1, 'notes' => 1]))->toBe(['disabled' => true, 'snmp_port' => 162, 'notes' => "line 1\nline 2"]);

    $created = post('/utilities/notification-receivers/new', ['notification_receiver' => ['snmp_community' => 'public'] + FIELDS]);
    expect($created->headers->get('Location'))->toBe('/utilities/notification-receivers/8/edit?saved=1')
        ->and([$this->writes[1][1], $this->writes[1][3], $this->writes[1][2]->keepCredentials])->toBe([null, null, false])
        ->and($this->writes[1][2]->resolve([])['snmp_community'])->toBe('public');
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => 'http://localhost']));
}
