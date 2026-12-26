<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Translation;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Inventory\Application\Port\DeviceDetailsReader;
use Kadupul\Inventory\Application\Port\DeviceEditor;
use Kadupul\Inventory\Application\Port\SiteEditor;
use Kadupul\Inventory\Application\ReadModel\DeviceDetails;
use Kadupul\Inventory\Application\ReadModel\DeviceSummary;
use Kadupul\Inventory\Domain\Device;
use Kadupul\Inventory\Domain\Site;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\LocaleSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

function database(array $settings): DatabaseConnection
{
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    foreach ($settings as $name => $value) {
        $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute([$name, $value]);
    }
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    return $database;
}

test('locale precedence', function (array $settings, ?string $forced, ?string $user, string $browser, string $expected): void {
    $preference = $this->createMock(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn($user);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['forced_locale' => $forced]);
    $subscriber = new LocaleSubscriber($preference, database($settings), $configuration);
    $request = Request::create('/inventory/sites', 'GET', ['language' => 'fr', '_locale' => 'fr'], ['Cacti' => 'fixture']);
    $request->attributes->set('_route', 'inventory_sites');
    $request->headers->set('Accept-Language', $browser);
    $subscriber->onRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    expect($request->attributes->get('_locale'))->toBe($expected);
    $request = Request::create('/inventory/sites/new', 'GET', ['language' => 'fr', '_locale' => 'fr'], ['Cacti' => 'fixture']);
    $request->attributes->set('_route', 'inventory_site_create');
    $request->headers->set('Accept-Language', $browser);
    $subscriber->onRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    expect($request->attributes->get('_locale'))->toBe($expected);
})->with('preferences');

dataset('preferences', function (): iterable {
    yield 'disabled wins' => [['i18n_language_support' => '0'], 'fr-FR', 'fr', 'fr', 'en'];
    yield 'forced wins' => [[], 'fr_FR', 'en-US', 'en', 'fr'];
    yield 'user wins' => [[], null, 'en-US', 'fr', 'en'];
    yield 'browser weights' => [[], null, null, 'en;q=0.2,fr-FR;q=0.9', 'fr'];
    yield 'unsupported user falls through' => [[], null, '../../secrets', 'fr-BE', 'fr'];
    yield 'Canadian French browser' => [[], null, null, 'fr-CA', 'fr_CA'];
    yield 'default without detection' => [['i18n_auto_detection' => '0', 'i18n_default_language' => 'fr-FR'], null, null, 'en', 'fr'];
    yield 'shipped Finnish browser selects Finnish' => [[], null, null, 'fi', 'fi_FI'];
    yield 'unsupported browser uses default' => [['i18n_default_language' => 'fr'], null, null, 'is', 'fr'];
    yield 'English fallback and ignored query' => [[], null, null, 'is', 'en'];
});

test('vdef routes use configured locale', function (): void {
    $preference = $this->createMock(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn(null);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['forced_locale' => 'fr-FR']);
    $subscriber = new LocaleSubscriber($preference, database([]), $configuration);
    $request = Request::create('/graph-definitions/vdefs', 'GET', [], ['Cacti' => 'fixture']);
    $request->attributes->set('_route', 'graph_vdefs');
    $request->headers->set('Accept-Language', 'en');

    $subscriber->onRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

    expect($request->attributes->get('_locale'))->toBe('fr');
});

test('snmp option routes use configured locale', function (string $route): void {
    $preference = $this->createMock(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn(null);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['forced_locale' => 'fr-FR']);
    $subscriber = new LocaleSubscriber($preference, database([]), $configuration);
    $request = Request::create('/automation/snmp-options/new', 'GET', [], ['Cacti' => 'fixture']);
    $request->attributes->set('_route', $route);
    $request->headers->set('Accept-Language', 'en');

    $subscriber->onRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

    expect($request->attributes->get('_locale'))->toBe('fr');
})->with('snmp option routes');

dataset('snmp option routes', function (): iterable {
    foreach (['automation_snmp_option_create', 'automation_snmp_option_edit', 'automation_snmp_entry_create', 'automation_snmp_entry_edit', 'automation_snmp_entry_delete', 'automation_snmp_entry_move', 'automation_snmp_option_action', 'automation_snmp_options_legacy'] as $route) {
        yield $route => [$route];
    }
});

test('notification receiver routes use configured locale', function (string $route): void {
    $preference = $this->createMock(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn(null);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['forced_locale' => 'fr-FR']);
    $subscriber = new LocaleSubscriber($preference, database([]), $configuration);
    $request = Request::create('/utilities/notification-receivers/new', 'GET', [], ['Cacti' => 'fixture']);
    $request->attributes->set('_route', $route);
    $request->headers->set('Accept-Language', 'en');

    $subscriber->onRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

    expect($request->attributes->get('_locale'))->toBe('fr');
})->with('notification receiver routes');

dataset('notification receiver routes', function (): iterable {
    yield 'create' => ['notification_receiver_create'];
    yield 'edit' => ['notification_receiver_edit'];
});

test('discovery network routes use configured locale', function (string $route): void {
    $preference = $this->createMock(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn(null);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['forced_locale' => 'fr-FR']);
    $subscriber = new LocaleSubscriber($preference, database([]), $configuration);
    $request = Request::create('/automation/networks/new', 'GET', [], ['Cacti' => 'fixture']);
    $request->attributes->set('_route', $route);
    $request->headers->set('Accept-Language', 'en');

    $subscriber->onRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

    expect($request->attributes->get('_locale'))->toBe('fr');
})->with('discovery network routes');

dataset('discovery network routes', function (): iterable {
    yield 'create' => ['automation_network_create'];
    yield 'edit' => ['automation_network_edit'];
});

test('actual installation configuration selects locale', function (string $source, string $expected): void {
    $directory = sys_get_temp_dir() . '/kadupul-locale-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    try {
        file_put_contents($directory . '/include/config.php', "<?php\n" . $source);
        $configuration = new InstallationConfiguration($directory);
        $preference = $this->createMock(LocalePreference::class);
        $preference->method('preferredLocale')->willReturn('en-US');
        $subscriber = new LocaleSubscriber($preference, database([]), $configuration);
        $request = Request::create('/inventory/sites', 'GET', [], ['Cacti' => 'fixture']);
        $request->attributes->set('_route', 'inventory_sites');
        $request->headers->set('Accept-Language', 'en-US');
        $subscriber->onRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
        expect($request->attributes->get('_locale'))->toBe($expected)
            ->and(defined('CACTI_VERSION'))->toBeFalse();
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
})->with('installation locales');

dataset('installation locales', function (): iterable {
    yield 'scalar overrides user and browser' => ['$i18n_force_language = "fr-FR";', 'fr'];
    yield 'null preserves preference' => ['$i18n_force_language = null;', 'en'];
    yield 'unset preserves preference' => ['', 'en'];
});

test('french form escapes data translates validation and resets locale', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['forced_locale' => 'fr-FR']);
        $container->set(LegacyConfiguration::class, $configuration);
        $container->set(DatabaseConnection::class, database([]));
        $actor = new Actor(42, 'operator');
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->method('canManageDevices')->willReturn(true);
        $container->set(ConsoleAccess::class, $access);
        $site = new Site(12, '<script>site</script>', '');
        $editor = $this->createMock(SiteEditor::class);
        $editor->method('find')->willReturn($site);
        $editor->expects($this->never())->method('save');
        $container->set(SiteEditor::class, $editor);
        $path = '/inventory/sites/12/edit';
        $response = $kernel->handle(Request::create($path, 'GET', [], ['Cacti' => 'fixture']));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('<html lang="fr">')
            ->and($response->getContent())->toContain('Enregistrer le site')
            ->and($response->getContent())->toContain('Modifier &lt;script&gt;site&lt;/script&gt;')
            ->and($response->getContent())->toContain('>Nom</label>');
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent());
        $token = (new \DOMXPath($document))->evaluate('string(//input[@name="site_edit[_token]"]/@value)');
        $request = Request::create($path, 'POST', ['site_edit' => ['name' => '', 'notes' => '', 'revision' => $site->revision(), '_token' => $token]], ['Cacti' => 'fixture']);
        $request->headers->set('Origin', 'http://localhost');
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe(422)
            ->and($response->getContent())->toContain('Le nom doit contenir');
        $response = $kernel->handle(Request::create($path));
        expect($response->getContent())->toContain('<html lang="en">')
            ->and($response->getContent())->toContain('Save site')
            ->and(defined('CACTI_VERSION'))->toBeFalse();
    } finally {
        $kernel->shutdown();
    }
});

test('french device presentation preserves data and command values', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['forced_locale' => 'fr-FR']);
        $container->set(LegacyConfiguration::class, $configuration);
        $container->set(DatabaseConnection::class, database([]));
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $access->method('canManageDevices')->willReturn(true);
        $container->set(ConsoleAccess::class, $access);
        $summary = new DeviceSummary(12, '<script>router</script>', 'router.invalid', false, 'Up', 'Enabled', 'asset-1');
        $reader = $this->createMock(DeviceDetailsReader::class);
        $reader->method('findVisible')->willReturnOnConsecutiveCalls(
            new DeviceDetails($summary, '<notes>', 9, 'Unassigned'),
            new DeviceDetails($summary, '', 0, null),
            new DeviceDetails($summary, '', 9, null)
        );
        $container->set(DeviceDetailsReader::class, $reader);
        foreach (['Unassigned', 'Non affecté', 'Indisponible'] as $site) {
            $response = $kernel->handle(Request::create('/inventory/devices/12', 'GET', [], ['Cacti' => 'fixture']));
            expect($response->getStatusCode())->toBe(200)
                ->and($response->getContent())->toContain('<html lang="fr">')
                ->and($response->getContent())->toContain('<dd>' . $site . '</dd>')
                ->and($response->getContent())->toContain('<dd>Disponible</dd>')
                ->and($response->getContent())->toContain('<dd>Enabled</dd>')
                ->and($response->getContent())->toContain('&lt;script&gt;router&lt;/script&gt;');
        }
        $device = new Device(12, '<script>router</script>', 'router.invalid', '', true, 'Enabled', 'asset-1');
        $editor = $this->createMock(DeviceEditor::class);
        $editor->method('findVisible')->willReturn($device);
        $editor->expects($this->once())->method('save')->with(42, $this->callback(static fn(Device $saved): bool => !$saved->enabled() && $saved->location() === 'Enabled'), $device->revision());
        $container->set(DeviceEditor::class, $editor);
        $sites = $this->createMock(\Kadupul\Inventory\Application\Port\SiteAssignmentCatalog::class);
        $sites->method('sites')->willReturn([7 => 'Paris']);
        $container->set(\Kadupul\Inventory\Application\Port\SiteAssignmentCatalog::class, $sites);
        $path = '/inventory/devices/12/edit';
        $response = $kernel->handle(Request::create($path, 'GET', [], ['Cacti' => 'fixture']));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('Enregistrer l’appareil')
            ->and($response->getContent())->toContain('>Collecte</label>')
            ->and($response->getContent())->toContain('value="enabled" selected="selected">Activé')
            ->and($response->getContent())->toContain('value="disabled">Désactivé');
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent());
        $token = (new \DOMXPath($document))->evaluate('string(//input[@name="device_edit[_token]"]/@value)');
        $fields = ['snmp' => ['keep_credentials' => 'keep'] + \Kadupul\Inventory\Domain\DeviceSnmpConfiguration::PUBLIC_DEFAULTS + \Kadupul\Inventory\Domain\DeviceSnmpConfiguration::CREDENTIAL_DEFAULTS, 'polling' => \Kadupul\Inventory\Domain\DevicePolling::DEFAULTS, 'site_id' => '0', 'description' => '', 'hostname' => 'router.invalid', 'notes' => '', 'location' => 'Enabled', 'external_id' => 'asset-1', 'enabled' => 'disabled', 'revision' => $device->revision(), '_token' => $token];
        foreach (['on', 'unexpected', '', null, ['enabled']] as $invalidChoice) {
            $invalidFields = $fields;
            $invalidFields['description'] = 'Router';
            $invalidFields['enabled'] = $invalidChoice;
            if ($invalidChoice === null) {
                unset($invalidFields['enabled']);
            }
            $request = Request::create($path, 'POST', ['device_edit' => $invalidFields], ['Cacti' => 'fixture']);
            $request->headers->set('Origin', 'http://localhost');
            $response = $kernel->handle($request);
            expect($response->getStatusCode())->toBe(422)
                ->and(substr_count($response->getContent(), 'Choisissez si la collecte est activée ou désactivée.'))->toBe(1)
                ->and($response->getContent())->not->toContain('The selected choice is invalid.');
        }
        $injected = array_replace($fields, ['description' => 'Router']);
        $injected['polling']['snmp_password'] = 'not-authorized';
        $request = Request::create($path, 'POST', ['device_edit' => $injected], ['Cacti' => 'fixture']);
        $request->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($request)->getStatusCode())->toBe(422);
        foreach ([['', 422], ['Router', 303]] as [$name, $expectedStatus]) {
            $fields['description'] = $name;
            $request = Request::create($path, 'POST', ['device_edit' => $fields], ['Cacti' => 'fixture']);
            $request->headers->set('Origin', 'http://localhost');
            $response = $kernel->handle($request);
            expect($response->getStatusCode())->toBe($expectedStatus);
            if ($expectedStatus === 422) {
                expect($response->getContent())->toContain('Le nom doit contenir de 1 à 150 caractères.');
            }
        }
    } finally {
        $kernel->shutdown();
    }
});
