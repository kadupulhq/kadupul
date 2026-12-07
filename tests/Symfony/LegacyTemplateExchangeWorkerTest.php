<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Application\Port\TemplateExchangeDenied;
use Kadupul\Platform\Application\ReadModel\ImportPreview;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Kadupul\Platform\Domain\TemplateExchange\ExportType;
use Kadupul\Platform\Domain\TemplateExchange\ImportKind;
use Kadupul\Platform\Domain\TemplateExchange\ImportOptions;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyTemplateExchangeWorker;
use Kadupul\Platform\Infrastructure\Package\PackageRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The worker reports message codes and hash type keys; the adapter turns the
 * codes into the shipped gettext msgids and refuses any result it does not
 * recognise.
 */
final class LegacyTemplateExchangeWorkerTest extends TestCase
{
    public function testEveryMessageCodeNamesItsGlobalArraysText(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/include/global_arrays.php');
        foreach (LegacyTemplateExchangeWorker::MESSAGES as $code => $text) {
            self::assertMatchesRegularExpression('/^\s*' . $code . "\s*=> array\(\n\s*'message' => __\('" . preg_quote($text, '/') . "'\),$/m", $source, (string) $code);
        }
    }

    public function testEveryTypeKeyNamesItsHashTypeText(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/include/global_arrays.php');
        self::assertSame(1, preg_match('/\$hash_type_names = array\((.*?)\);/s', $source, $block));
        self::assertGreaterThan(0, preg_match_all("/'([a-z_]+)'\s*=> __\('([^']+)'\)/", $block[1], $pairs, PREG_SET_ORDER));
        self::assertSame(array_column($pairs, 2, 1), ImportPreview::TYPES);
    }

    /** include/config.php's define() is process-wide, so this runs alone. */
    #[RunInSeparateProcess]
    public function testTheVerifierUsesTheInstallationsExpandedSizeLimit(): void
    {
        $root = sys_get_temp_dir() . '/kadupul-expanded-limit-' . bin2hex(random_bytes(6));
        mkdir($root . '/include', 0700, true);
        file_put_contents($root . '/include/config.php', "<?php\n\$database_type = 'mysql';\ndefine('IMPORT_PACKAGE_MAX_EXPANDED_BYTES', 64);\n");
        $package = $root . '/large.xml.gz';
        file_put_contents($package, (string) gzencode(str_repeat('x', 65)));
        try {
            (new InstallationConfiguration($root))->packageVerifier()->verify($package);
            self::fail('The configured limit was not applied.');
        } catch (PackageRejected $rejected) {
            self::assertStringContainsString('expands beyond 64 bytes', $rejected->getMessage());
        } finally {
            unlink($package);
            unlink($root . '/include/config.php');
            rmdir($root . '/include');
            rmdir($root);
        }
    }

    public function testMessageCodesBecomeMsgidsOnceEach(): void
    {
        $worker = self::worker(['status' => 'ok', 'succeeded' => false, 'messages' => [16, 7, 16, 999], 'files' => []]);
        $outcome = $worker->import(42, ImportKind::Template, '/x', self::options(), [], []);

        self::assertFalse($outcome->succeeded);
        self::assertSame(['XML: Hash version does not exist.', 'XML parse error.', 'Message Not Found.'], $outcome->messages);

        $exported = self::worker(['status' => 'ok', 'xml' => '<cacti/>', 'errors' => 1, 'messages' => [28]])->export(43, ExportType::DeviceTemplate, 9, false);
        self::assertSame(['Device Template not found during Export.  Please run database repair script to identify.'], $exported->messages);
    }

    public function testAPreviewKeepsTypeKeysAndTemplateFileStatuses(): void
    {
        $preview = self::worker(['status' => 'ok', 'templates' => [self::row('host_template'), self::row('thold_template')], 'files' => [['name' => '/base/scripts/a.php', 'statuses' => ['found']]], 'messages' => []])
            ->preview(42, ImportKind::Template, '/x', self::options());

        self::assertSame(['host_template', 'thold_template'], array_column($preview->templates, 'type'));
        self::assertSame([['name' => '/base/scripts/a.php', 'statuses' => ['found']]], $preview->files);
    }

    /** @return iterable<string, array{array<string, mixed>, ImportKind}> */
    public static function invalidPreviews(): iterable
    {
        $ok = ['status' => 'ok', 'templates' => [], 'files' => [], 'messages' => []];
        yield 'message text instead of a code' => [['messages' => ['XML parse error.']] + $ok, ImportKind::Template];
        yield 'type that is display text' => [['templates' => [self::row('Device Template')]] + $ok, ImportKind::Template];
        yield 'package status on a template file' => [['files' => [['name' => 'a', 'statuses' => ['writable']]]] + $ok, ImportKind::Template];
        yield 'template status on a package file' => [['files' => [['name' => 'a', 'statuses' => ['found']]], 'package' => self::package()] + $ok, ImportKind::Package];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('invalidPreviews')]
    public function testAnUnrecognisedPreviewIsRefused(array $result, ImportKind $kind): void
    {
        $this->expectExceptionObject(new \RuntimeException('The import preview reported an invalid result.'));
        self::worker($result)->preview(42, $kind, '/x', self::options());
    }

    public function testRefusalsKeepTheirMeaning(): void
    {
        try {
            self::worker(['status' => 'denied'], false)->import(42, ImportKind::Template, '/x', self::options(), [], []);
            self::fail('A denial was not reported.');
        } catch (TemplateExchangeDenied) {
        }
        $this->expectException(\InvalidArgumentException::class);
        self::worker(['status' => 'invalid'], false)->import(42, ImportKind::Template, '/x', self::options(), [], []);
    }

    /** @param array<string, mixed> $result */
    private static function worker(array $result, bool $ok = true): LegacyTemplateExchangeWorker
    {
        return new LegacyTemplateExchangeWorker(new class ($result, $ok) implements LegacyWorkerRunner {
            /** @param array<string, mixed> $result */
            public function __construct(private readonly array $result, private readonly bool $ok) {}

            public function run(string $script, string $marker, array $command, ?float $timeout, ?\Closure $progress = null): array
            {
                return ['output' => '', 'errors' => '', 'ok' => $this->ok, 'result' => $this->result];
            }
        });
    }

    private static function options(): ImportOptions
    {
        return new ImportOptions(null, false, false, 3, 700, 200);
    }

    /** @return array<string, mixed> */
    private static function row(string $type): array
    {
        return ['hash' => 'hash_0d0000a1b2c3', 'type' => $type, 'name' => 'Name', 'status' => 'new', 'met' => 0, 'unmet' => 0, 'differences' => [], 'orphans' => []];
    }

    /** @return array<string, string> */
    private static function package(): array
    {
        return ['name' => 'P', 'author' => '', 'homepage' => '', 'email' => '', 'version' => '', 'copyright' => '', 'class' => ''];
    }
}
