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
        yield 'package detail that is not text' => [['package' => ['version' => 2] + self::package()] + $ok, ImportKind::Package];
        yield 'package without its details' => [$ok, ImportKind::Package];
        yield 'package details on a template' => [['package' => self::package()] + $ok, ImportKind::Template];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('invalidPreviews')]
    public function testAnUnrecognisedPreviewIsRefused(array $result, ImportKind $kind): void
    {
        $this->expectExceptionObject(new \RuntimeException('The import preview reported an invalid result.'));
        self::worker($result)->preview(42, $kind, '/x', self::options());
    }

    public function testAPackagePreviewKeepsItsDetailsAndWriteStatuses(): void
    {
        $package = ['name' => 'SNMP UPS', 'version' => '1.0'] + self::package();
        $files = [['name' => 'scripts/a.php', 'statuses' => ['writable', 'differences']], ['name' => 'resource/b.xml', 'statuses' => ['not writable', 'new']]];
        $preview = self::worker(['status' => 'ok', 'templates' => [self::row('host_template')], 'files' => $files, 'messages' => [], 'package' => $package])
            ->preview(42, ImportKind::Package, '/x', self::options());

        self::assertSame($package, $preview->package);
        self::assertSame($files, $preview->files);
        self::assertSame([], $preview->messages);
    }

    public function testAnImportReportsEachPackageFileItWrote(): void
    {
        $outcome = self::worker(['status' => 'ok', 'succeeded' => true, 'messages' => [], 'files' => ['scripts/a.php' => 'written', 'resource/b.xml' => 'not written']])
            ->import(42, ImportKind::Package, '/x', self::options(), [], ['scripts/a.php', 'resource/b.xml']);

        self::assertTrue($outcome->succeeded);
        self::assertSame(['scripts/a.php' => 'written', 'resource/b.xml' => 'not written'], $outcome->files);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidImports(): iterable
    {
        $ok = ['status' => 'ok', 'succeeded' => true, 'messages' => [], 'files' => []];
        yield 'outcome that is not a boolean' => [['succeeded' => 'yes'] + $ok];
        yield 'message text instead of a code' => [['messages' => ['XML parse error.']] + $ok];
        yield 'file list that is not a map' => [['files' => 'scripts/a.php'] + $ok];
        yield 'file status that is not text' => [['files' => ['scripts/a.php' => true]] + $ok];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('invalidImports')]
    public function testAnUnrecognisedImportResultIsRefused(array $result): void
    {
        $this->expectExceptionObject(new \RuntimeException('The import reported an invalid result.'));
        self::worker($result)->import(42, ImportKind::Package, '/x', self::options(), [], []);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidExports(): iterable
    {
        $ok = ['status' => 'ok', 'xml' => '<cacti/>', 'errors' => 0, 'messages' => []];
        yield 'XML that is not text' => [['xml' => null] + $ok];
        yield 'error count that is not a number' => [['errors' => '0'] + $ok];
        yield 'negative error count' => [['errors' => -1] + $ok];
        yield 'message text instead of a code' => [['messages' => ['XML parse error.']] + $ok];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('invalidExports')]
    public function testAnUnrecognisedExportResultIsRefused(array $result): void
    {
        $this->expectExceptionObject(new \RuntimeException('The template export reported an invalid result.'));
        self::worker($result)->export(42, ExportType::DeviceTemplate, 9, true);
    }

    public function testAFileComparisonKeepsItsOpcodeGroups(): void
    {
        $groups = [[
            ['tag' => 'equal', 'old' => ['<?php'], 'new' => ['<?php']],
            ['tag' => 'replace', 'old' => ['echo 1;'], 'new' => ['echo 2;']],
            ['tag' => 'delete', 'old' => ['// old'], 'new' => []],
            ['tag' => 'insert', 'old' => [], 'new' => ['// new']],
        ]];
        /** @var \ArrayObject<int, array{string, string, array<string, mixed>}> $calls */
        $calls = new \ArrayObject();
        $diff = self::worker(['status' => 'ok', 'installed' => true, 'packaged' => true, 'groups' => $groups], true, $calls)->packageFileDiff(42, '/staging/package', 'scripts/a.php');

        self::assertSame(['scripts/a.php', true, true, $groups], [$diff->file, $diff->installed, $diff->packaged, $diff->groups]);
        self::assertSame([[LegacyTemplateExchangeWorker::SCRIPT, LegacyTemplateExchangeWorker::MARKER, ['operation' => 'diff', 'actor' => 42, 'path' => '/staging/package', 'file' => 'scripts/a.php']]], $calls->getArrayCopy());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidComparisons(): iterable
    {
        $ok = ['status' => 'ok', 'installed' => true, 'packaged' => true, 'groups' => []];
        $block = ['tag' => 'equal', 'old' => ['a'], 'new' => ['a']];
        yield 'installed that is not a boolean' => [['installed' => 1] + $ok];
        yield 'packaged that is not a boolean' => [['packaged' => null] + $ok];
        yield 'groups that are not a list' => [['groups' => ['first' => [$block]]] + $ok];
        yield 'group that is not a list' => [['groups' => [['first' => $block]]] + $ok];
        yield 'block that is not an array' => [['groups' => [['equal']]] + $ok];
        yield 'unknown opcode' => [['groups' => [[['tag' => 'move'] + $block]]] + $ok];
        yield 'old lines that are not text' => [['groups' => [[['old' => [1]] + $block]]] + $ok];
        yield 'new lines that are not a list' => [['groups' => [[['new' => 'a'] + $block]]] + $ok];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('invalidComparisons')]
    public function testAnUnrecognisedFileComparisonIsRefused(array $result): void
    {
        $this->expectExceptionObject(new \RuntimeException('The file comparison reported an invalid result.'));
        self::worker($result)->packageFileDiff(42, '/staging/package', 'scripts/a.php');
    }

    public function testRefusalsKeepTheirMeaning(): void
    {
        try {
            self::worker(['status' => 'denied'], false)->import(42, ImportKind::Template, '/x', self::options(), [], []);
            self::fail('A denial was not reported.');
        } catch (TemplateExchangeDenied) {
        }
        try {
            self::worker(['status' => 'invalid'], false)->import(42, ImportKind::Template, '/x', self::options(), [], []);
            self::fail('A refusal was not reported.');
        } catch (\InvalidArgumentException $refused) {
            self::assertSame('The worker refused the request.', $refused->getMessage());
        }
        // A worker that failed, or ended without a result, is neither: its outcome is unknown.
        foreach ([['status' => 'failed'], []] as $result) {
            try {
                self::worker($result, false)->import(42, ImportKind::Template, '/x', self::options(), [], []);
                self::fail('A failed worker was not reported.');
            } catch (\RuntimeException $failed) {
                self::assertSame('The template worker failed.', $failed->getMessage());
            }
        }
    }

    /**
     * The adapter over a runner that reports the given result and records what it was asked to run.
     *
     * @param array<string, mixed> $result
     * @param \ArrayObject<int, array{string, string, array<string, mixed>}>|null $calls
     */
    private static function worker(array $result, bool $ok = true, ?\ArrayObject $calls = null): LegacyTemplateExchangeWorker
    {
        return new LegacyTemplateExchangeWorker(new class ($result, $ok, $calls ?? new \ArrayObject()) implements LegacyWorkerRunner {
            /**
             * @param array<string, mixed> $result
             * @param \ArrayObject<int, array{string, string, array<string, mixed>}> $calls
             */
            public function __construct(private readonly array $result, private readonly bool $ok, private readonly \ArrayObject $calls) {}

            public function run(string $script, string $marker, array $command, ?float $timeout, ?\Closure $progress = null): array
            {
                $this->calls->append([$script, $marker, $command]);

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
