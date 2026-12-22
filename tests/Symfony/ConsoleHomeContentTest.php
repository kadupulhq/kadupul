<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Application\Port\ConsoleHomeContent;
use Kadupul\Platform\Application\Port\ProductVersion;
use Kadupul\Platform\Application\Query\ViewConsoleHome;
use Kadupul\Platform\Application\ReadModel\ConsoleHomeContent as Content;
use Kadupul\Platform\Application\ReadModel\ProductRelease;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyBrowserWorker;
use Kadupul\Platform\Infrastructure\Legacy\LegacyConsoleHomeContent;
use Kadupul\Platform\Infrastructure\Symfony\Controller\ConsoleHomeController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

final class ConsoleHomeContentTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kadupul-console-home-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/include', 0700, true);
        file_put_contents($this->root . '/include/config.php', "<?php\n\$url_path = '/';\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function malformedOutput(): array
    {
        $chrome = ['title' => '', 'tabs' => '', 'graph_tabs' => '', 'breadcrumb' => '', 'login' => '', 'menu' => ''];

        return [
            'no navigation parts' => [['chrome' => []], 'Invalid console navigation output.'],
            'a navigation part that is not markup' => [['chrome' => array_replace($chrome, ['menu' => null])], 'Invalid console navigation output.'],
            'an extension fragment that is missing' => [['chrome' => $chrome, 'head' => '', 'before' => '', 'after' => ''], 'Invalid console extension output.'],
        ];
    }

    /** @param array<string, mixed> $output */
    #[DataProvider('malformedOutput')]
    public function testMalformedWorkerOutputIsNeverRendered(array $output, string $message): void
    {
        $runner = $this->createMock(BrowserWorkerRunner::class);
        $runner->method('run')->willReturn(['full_page' => true, 'header_content' => false] + $output);
        $content = new LegacyConsoleHomeContent(new LegacyBrowserWorker($runner, new RequestStack(), new InstallationConfiguration($this->root)));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        $content->forActor(new Actor(9, 'operator'));
    }

    public function testContentWithoutExtensionsRendersNoFragmentsOrPolicies(): void
    {
        $actor = new Actor(9, 'operator');
        $authenticated = $this->createMock(AuthenticatedAccess::class);
        $authenticated->method('authenticatedActor')->willReturn($actor);
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn($actor);
        $content = $this->createMock(ConsoleHomeContent::class);
        $content->method('forActor')->willReturn(new Content(true, null));
        $version = $this->createMock(ProductVersion::class);
        $version->method('release')->willReturn(new ProductRelease('1.0.0'));
        $rendered = [];
        $twig = $this->createMock(Environment::class);
        $twig->method('render')->willReturnCallback(static function (string $template, array $context) use (&$rendered): string {
            $rendered = [$template, array_map('strval', $context['compatibility']), $context['chrome']];

            return 'page';
        });

        $response = (new ConsoleHomeController())(new ViewConsoleHome($authenticated, $console, $content, $version), $twig);

        self::assertSame(['platform/console_home.html.twig', ['head' => '', 'before' => '', 'after' => '', 'bottom' => ''], []], $rendered);
        self::assertSame('page', $response->getContent());
    }
}
