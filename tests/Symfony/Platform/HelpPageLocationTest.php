<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform;

use Kadupul\Platform\Application\Query\LocateHelpPage;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\PlatformConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyHelpTopics;
use PHPUnit\Framework\TestCase;

/**
 * help.php's page-help lookup, carried from the Pest cases that ran help.php:
 * Local Page Help Only serves HTML under docs/ by base name, and online help
 * maps the page to a fixed documentation route without fetching anything.
 */
final class HelpPageLocationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kadupul-help-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/include', 0700, true);
        mkdir($this->root . '/docs', 0700);
        file_put_contents($this->root . '/include/config.php', "<?php\n\$url_path = '/kadupul/';\n");
        file_put_contents($this->root . '/docs/Graphs.html', '<html></html>');
        file_put_contents($this->root . '/secret.html', '<html></html>');
    }

    protected function tearDown(): void
    {
        foreach (['include/config.php', 'docs/Graphs.html', 'secret.html'] as $file) {
            unlink($this->root . '/' . $file);
        }
        rmdir($this->root . '/include');
        rmdir($this->root . '/docs');
        rmdir($this->root);
    }

    private function locate(string $requested, string $localDocumentation = 'on'): array
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $pdo->prepare("INSERT INTO settings VALUES ('local_documentation', ?)")->execute([$localDocumentation]);
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $topics = new LegacyHelpTopics(PlatformConfiguration::fromBootstrap($this->root . '/include', 1, '/kadupul/', 'Linux'), $database, new InstallationConfiguration($this->root));
        $location = (new LocateHelpPage($topics))($requested);

        return [$location->page, $location->location];
    }

    public function testAHostedDocsPageIsReturnedByItsName(): void
    {
        self::assertSame(['Graphs.html', '/kadupul/docs/Graphs.html'], $this->locate('Graphs.html'));
    }

    public function testAPageMissingFromDocsIsNotReachable(): void
    {
        self::assertSame(['Missing.html', null], $this->locate('Missing.html'));
    }

    public function testTraversalIsConfinedToDocsByBaseName(): void
    {
        self::assertSame(['secret.html', null], $this->locate('../secret.html'));
        self::assertSame(['Graphs.html', '/kadupul/docs/Graphs.html'], $this->locate('../../docs/Graphs.html'));
    }

    public function testOnlineHelpUsesFixedRoutes(): void
    {
        self::assertSame('https://kadupul.org/concepts/how-graphs-are-drawn/', $this->locate('Graphs.html', '')[1]);
        self::assertSame('https://kadupul.org/map/', $this->locate('Unknown.html', '')[1]);
        self::assertSame('https://kadupul.org/reference/settings/', $this->locate('Settings-Auth.html', '')[1]);
    }

    public function testTheLookupNeverFetchesAUrl(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Platform/Infrastructure/Legacy/LegacyHelpTopics.php');
        self::assertIsString($source);
        self::assertStringNotContainsString('cacti_http(', $source);
        self::assertStringNotContainsString('file_get_contents(', $source);
    }
}
