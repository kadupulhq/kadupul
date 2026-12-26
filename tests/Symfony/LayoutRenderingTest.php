<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LayoutRendering;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\RealmGrants;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Asset\CompiledAssetManifest;
use Kadupul\Platform\Infrastructure\Asset\CompiledAssetVersionStrategy;
use Kadupul\Platform\Infrastructure\Asset\LegacyAssetPackage;
use Kadupul\Platform\Infrastructure\Symfony\InstallationContext;
use Kadupul\Platform\Infrastructure\Symfony\ThemeStylesheet;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

// The request base path is /kadupul under app.php but /kadupul/public under
// public/index.php; installation URLs must not follow it.
test('console page carries theme menu and legacy hooks', function (string $frontController): void {
    $request = request('/inventory/devices/new', $frontController);
    $session = new Session(new MockArraySessionStorage());
    $session->getFlashBag()->add('notice', '<b>Saved</b>');
    $request->setSession($session);
    $xpath = render(new Actor(7, 'operator'), [3, 14], 'paper-plane', $request);

    $stylesheet = $xpath->query('//head/link[@rel="stylesheet"]')->item(0);
    expect($stylesheet)->not->toBeNull()
        ->and($stylesheet->getAttribute('href'))->toMatch('~\A/kadupul/(?:include/themes/paper-plane/main\.css\?[0-9a-f]{32}|public/assets/include/themes/paper-plane/main-[A-Za-z0-9_-]+\.css)\z~');
    foreach (['cactiPageHead', 'tabs', 'cactiContent', 'navigation', 'navigation_right'] as $id) {
        expect($xpath->query('//*[@id="' . $id . '"]')->length)->toBe(1, $id);
    }
    expect($xpath->query('//header[@id="cactiPageHead" and not(@role)]')->length)->toBe(1, 'the page head is a native banner landmark')
        ->and($xpath->query('//*[@id="main" or @id="nav"]')->length)->toBe(0, 'themes hide #main and #nav submenus until legacy JavaScript runs')
        ->and($xpath->query('//nav[@id="navigation" and contains(@class, "cactiConsoleNavigationArea")]')->length)->toBe(1)
        ->and($xpath->query('//div[@id="navigation_right" and contains(@class, "cactiConsoleContentArea")]/main')->length)->toBe(1)
        ->and(texts($xpath, '//li[@class="menuitem"]/span[@class="menu_parent"]'))->toBe(['Main Console', 'Create', 'Management', 'Data Collection', 'Presets'])
        ->and(array_map(static fn(\DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($xpath->query('//nav[@id="navigation"]//a'))))->toBe(['/kadupul/index.php', '/kadupul/app.php/inventory/devices/new', '/kadupul/host.php', '/kadupul/sites.php', '/kadupul/app.php/management/data-sources', '/kadupul/app.php/data-collection/collectors', '/kadupul/cdef.php', '/kadupul/vdef.php', '/kadupul/about.php']);
    $current = $xpath->query('//a[@aria-current="page"]');
    expect($current->length)->toBe(1)
        ->and($current->item(0)->textContent)->toBe('New Device')
        ->and($current->item(0)->getAttribute('class'))->toBe('pic selected')
        ->and(texts($xpath, '//*[@role="status"]/p[@class="flash-notice"]'))->toBe(['<b>Saved</b>'])
        ->and($xpath->query('//b')->length)->toBe(0)
        ->and($xpath->query('//script')->length)->toBe(0);
})->with(frontControllers(...));

test('account without console realm gets theme but no menu', function (): void {
    $xpath = render(null, [3], 'modern', request('/about'));

    $sheets = array_map(
        static fn(\DOMElement $link): string => (string) preg_replace('~^/kadupul/(?:public/assets/)?|\?.*$|-[A-Za-z0-9_-]{7}(?=\.css$)~', '', $link->getAttribute('href')),
        iterator_to_array($xpath->query('//head/link[@rel="stylesheet"]')),
    );
    expect($sheets)->toBe(['include/themes/modern/main.css', 'include/static-page.css'], 'The shared sheet overrides the theme, so it comes last.')
        ->and($xpath->query('//*[@id="navigation"]')->length)->toBe(0)
        ->and($xpath->query('//*[@role="status"]')->length)->toBe(0)
        ->and($xpath->query('//*[@id="navigation_right"]/main')->length)->toBe(1);
});

function frontControllers(): iterable
{
    yield 'repository root' => ['app.php'];
    yield 'public directory' => ['public/index.php'];
}

dataset('url paths', function (): iterable {
    yield 'root' => ['/', '/host.php'];
    yield 'sub-path' => ['/kadupul/', '/kadupul/host.php'];
    yield 'no trailing slash' => ['/kadupul', '/kadupul/host.php'];
    yield 'missing' => [null, '/host.php'];
    yield 'relative' => ['kadupul/', '/host.php'];
    yield 'protocol relative' => ['//evil.example/', '/host.php'];
    yield 'absolute URL' => ['https://evil.example/', '/host.php'];
    yield 'backslash' => ['/\\evil.example/', '/host.php'];
    yield 'query' => ['/kadupul/?x=', '/host.php'];
    yield 'control character' => ["/kadupul\n/", '/host.php'];
    yield 'not a string' => [['/'], '/host.php'];
});

test('installation paths use only a valid configured url path', function (mixed $urlPath, string $expected): void {
    $values = $urlPath === null ? ['collector_id' => 1] : ['collector_id' => 1, 'url_path' => $urlPath];
    foreach (frontControllers() as [$frontController]) {
        expect(context($values, $frontController)->path('host.php'))->toBe($expected);
    }
})->with('url paths');

test('unreadable configuration uses the root', function (): void {
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willThrowException(new \RuntimeException('Installation configuration is required.'));
    $requests = new RequestStack();
    $requests->push(request('/links', 'public/index.php'));

    expect((new InstallationContext($configuration, $requests))->path('about.php'))->toBe('/about.php');
});

test('theme follows user then system setting and installed directories', function (): void {
    $root = installation();
    try {
        $actor = new Actor(7, 'operator');
        expect(theme($root, $actor, 'dark', 'modern')->path())->toBe('include/themes/dark/main.css')
            ->and(theme($root, $actor, '../../etc', 'modern')->path())->toBe('include/themes/modern/main.css')
            ->and(theme($root, $actor, '', 'dark')->path())->toBe('include/themes/dark/main.css')
            ->and(theme($root, $actor, 'missing', 'missing')->path())->toBe('include/themes/modern/main.css')
            ->and(theme($root, null, 'dark', 'dark')->path())->toBe('include/themes/modern/main.css');
        // A firewall actor, such as a guest on a guest page, is used without re-authenticating the session.
        $refusing = new class implements AuthenticatedAccess {
            public function authenticatedActor(): ?Actor
            {
                throw new \LogicException('The firewall actor must be used.');
            }
        };
        $security = new class ($actor) implements \Kadupul\IdentityAccess\Contract\SecurityActor {
            public function __construct(private ?Actor $actor) {}

            public function current(): ?Actor
            {
                return $this->actor;
            }
        };
        expect((new ThemeStylesheet($refusing, database('dark', 'modern'), $root, $security))->path())->toBe('include/themes/dark/main.css');
        // Without a firewall actor, a session that cannot be authenticated
        // (a revoked or unreadable one) is no account: the default theme applies.
        $unreadable = new class implements AuthenticatedAccess {
            public function authenticatedActor(): ?Actor
            {
                throw new \RuntimeException('The session could not be read.');
            }
        };
        $anonymous = new class implements \Kadupul\IdentityAccess\Contract\SecurityActor {
            public function current(): ?Actor
            {
                return null;
            }
        };
        expect((new ThemeStylesheet($unreadable, database('dark', 'dark'), $root, $anonymous))->path())->toBe('include/themes/modern/main.css');
    } finally {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($root);
    }
});

// AssetMapper's default package emits a digested /assets/ URL even before
// asset-map:compile has run, and nothing serves that URL. The legacy
// package keeps the documented compiled-or-?md5 contract.
test('legacy asset package uses compiled manifest then uncompiled fallback', function (string $frontController): void {
    $root = installation();
    $package = static fn(): LegacyAssetPackage => new LegacyAssetPackage(new CompiledAssetVersionStrategy(
        new CompiledAssetManifest($root . '/public/assets/manifest.json', 'public'),
        $root,
    ), context(['url_path' => '/kadupul/'], $frontController));
    try {
        expect($package()->getUrl('include/themes/dark/main.css'))->toBe('/kadupul/include/themes/dark/main.css?' . md5('body{}dark'))
            ->and($package()->getUrl('include/themes/absent/main.css'))->toBe('/kadupul/include/themes/absent/main.css')
            ->and($package()->getUrl('include/../include/themes/dark/main.css'))->toBe('/kadupul/include/../include/themes/dark/main.css');

        mkdir($root . '/public/assets', 0700, true);
        file_put_contents($root . '/public/assets/manifest.json', json_encode(['include/themes/dark/main.css' => '/assets/include/themes/dark/main-3f9a.css']));
        expect($package()->getUrl('include/themes/dark/main.css'))->toBe('/kadupul/public/assets/include/themes/dark/main-3f9a.css')
            ->and($package()->getUrl('include/themes/modern/main.css'))->toBe('/kadupul/include/themes/modern/main.css?' . md5('body{}modern'));
    } finally {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($root);
    }
})->with(frontControllers(...));

test('kernel asset packages differ on uncompiled installations', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->set(LegacyConfiguration::class, configuration(['collector_id' => 1, 'url_path' => '/kadupul/']));
        $container->get('request_stack')->push(request('/graph-definitions/vdefs'));
        if (is_file($kernel->getProjectDir() . '/public/assets/manifest.json')) {
            $this->markTestSkipped('This checkout has compiled assets.');
        }
        $twig = $container->get('twig');
        expect($twig->createTemplate("{{ asset('include/themes/modern/main.css') }}")->render())->toMatch('~\A/kadupul/assets/include/themes/modern/main-[A-Za-z0-9_-]+\.css\z~')
            ->and($twig->createTemplate("{{ asset('include/themes/modern/main.css', 'legacy') }}")->render())->toBe('/kadupul/include/themes/modern/main.css?' . md5_file($kernel->getProjectDir() . '/include/themes/modern/main.css'));
    } finally {
        $kernel->shutdown();
    }
});

/** @param list<int> $realms */
function render(?Actor $consoleActor, array $realms, string $theme, Request $request): \DOMXPath
{
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $session = session($consoleActor, $realms);
        $container->set(ConsoleAccess::class, $session);
        $container->set(AuthenticatedAccess::class, $session);
        $container->set(DatabaseConnection::class, database($theme, 'modern'));
        $container->set(LegacyConfiguration::class, configuration(['collector_id' => 1, 'url_path' => '/kadupul/']));
        $container->get('request_stack')->push($request);
        $html = $container->get('twig')->render('graph_definition/vdefs.html.twig', [
            'rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'criteria' => new \Kadupul\GraphDefinition\Domain\VdefListCriteria(),
        ]);
    } finally {
        $kernel->shutdown();
    }
    $document = new \DOMDocument();
    expect($document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING))->toBeTrue();

    return new \DOMXPath($document);
}

function request(string $route, string $frontController = 'app.php'): Request
{
    return Request::create('http://localhost/kadupul/' . $frontController . $route, 'GET', [], [], [], [
        'SCRIPT_NAME' => '/kadupul/' . $frontController,
        'SCRIPT_FILENAME' => dirname(__DIR__, 2) . '/' . $frontController,
    ]);
}

/** @param array<string, mixed> $values */
function configuration(array $values): LegacyConfiguration
{
    return new class ($values) implements LegacyConfiguration {
        public function __construct(private array $values) {}

        public function values(): array
        {
            return $this->values;
        }
    };
}

/** @param array<string, mixed> $values */
function context(array $values, string $frontController): InstallationContext
{
    $requests = new RequestStack();
    $requests->push(request('/links', $frontController));

    return new InstallationContext(configuration($values), $requests);
}

/** The console actor and its realm grants come from one adapter, as in production. */
function session(?Actor $consoleActor, array $realms): object
{
    return new class ($consoleActor, $realms) implements ConsoleAccess, AuthenticatedAccess, RealmGrants {
        public function __construct(private ?Actor $consoleActor, private array $realms) {}

        public function consoleActor(): ?Actor
        {
            return $this->consoleActor;
        }

        public function authenticatedActor(): ?Actor
        {
            return new Actor(7, 'operator');
        }

        public function canManageDevices(Actor $actor): bool
        {
            return false;
        }

        public function grantedRealms(Actor $actor, array $realmIds): array
        {
            return array_values(array_intersect($realmIds, [8, ...$this->realms]));
        }
    };
}

function theme(string $root, ?Actor $actor, string $userTheme, string $systemTheme): ThemeStylesheet
{
    $access = new class ($actor) implements AuthenticatedAccess {
        public function __construct(private ?Actor $actor) {}

        public function authenticatedActor(): ?Actor
        {
            return $this->actor;
        }
    };

    return new ThemeStylesheet($access, database($userTheme, $systemTheme), $root);
}

function installation(): string
{
    $root = sys_get_temp_dir() . '/kadupul-theme-' . bin2hex(random_bytes(6));
    foreach (['modern', 'dark'] as $theme) {
        mkdir($root . '/include/themes/' . $theme, 0700, true);
        file_put_contents($root . '/include/themes/' . $theme . '/main.css', 'body{}' . $theme);
    }

    return $root;
}

function database(string $userTheme, string $systemTheme): DatabaseConnection
{
    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $pdo->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
    $pdo->prepare("INSERT INTO settings VALUES ('selected_theme', ?)")->execute([$systemTheme]);
    $pdo->prepare("INSERT INTO settings_user VALUES (7, 'selected_theme', ?)")->execute([$userTheme]);

    return new class ($pdo) implements DatabaseConnection {
        public function __construct(private \PDO $pdo) {}

        public function get(): \PDO
        {
            return $this->pdo;
        }
    };
}

/** @return list<string> */
function texts(\DOMXPath $xpath, string $query): array
{
    return array_map(static fn(\DOMNode $node): string => $node->textContent, iterator_to_array($xpath->query($query)));
}
