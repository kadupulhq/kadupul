<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAuthenticatedSession;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\ImportStaging;
use Kadupul\Platform\Application\Port\TemplateExchangeCatalog;
use Kadupul\Platform\Application\Port\TemplateExchangeDenied;
use Kadupul\Platform\Application\Port\TemplateExchangeWorker;
use Kadupul\Platform\Application\ReadModel\ExportedTemplate;
use Kadupul\Platform\Application\ReadModel\ImportOutcome;
use Kadupul\Platform\Application\ReadModel\ImportPreview;
use Kadupul\Platform\Application\ReadModel\PackageFileDiff;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\TemplateExchange\ExportType;
use Kadupul\Platform\Domain\TemplateExchange\ImportKind;
use Kadupul\Platform\Domain\TemplateExchange\ImportOptions;
use Kadupul\Platform\Infrastructure\Package\FilesystemImportStaging;
use Kadupul\Platform\Infrastructure\Package\PackageVerifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * templates_export.php, templates_import.php and package_import.php through
 * the real firewall, realm voter, forms and CSRF, with the legacy worker
 * replaced at its port.
 */
final class TemplateExchangeRoutesTest extends TestCase
{
    private const string HOSTILE = '<script>alert(1)</script>"\'><img src=x onerror=alert(2)>';

    private Kernel $kernel;
    private ?Actor $actor;
    /** @var list<int> */
    private array $realms = [8, 16, 17];
    private string $directory;
    /** @var list<array<int, mixed>> */
    private array $calls = [];
    private ?\Throwable $failure = null;
    private ?\Throwable $catalogFailure = null;
    /** @var (\Closure(string): void)|null runs inside the worker's import */
    private ?\Closure $duringImport = null;
    private ExportedTemplate $exported;
    private ImportPreview $preview;
    private ImportOutcome $outcome;
    private static ?\OpenSSLAsymmetricKey $key = null;
    /** @var array<string, string> the browser's cookies; locale selection needs a session */
    private array $cookies = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/kadupul-template-exchange-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        $session = new class (fn(): ?Actor => $this->actor) implements AuthenticatedSession, ConsoleAccess {
            /** @param \Closure(): ?Actor $actor */
            public function __construct(private readonly \Closure $actor) {}

            public function consoleActor(): ?Actor
            {
                return ($this->actor)();
            }

            public function canManageDevices(Actor $actor): bool
            {
                return false;
            }
        };
        $container->set(LegacyAuthenticatedSession::class, $session);
        $realms = $this->createMock(RealmAccessChecker::class);
        $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => in_array($actor, [42, 43], true) && in_array($realm, $this->realms, true));
        $container->set(RealmAccessChecker::class, $realms);

        $catalog = $this->createMock(TemplateExchangeCatalog::class);
        $catalog->method('exportItems')->willReturnCallback(fn(ExportType $type): array => $this->catalogFailure !== null ? throw $this->catalogFailure : ($type === ExportType::DeviceTemplate
            ? [5 => 'Cisco Router', 6 => 'Cisco Router', 9 => self::HOSTILE . "\r\nX-Injected: 1"] : []));
        $catalog->method('dataSourceProfiles')->willReturnCallback(fn(): array => $this->catalogFailure !== null ? throw $this->catalogFailure : [1 => 'System Default', 2 => self::HOSTILE]);
        $catalog->method('defaultProfile')->willReturn(1);
        $catalog->method('graphDefaults')->willReturn(['image_format' => 3, 'graph_width' => 700, 'graph_height' => 200]);
        $container->set(TemplateExchangeCatalog::class, $catalog);

        $this->exported = new ExportedTemplate("<?xml version=\"1.0\"?>\n<cacti><name>" . htmlspecialchars(self::HOSTILE) . '</name></cacti>', 0);
        $this->preview = new ImportPreview([[
            'hash' => 'hash_0d0000a1b2c3', 'type' => 'host_template', 'name' => self::HOSTILE, 'status' => 'updated',
            'met' => 2, 'unmet' => 1, 'differences' => [self::HOSTILE], 'orphans' => ['orphan ' . self::HOSTILE],
        ]]);
        $this->outcome = new ImportOutcome(true);
        $worker = $this->createMock(TemplateExchangeWorker::class);
        $worker->method('export')->willReturnCallback(function (int $actor, ExportType $type, int $id, bool $dependencies): ExportedTemplate {
            $this->calls[] = ['export', $actor, $type, $id, $dependencies];
            $this->failIfAsked();

            return $this->exported;
        });
        $worker->method('preview')->willReturnCallback(function (int $actor, ImportKind $kind, string $path, ImportOptions $options): ImportPreview {
            $this->calls[] = ['preview', $actor, $kind, $path, $options, (string) file_get_contents($path)];
            $this->failIfAsked();

            return $this->preview;
        });
        $worker->method('import')->willReturnCallback(function (int $actor, ImportKind $kind, string $path, ImportOptions $options, array $hashes, array $files): ImportOutcome {
            $this->calls[] = ['import', $actor, $kind, $path, $options, $hashes, $files];
            if ($this->duringImport !== null) {
                ($this->duringImport)($path);
            }
            $this->failIfAsked();

            return $this->outcome;
        });
        $worker->method('packageFileDiff')->willReturnCallback(function (int $actor, string $path, string $file): PackageFileDiff {
            $this->calls[] = ['diff', $actor, $path, $file];
            $this->failIfAsked();

            return new PackageFileDiff($file, true, true, [[
                ['tag' => 'equal', 'old' => ['<?php'], 'new' => ['<?php']],
                ['tag' => 'replace', 'old' => ['echo "' . self::HOSTILE . '";'], 'new' => ['echo 2;']],
            ]]);
        });
        $container->set(TemplateExchangeWorker::class, $worker);
        $container->set(ImportStaging::class, new FilesystemImportStaging($this->directory . '/staging'));
        $container->set(PackageVerifier::class, new PackageVerifier([self::publicKey()]));
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        foreach (array_merge(glob($this->directory . '/staging/*') ?: [], glob($this->directory . '/*.*') ?: []) as $file) {
            unlink($file);
        }
        if (is_dir($this->directory . '/staging')) {
            rmdir($this->directory . '/staging');
        }
        rmdir($this->directory);
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeTheWorker(): void
    {
        $export = ['/templates/export', '/templates/export/legacy'];
        $import = ['/templates/import', '/templates/packages', '/templates/import/legacy', '/templates/packages/legacy', '/templates/packages/diff?token=' . str_repeat('a', 32) . '&file=scripts/x.php'];
        $posts = ['/templates/export', '/templates/import', '/templates/import/confirm', '/templates/packages', '/templates/packages/confirm'];
        foreach ([[null, [8, 16, 17], 401, 401], [new Actor(42, 'operator'), [8], 403, 403], [new Actor(42, 'operator'), [8, 17], 403, 200], [new Actor(42, 'operator'), [8, 16], 200, 403]] as [$actor, $realms, $exportStatus, $importStatus]) {
            $this->actor = $actor;
            $this->realms = $realms;
            foreach ($export as $path) {
                $status = $this->get($path)->getStatusCode();
                self::assertSame($exportStatus === 200 && str_ends_with($path, 'legacy') ? 302 : $exportStatus, $status, $path);
            }
            foreach ($import as $path) {
                $status = $this->get($path)->getStatusCode();
                $admitted = str_ends_with($path, 'legacy') ? 302 : (str_contains($path, '/diff') ? 409 : 200);
                self::assertSame($importStatus === 200 ? $admitted : $importStatus, $status, $path);
            }
            foreach ($posts as $path) {
                $expected = str_starts_with($path, '/templates/export') ? $exportStatus : $importStatus;
                $status = $this->kernel->handle(Request::create($path, 'POST', ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']))->getStatusCode();
                if ($expected === 200) {
                    self::assertGreaterThanOrEqual(400, $status, $path);
                    self::assertNotContains($status, [401, 403], $path);
                } else {
                    self::assertSame($expected, $status, $path);
                }
            }
        }
        self::assertSame([], $this->calls);
    }

    public function testExportRendersTheChosenKindAndRejectsOtherKinds(): void
    {
        $response = $this->get('/templates/export?export_type=host_template');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $html = (string) $response->getContent();
        self::assertStringContainsString('name="template_export[_token]"', $html);
        self::assertStringContainsString('value="5"', $html);
        self::assertStringContainsString('value="6"', $html, 'Two templates with one name both stay choosable');
        self::assertStringNotContainsString('<script>alert(1)', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);

        foreach (['/templates/export?export_type=user_auth', '/templates/export?export_type[]=host_template', '/templates/export?export_type=host_template&debug=1'] as $path) {
            self::assertSame(400, $this->get($path)->getStatusCode(), $path);
        }
        self::assertSame([], $this->calls);
    }

    public function testExportRunsOnlyFromAValidatedPostWithItsToken(): void
    {
        $path = '/templates/export?export_type=host_template';
        self::assertSame(422, $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3'], 'https://attacker.invalid')->getStatusCode());
        self::assertSame(422, $this->exportPost($path, ['export_item_id' => '77', 'output_format' => '3'])->getStatusCode());
        self::assertSame(422, $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '4'])->getStatusCode());
        self::assertSame(422, $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3', 'export_type' => 'graph_template'])->getStatusCode());
        self::assertSame(422, $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3', 'extra' => '1'])->getStatusCode());
        self::assertSame([], $this->calls);

        $download = $this->exportPost($path, ['export_item_id' => '9', 'output_format' => '3', 'include_deps' => '1']);
        self::assertSame(200, $download->getStatusCode());
        self::assertSame([['export', 42, ExportType::DeviceTemplate, 9, true]], $this->calls);
        self::assertSame('application/xml; charset=UTF-8', $download->headers->get('Content-Type'));
        self::assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));
        $disposition = (string) $download->headers->get('Content-Disposition');
        self::assertSame('attachment; filename=cacti_host_template_scriptalert1scriptimg_srcx_onerroralert2_x-injected_1.xml', $disposition);
        self::assertSame($this->exported->xml, $download->getContent());

        $this->calls = [];
        $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3']);
        self::assertSame([['export', 42, ExportType::DeviceTemplate, 5, false]], $this->calls);
    }

    public function testExportFormatsAndExportErrors(): void
    {
        $path = '/templates/export?export_type=host_template';
        $page = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '1', 'include_deps' => '1']);
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('<pre>&lt;?xml version=&quot;1.0&quot;?&gt;', (string) $page->getContent());
        self::assertStringNotContainsString('<script>alert(1)', (string) $page->getContent());

        $raw = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '2']);
        self::assertSame('application/xml; charset=UTF-8', $raw->headers->get('Content-Type'));
        self::assertNull($raw->headers->get('Content-Disposition'));
        self::assertSame($this->exported->xml, $raw->getContent());

        $this->exported = new ExportedTemplate('<cacti/>', 2);
        $raw = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '2']);
        self::assertSame("WARNING: Export Errors Encountered. Refresh Browser Window for Details!\n<cacti/>", $raw->getContent());
        $download = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3']);
        self::assertSame(422, $download->getStatusCode());
        self::assertNull($download->headers->get('Content-Disposition'));
        self::assertStringContainsString('WARNING: Export Errors Encountered.', (string) $download->getContent());

        // The details lib/export.php raised are shown with the warning, not lost.
        $this->exported = new ExportedTemplate('<cacti/>', 1, ['Graph Template includes deleted CDEFs.  Please run database repair script to identify and/or correct.']);
        foreach (['1' => 200, '3' => 422] as $format => $status) {
            $page = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => (string) $format]);
            self::assertSame($status, $page->getStatusCode());
            self::assertStringContainsString('Graph Template includes deleted CDEFs.', (string) $page->getContent());
        }
    }

    public function testExportDenialAndFailureFromTheWorker(): void
    {
        $path = '/templates/export?export_type=host_template';
        $this->failure = new TemplateExchangeDenied('revoked');
        self::assertSame(403, $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3'])->getStatusCode());
        $this->failure = new \RuntimeException('worker exited 255');
        $failed = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3']);
        self::assertSame(502, $failed->getStatusCode());
        self::assertStringContainsString('The export failed. Reload before retrying.', (string) $failed->getContent());
        self::assertStringNotContainsString('worker exited', (string) $failed->getContent());
    }

    public function testACatalogThatCannotBeReadStopsEveryPageBeforeTheWorker(): void
    {
        $token = $this->previewToken('/templates/import', $this->file('template.xml', $this->templateXml()));
        $this->calls = [];
        $this->catalogFailure = new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused');

        $export = $this->get('/templates/export?export_type=host_template');
        self::assertSame(502, $export->getStatusCode());
        self::assertSame('Unable to load the templates. Reload before retrying.', $export->getContent());
        self::assertSame(502, $this->exportPost('/templates/export?export_type=host_template', ['export_item_id' => '5', 'output_format' => '3'])->getStatusCode());
        foreach (['/templates/import', '/templates/packages'] as $path) {
            $page = $this->get($path);
            self::assertSame(502, $page->getStatusCode(), $path);
            self::assertSame('Unable to load the import form. Reload before retrying.', $page->getContent());
            self::assertSame('no-store, private', $page->headers->get('Cache-Control'));
        }
        self::assertSame(502, $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()))->getStatusCode());
        $confirm = $this->confirm('/templates/import/confirm', $token, ['hash_0d0000a1b2c3']);
        self::assertSame(502, $confirm->getStatusCode());
        self::assertStringNotContainsString('SQLSTATE', (string) $confirm->getContent());
        self::assertSame([], $this->calls);
        self::assertCount(1, $this->staged(), 'The upload is still there to confirm once the database answers');

        $this->catalogFailure = null;
        self::assertSame(303, $this->confirm('/templates/import/confirm', $token, ['hash_0d0000a1b2c3'])->getStatusCode());
    }

    public function testTheImportPagesAcceptOnlyTheirOwnQuery(): void
    {
        foreach (['/templates/import', '/templates/packages'] as $path) {
            foreach (['?debug=1', '?imported=2', '?imported=1&debug=1', '?imported[]=1'] as $query) {
                $response = $this->get($path . $query);
                self::assertSame(400, $response->getStatusCode(), $path . $query);
                self::assertSame('Invalid import request.', $response->getContent());
            }
            self::assertSame(200, $this->get($path . '?imported=1')->getStatusCode(), $path);
        }
        self::assertSame(400, $this->upload('/templates/import?debug=1', $this->file('template.xml', $this->templateXml()))->getStatusCode());
        self::assertSame([], $this->calls);
        self::assertSame([], $this->staged());
    }

    public function testASelectionMustBeAPlainListOfNames(): void
    {
        $token = $this->previewToken('/templates/import', $this->file('template.xml', $this->templateXml()));
        $this->calls = [];
        $fields = ['_token' => 'csrf-token', 'token' => $token, 'options' => ['data_source_profile' => '0', 'image_format' => '3', 'graph_height' => '200', 'graph_width' => '700']];
        foreach ([
            'keyed selection' => ['selection' => ['first' => 'hash_0d0000a1b2c3']],
            'keyed files' => ['selection' => ['hash_0d0000a1b2c3'], 'files' => [2 => 'scripts/a.php']],
            'nested selection' => ['selection' => [['hash_0d0000a1b2c3']]],
            'selection that is not a list' => ['selection' => 'hash_0d0000a1b2c3'],
        ] as $case => $selection) {
            $response = $this->kernel->handle(Request::create('/templates/import/confirm', 'POST', ['import_confirm' => $fields] + $selection, server: ['HTTP_ORIGIN' => 'http://localhost']));
            self::assertSame(400, $response->getStatusCode(), $case);
            self::assertSame('Invalid import selection.', $response->getContent(), $case);
        }
        self::assertSame([], $this->calls);
        self::assertCount(1, $this->staged(), 'A refused selection does not claim the upload');
    }

    public function testAFileComparisonThatIsDeniedRefusedOrFailsShowsNoDifference(): void
    {
        $this->preview = new ImportPreview([], [['name' => 'scripts/a.php', 'statuses' => ['writable', 'differences']]], ['name' => 'Signed', 'author' => '', 'homepage' => '', 'email' => '', 'version' => '', 'copyright' => '', 'class' => '']);
        $token = $this->previewToken('/templates/packages', $this->file('package.xml.gz', self::package()));
        $path = '/templates/packages/diff?token=' . $token . '&file=scripts/a.php';

        foreach ([
            [new TemplateExchangeDenied('revoked'), 403, 'Access denied.'],
            [new \InvalidArgumentException('The worker refused the request.'), 400, 'Invalid file comparison request.'],
            [new \RuntimeException('worker exited 255'), 502, 'Unable to compare the file. Reload before retrying.'],
        ] as [$failure, $status, $message]) {
            $this->failure = $failure;
            $this->calls = [];
            $response = $this->get($path);
            self::assertSame($status, $response->getStatusCode(), $failure::class);
            self::assertSame($message, $response->getContent(), $failure::class);
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
            self::assertSame(['diff', 42], array_slice($this->calls[0], 0, 2));
        }
        self::assertCount(1, $this->staged(), 'A failed comparison leaves the upload for the confirm step');

        $this->failure = null;
        self::assertSame(200, $this->get($path)->getStatusCode());
        self::assertSame(400, $this->get('/templates/packages/diff?token=' . $token . '&file=' . rawurlencode("scripts/a\n.php"))->getStatusCode());
        self::assertSame(400, $this->get('/templates/packages/diff?token=' . $token)->getStatusCode());
    }

    public function testTemplateUploadNeedsItsTokenAndAnXmlFile(): void
    {
        self::assertStringContainsString('name="import_upload[_token]"', (string) $this->get('/templates/import')->getContent());
        self::assertSame(422, $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), origin: 'https://attacker.invalid')->getStatusCode());
        $png = $this->upload('/templates/import', $this->file('template.xml', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true)));
        self::assertSame(422, $png->getStatusCode());
        self::assertStringContainsString('Select an XML template file.', (string) $png->getContent());
        self::assertSame(422, $this->upload('/templates/import', null)->getStatusCode());
        self::assertSame(422, $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), ['graph_width' => '0'])->getStatusCode());
        self::assertSame(422, $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), ['image_format' => '2'])->getStatusCode());
        self::assertSame(422, $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), ['data_source_profile' => '99'])->getStatusCode());
        self::assertSame([], $this->calls);
        self::assertSame([], $this->staged());
    }

    public function testTemplatePreviewIsStagedForThisAccountAndEscaped(): void
    {
        $response = $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), ['data_source_profile' => '0', 'remove_orphans' => '1']);
        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->calls);
        [$operation, $actor, $kind, $path, $options, $bytes] = $this->calls[0];
        self::assertSame(['preview', 42, ImportKind::Template], [$operation, $actor, $kind]);
        self::assertSame($this->templateXml(), $bytes);
        self::assertSame([$path], $this->staged());
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertEquals(new ImportOptions(null, true, false, 3, 700, 200), $options);

        $html = (string) $response->getContent();
        $document = new \DOMDocument();
        self::assertTrue(@$document->loadHTML($html));
        $xpath = new \DOMXPath($document);
        self::assertSame(0, $xpath->query('//main//script|//main//img|//*[@onerror]|//*[@onclick]')->length);
        // The name cell, the checkbox's accessible name, the difference and the orphan.
        self::assertSame(5, substr_count($html, '&lt;script&gt;alert(1)&lt;/script&gt;'));
        self::assertSame(1, $xpath->query('//input[@name="selection[]"][@value="hash_0d0000a1b2c3"][@checked]')->length);
        self::assertSame('Device Template', trim($xpath->query('//main//tbody/tr/td[2]')->item(0)?->textContent ?? ''));
        self::assertStringContainsString('Met: 2', $html);
        self::assertStringContainsString('Unmet: 1', $html);
        self::assertSame(1, $xpath->query('//input[@name="import_confirm[token]"]')->length);
        self::assertSame(1, $xpath->query('//input[@name="import_confirm[_token]"]')->length);
        self::assertSame(1, $xpath->query('//form[@action="/templates/import/confirm"][@method="post"]')->length);
    }

    public function testATemplatePreviewListsTheFilesItUses(): void
    {
        $this->preview = new ImportPreview($this->preview->templates, [
            ['name' => '/var/www/scripts/ss_' . self::HOSTILE . '.php', 'statuses' => ['found']],
            ['name' => '/var/www/resource/query.xml', 'statuses' => ['notreadable']],
            ['name' => '/var/www/scripts/gone.php', 'statuses' => ['missing']],
        ]);
        $response = $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()));
        self::assertSame(200, $response->getStatusCode());
        $document = new \DOMDocument();
        self::assertTrue(@$document->loadHTML((string) $response->getContent()));
        $xpath = new \DOMXPath($document);
        $rows = [];
        foreach ($xpath->query('//table[caption[contains(., "Import Files")]]/tbody/tr') ?: [] as $row) {
            $rows[] = [trim($row->childNodes->item(1)->textContent), trim($xpath->query('.//span', $row)->item(0)->textContent), $xpath->query('.//span', $row)->item(0)->getAttribute('class')];
        }
        self::assertSame([
            ['/var/www/scripts/ss_' . self::HOSTILE . '.php', 'Exists', 'deviceUp'],
            ['/var/www/resource/query.xml', 'Not Readable', 'deviceRecovering'],
            ['/var/www/scripts/gone.php', 'Not Found', 'deviceDown'],
        ], $rows);
        self::assertSame(0, $xpath->query('//input[@name="files[]"]')->length, 'A template\'s files are listed, not selected');

        // Files alone are not something to import.
        $this->preview = new ImportPreview([], $this->preview->files);
        self::assertSame(422, $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()))->getStatusCode());
        self::assertCount(1, $this->staged(), 'Only the first preview is staged');
    }

    public function testConfirmImportsTheSelectionAndRemovesTheUpload(): void
    {
        $token = $this->previewToken('/templates/import', $this->file('template.xml', $this->templateXml()));
        $this->calls = [];

        self::assertSame(422, $this->confirm('/templates/import/confirm', $token, ['hash_0d0000a1b2c3'], origin: 'https://attacker.invalid')->getStatusCode());
        self::assertSame(400, $this->confirm('/templates/import/confirm', $token, ['hash" onclick="x'])->getStatusCode());
        self::assertSame(422, $this->confirm('/templates/import/confirm', $token, ['hash_0d0000a1b2c3'], ['scripts/x.php'])->getStatusCode());
        self::assertSame(422, $this->confirm('/templates/import/confirm', 'not-a-token', [])->getStatusCode());
        self::assertSame(409, $this->confirm('/templates/import/confirm', str_repeat('b', 32), [])->getStatusCode());
        self::assertSame(409, $this->confirm('/templates/packages/confirm', $token, [])->getStatusCode(), 'A template upload is not a package upload');
        $this->actor = new Actor(43, 'other');
        self::assertSame(409, $this->confirm('/templates/import/confirm', $token, [])->getStatusCode(), 'An upload belongs to the account that staged it');
        $this->actor = new Actor(42, 'operator');
        self::assertSame([], $this->calls);
        self::assertCount(1, $this->staged());

        self::assertSame(400, $this->confirm('/templates/import/confirm', $token, [], ["scripts/\xff.php"])->getStatusCode(), 'A file name must be UTF-8');
        $long = array_map(static fn(int $i): string => 'scripts/' . str_pad((string) $i, 500, 'x') . '.php', range(1, 2000));
        self::assertSame(400, $this->confirm('/templates/import/confirm', $token, [], $long)->getStatusCode(), 'A selection must fit the worker command');
        self::assertSame([], $this->calls);

        // While the worker imports, a second confirm of the token finds it claimed.
        $this->duringImport = function (string $path): void {
            self::assertFileExists($path);
            self::assertSame([], $this->staged());
            self::assertNull((new FilesystemImportStaging($this->directory . '/staging'))->claim(42, ImportKind::Template, (string) preg_replace('/\A.*-([0-9a-f]{32})\.claimed\z/', '$1', $path)));
        };
        $response = $this->confirm('/templates/import/confirm', $token, ['hash_0d0000a1b2c3', 'hash_0d0000a1b2c3'], options: ['data_source_profile' => '2', 'replace_svalues' => '1']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/templates/import?imported=1', $response->headers->get('Location'));
        self::assertCount(1, $this->calls);
        self::assertSame(['import', 42, ImportKind::Template], array_slice($this->calls[0], 0, 3));
        self::assertEquals(new ImportOptions(2, false, true, 3, 700, 200), $this->calls[0][4]);
        self::assertSame(['hash_0d0000a1b2c3'], $this->calls[0][5]);
        self::assertSame([], $this->calls[0][6]);
        self::assertSame([], $this->staged());
        self::assertSame([], glob($this->directory . '/staging/*.claimed') ?: []);
        self::assertStringContainsString('<output>The Template Import Succeeded.</output>', (string) $this->get('/templates/import?imported=1')->getContent());
        self::assertSame(409, $this->confirm('/templates/import/confirm', $token, [])->getStatusCode(), 'An upload imports once');
    }

    public function testAFailedOrUncertainImportKeepsTheUpload(): void
    {
        $token = $this->previewToken('/templates/import', $this->file('template.xml', $this->templateXml()));
        $this->outcome = new ImportOutcome(false, ['Unmet dependency: ' . self::HOSTILE]);
        $failed = $this->confirm('/templates/import/confirm', $token, []);
        self::assertSame(422, $failed->getStatusCode());
        self::assertStringContainsString('The Template XML file validation failed.', (string) $failed->getContent());
        self::assertStringContainsString('Unmet dependency: &lt;script&gt;', (string) $failed->getContent());
        self::assertCount(1, $this->staged());

        $this->failure = new \RuntimeException('connection lost');
        $uncertain = $this->confirm('/templates/import/confirm', $token, []);
        self::assertSame(502, $uncertain->getStatusCode());
        self::assertCount(1, $this->staged());

        $this->failure = new TemplateExchangeDenied('revoked');
        self::assertSame(403, $this->confirm('/templates/import/confirm', $token, [])->getStatusCode());
        self::assertCount(1, $this->staged());

        $this->failure = new \InvalidArgumentException('The worker refused the request.');
        self::assertSame(422, $this->confirm('/templates/import/confirm', $token, [])->getStatusCode());
        self::assertCount(1, $this->staged());
        self::assertSame([], glob($this->directory . '/staging/*.claimed') ?: []);
    }

    public function testAPackageThatNoLongerVerifiesIsDiscardedAtConfirm(): void
    {
        $this->preview = new ImportPreview([], [['name' => 'scripts/a.php', 'statuses' => ['writable', 'new']]], ['name' => 'Signed', 'author' => '', 'homepage' => '', 'email' => '', 'version' => '', 'copyright' => '', 'class' => '']);
        $token = $this->previewToken('/templates/packages', $this->file('package.xml.gz', self::package()));
        $staged = $this->staged();
        self::assertCount(1, $staged);
        file_put_contents($staged[0], (string) gzencode('<xml/>'));
        $this->calls = [];

        $response = $this->confirm('/templates/packages/confirm', $token, []);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $this->calls);
        self::assertSame([], $this->staged());
        self::assertSame([], glob($this->directory . '/staging/*.claimed') ?: []);
    }

    public function testAPreviewThatReportsProblemsOrFailsStagesNothing(): void
    {
        $this->preview = new ImportPreview([], [], null, ['XML parse error.']);
        $response = $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()));
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('XML parse error.', (string) $response->getContent());
        self::assertSame([], $this->staged());

        foreach ([[new \RuntimeException('worker exited 255'), 502], [new TemplateExchangeDenied('revoked'), 403], [new \InvalidArgumentException('refused'), 422]] as [$failure, $status]) {
            $this->failure = $failure;
            self::assertSame($status, $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()))->getStatusCode());
            self::assertSame([], $this->staged(), $failure::class);
        }
    }

    public function testAPackageIsVerifiedBeforeItIsStagedOrParsed(): void
    {
        $unsigned = $this->upload('/templates/packages', $this->file('package.xml.gz', (string) gzencode('<xml><info><name>Unsigned</name></info></xml>')));
        self::assertSame(422, $unsigned->getStatusCode());
        self::assertStringContainsString('The package is damaged or is not signed by a trusted key.', (string) $unsigned->getContent());
        $plain = $this->upload('/templates/packages', $this->file('package.xml.gz', $this->templateXml()));
        self::assertSame(422, $plain->getStatusCode());
        self::assertStringContainsString('Select a gzip-compressed package file.', (string) $plain->getContent());
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($other);
        self::assertSame(422, $this->upload('/templates/packages', $this->file('package.xml.gz', self::package($other)))->getStatusCode());
        self::assertSame([], $this->calls);
        self::assertSame([], $this->staged());

        $this->preview = new ImportPreview(
            [['hash' => 'hash_0d0000a1b2c3', 'type' => 'host_template', 'name' => 'Device', 'status' => 'new', 'met' => 0, 'unmet' => 0, 'differences' => [], 'orphans' => []]],
            [['name' => 'scripts/ss_<b>.php', 'statuses' => ['writable', 'differences']], ['name' => 'resource/new.xml', 'statuses' => ['writable', 'new']]],
            ['name' => self::HOSTILE, 'author' => 'Author', 'homepage' => 'javascript:alert(1)', 'email' => 'a@example.com', 'version' => '1', 'copyright' => 'GPL', 'class' => ''],
        );
        $response = $this->upload('/templates/packages', $this->file('package.xml.gz', self::package()));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['preview', 42, ImportKind::Package], array_slice($this->calls[0], 0, 3));
        $html = (string) $response->getContent();
        self::assertStringNotContainsString('href="javascript:', $html);
        self::assertStringNotContainsString('<script>alert(1)', $html);
        preg_match('#name="import_confirm\[token\]"[^>]*value="([0-9a-f]{32})"#', $html, $match);
        self::assertNotEmpty($match);
        self::assertStringContainsString('href="/templates/packages/diff?token=' . $match[1] . '&amp;file=scripts/ss_%3Cb%3E.php"', $html);

        $this->calls = [];
        $diff = $this->get('/templates/packages/diff?token=' . $match[1] . '&file=scripts/ss_%3Cb%3E.php');
        self::assertSame(200, $diff->getStatusCode());
        self::assertSame(['diff', 42], array_slice($this->calls[0], 0, 2));
        self::assertSame('scripts/ss_<b>.php', $this->calls[0][3]);
        self::assertStringContainsString('<del>echo &quot;&lt;script&gt;', (string) $diff->getContent());
        self::assertSame(400, $this->get('/templates/packages/diff?token=' . $match[1] . '&file=scripts/x.php&debug=1')->getStatusCode());
        self::assertSame(400, $this->get('/templates/packages/diff?token=' . $match[1] . '&file[]=x')->getStatusCode());
        $this->actor = new Actor(43, 'other');
        self::assertSame(409, $this->get('/templates/packages/diff?token=' . $match[1] . '&file=scripts/x.php')->getStatusCode());
        $this->actor = new Actor(42, 'operator');

        $this->calls = [];
        $confirmed = $this->confirm('/templates/packages/confirm', $match[1], [], ['scripts/ss_<b>.php']);
        self::assertSame(303, $confirmed->getStatusCode());
        self::assertSame('/templates/packages?imported=1', $confirmed->headers->get('Location'));
        self::assertSame([], $this->calls[0][5]);
        self::assertSame(['scripts/ss_<b>.php'], $this->calls[0][6]);
    }

    public function testFrenchRequestsTranslateTheFormAndItsValidationErrors(): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1, 'forced_locale' => 'fr']);
        $container->set(LegacyConfiguration::class, $configuration);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $container->set(LocalePreference::class, $this->createMock(LocalePreference::class));
        $this->cookies = ['Cacti' => 'fixture'];

        $response = $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), ['graph_width' => 'wide']);
        self::assertSame(422, $response->getStatusCode());
        $html = (string) $response->getContent();
        self::assertStringContainsString('<html lang="fr">', $html);
        // The validator translates in its own domain; the form hands it this page's French text.
        self::assertStringContainsString('Saisissez un nombre entier.', $html);
        self::assertStringNotContainsString('Enter a whole number.', $html);
        // Range keeps Symfony's own message, which the validator translates.
        $range = (string) $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), ['graph_width' => '0'])->getContent();
        self::assertStringContainsString('Cette valeur doit être comprise entre 1 et', $range);
        self::assertStringContainsString('Sélectionner', (string) $this->get('/templates/export?export_type=host_template')->getContent());
        self::assertSame([], $this->calls);
    }

    public function testLegacyEntriesOnlyNavigate(): void
    {
        $response = $this->get('/templates/export/legacy?export_type=data_query');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/templates/export?export_type=data_query', $response->headers->get('Location'));
        self::assertSame('/templates/export', $this->get('/templates/export/legacy?export_type=user_auth')->headers->get('Location'));
        self::assertSame('/templates/import', $this->get('/templates/import/legacy?action=import')->headers->get('Location'));
        self::assertSame('/templates/packages', $this->get('/templates/packages/legacy')->headers->get('Location'));
        foreach (['/templates/export/legacy', '/templates/import/legacy', '/templates/packages/legacy'] as $path) {
            $old = Request::create($path, 'POST', ['action' => 'save', 'export_item_id' => '5', 'save_component_import' => '1'], [], ['import_file' => $this->file('template.xml', $this->templateXml())], ['HTTP_ORIGIN' => 'http://localhost']);
            self::assertSame(409, $this->kernel->handle($old)->getStatusCode(), $path);
        }
        self::assertSame([], $this->calls);
        self::assertSame([], $this->staged());
    }

    private function failIfAsked(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri, cookies: $this->cookies));
    }

    /** @param array<string, string> $fields */
    private function exportPost(string $uri, array $fields, string $origin = 'http://localhost'): Response
    {
        $fields += ['export_type' => 'host_template', '_token' => 'csrf-token'];

        return $this->kernel->handle(Request::create($uri, 'POST', ['template_export' => $fields], server: ['HTTP_ORIGIN' => $origin]));
    }

    /** @param array<string, string> $options */
    private function upload(string $uri, ?UploadedFile $file, array $options = [], string $origin = 'http://localhost'): Response
    {
        $fields = ['_token' => 'csrf-token', 'options' => $options + ['data_source_profile' => '1', 'image_format' => '3', 'graph_height' => '200', 'graph_width' => '700']];

        return $this->kernel->handle(Request::create($uri, 'POST', ['import_upload' => $fields], $this->cookies, $file === null ? [] : ['import_upload' => ['import_file' => $file]], ['HTTP_ORIGIN' => $origin]));
    }

    /**
     * @param list<string> $selection
     * @param list<string> $files
     * @param array<string, string> $options
     */
    private function confirm(string $uri, string $token, array $selection, array $files = [], array $options = [], string $origin = 'http://localhost'): Response
    {
        $fields = ['_token' => 'csrf-token', 'token' => $token, 'options' => $options + ['data_source_profile' => '0', 'image_format' => '3', 'graph_height' => '200', 'graph_width' => '700']];

        return $this->kernel->handle(Request::create($uri, 'POST', ['import_confirm' => $fields, 'selection' => $selection, 'files' => $files], server: ['HTTP_ORIGIN' => $origin]));
    }

    private function previewToken(string $uri, UploadedFile $file): string
    {
        $response = $this->upload($uri, $file);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, preg_match('#name="import_confirm\[token\]"[^>]*value="([0-9a-f]{32})"#', (string) $response->getContent(), $match));

        return $match[1];
    }

    private function file(string $name, string $bytes): UploadedFile
    {
        $path = $this->directory . '/' . bin2hex(random_bytes(6)) . '.upload';
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }

    /** @return list<string> */
    private function staged(): array
    {
        return glob($this->directory . '/staging/*.upload') ?: [];
    }

    private function templateXml(): string
    {
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<cacti><hash_0d0000a1b2c3><name>Device</name></hash_0d0000a1b2c3></cacti>\n";
    }

    private static function key(): \OpenSSLAsymmetricKey
    {
        if (self::$key === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            self::assertNotFalse($key);
            self::$key = $key;
        }

        return self::$key;
    }

    private static function publicKey(?\OpenSSLAsymmetricKey $key = null): string
    {
        return trim(openssl_pkey_get_details($key ?? self::key())['key']);
    }

    /** A gzip package signed the way kadupul:package:sign signs one. */
    private static function package(?\OpenSSLAsymmetricKey $key = null): string
    {
        $key ??= self::key();
        $document = "<xml>\n   <info><name>Signed</name></info>\n   <publickey>" . base64_encode(self::publicKey($key)) . "</publickey>\n   <signature></signature>\n</xml>\n";
        self::assertTrue(openssl_sign($document, $signature, $key, OPENSSL_ALGO_SHA256));

        return (string) gzencode(str_replace('<signature></signature>', '<signature>' . base64_encode($signature) . '</signature>', $document));
    }
}
