<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\HelpPageLocation;

use Kadupul\Platform\Application\Query\LocateHelpPage;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\PlatformConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyHelpTopics;
use Kadupul\Platform\Infrastructure\Legacy\OnlineHelp;

// help.php's page-help lookup, carried from the Pest cases that ran help.php:
// Local Page Help Only serves HTML under docs/ by base name, and online help
// maps the page to a fixed documentation route without fetching anything.

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/kadupul-help-' . bin2hex(random_bytes(6));
    mkdir($this->root . '/include', 0700, true);
    mkdir($this->root . '/docs', 0700);
    file_put_contents($this->root . '/include/config.php', "<?php\n\$url_path = '/kadupul/';\n");
    file_put_contents($this->root . '/docs/Graphs.html', '<html></html>');
    file_put_contents($this->root . '/secret.html', '<html></html>');
});

afterEach(function (): void {
    foreach (['include/config.php', 'docs/Graphs.html', 'secret.html'] as $file) {
        unlink($this->root . '/' . $file);
    }
    rmdir($this->root . '/include');
    rmdir($this->root . '/docs');
    rmdir($this->root);
});

function locate(string $requested, string $localDocumentation = 'on'): array
{
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $pdo->prepare("INSERT INTO settings VALUES ('local_documentation', ?)")->execute([$localDocumentation]);
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $topics = new LegacyHelpTopics(
        PlatformConfiguration::fromBootstrap(test()->root . '/include', 1, '/kadupul/', 'Linux'),
        $database,
        new InstallationConfiguration(test()->root),
        new OnlineHelp(),
    );
    $location = (new LocateHelpPage($topics))($requested);

    return [$location->page, $location->location];
}

test('a hosted docs page is returned by its name', function (): void {
    expect(locate('Graphs.html'))->toBe(['Graphs.html', '/kadupul/docs/Graphs.html']);
});

test('a page missing from docs is not reachable', function (): void {
    expect(locate('Missing.html'))->toBe(['Missing.html', null]);
});

test('traversal is confined to docs by base name', function (): void {
    expect(locate('../secret.html'))->toBe(['secret.html', null])
        ->and(locate('../../docs/Graphs.html'))->toBe(['Graphs.html', '/kadupul/docs/Graphs.html']);
});

test('online help uses fixed routes', function (): void {
    expect(locate('Graphs.html', '')[1])->toBe('https://kadupul.org/concepts/how-graphs-are-drawn/')
        ->and(locate('Unknown.html', '')[1])->toBe('https://kadupul.org/map/')
        ->and(locate('Settings-Auth.html', '')[1])->toBe('https://kadupul.org/reference/settings/');
});

test('the lookup never fetches a url', function (): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/src/Platform/Infrastructure/Legacy/LegacyHelpTopics.php');
    expect($source)->toBeString()
        ->not->toContain('cacti_http(')
        ->not->toContain('file_get_contents(');
});
