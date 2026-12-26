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
abstract class TemplateExchangeRoutesFixture extends TestCase
{
    protected const string HOSTILE = '<script>alert(1)</script>"\'><img src=x onerror=alert(2)>';

    protected Kernel $kernel;

    protected ?Actor $actor;

    /** @var list<int> */
    protected array $realms = [8, 16, 17];

    protected string $directory;

    /** @var list<array<int, mixed>> */
    protected array $calls = [];

    protected ?\Throwable $failure = null;

    protected ?\Throwable $catalogFailure = null;

    /** @var (\Closure(string): void)|null runs inside the worker's import */
    protected ?\Closure $duringImport = null;

    protected ExportedTemplate $exported;

    protected ImportPreview $preview;

    protected ImportOutcome $outcome;

    protected static ?\OpenSSLAsymmetricKey $key = null;

    /** @var array<string, string> the browser's cookies; locale selection needs a session */
    protected array $cookies = [];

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

    protected function failIfAsked(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    protected function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri, cookies: $this->cookies));
    }

    /** @param array<string, string> $fields */
    protected function exportPost(string $uri, array $fields, string $origin = 'http://localhost'): Response
    {
        $fields += ['export_type' => 'host_template', '_token' => 'csrf-token'];

        return $this->kernel->handle(Request::create($uri, 'POST', ['template_export' => $fields], server: ['HTTP_ORIGIN' => $origin]));
    }

    /** @param array<string, string> $options */
    protected function upload(string $uri, ?UploadedFile $file, array $options = [], string $origin = 'http://localhost'): Response
    {
        $fields = ['_token' => 'csrf-token', 'options' => $options + ['data_source_profile' => '1', 'image_format' => '3', 'graph_height' => '200', 'graph_width' => '700']];

        return $this->kernel->handle(Request::create($uri, 'POST', ['import_upload' => $fields], $this->cookies, $file === null ? [] : ['import_upload' => ['import_file' => $file]], ['HTTP_ORIGIN' => $origin]));
    }

    /**
     * @param list<string> $selection
     * @param list<string> $files
     * @param array<string, string> $options
     */
    protected function confirm(string $uri, string $token, array $selection, array $files = [], array $options = [], string $origin = 'http://localhost'): Response
    {
        $fields = ['_token' => 'csrf-token', 'token' => $token, 'options' => $options + ['data_source_profile' => '0', 'image_format' => '3', 'graph_height' => '200', 'graph_width' => '700']];

        return $this->kernel->handle(Request::create($uri, 'POST', ['import_confirm' => $fields, 'selection' => $selection, 'files' => $files], server: ['HTTP_ORIGIN' => $origin]));
    }

    protected function previewToken(string $uri, UploadedFile $file): string
    {
        $response = $this->upload($uri, $file);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, preg_match('#name="import_confirm\[token\]"[^>]*value="([0-9a-f]{32})"#', (string) $response->getContent(), $match));

        return $match[1];
    }

    protected function file(string $name, string $bytes): UploadedFile
    {
        $path = $this->directory . '/' . bin2hex(random_bytes(6)) . '.upload';
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }

    /** @return list<string> */
    protected function staged(): array
    {
        return glob($this->directory . '/staging/*.upload') ?: [];
    }

    protected function templateXml(): string
    {
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<cacti><hash_0d0000a1b2c3><name>Device</name></hash_0d0000a1b2c3></cacti>\n";
    }

    protected static function key(): \OpenSSLAsymmetricKey
    {
        if (self::$key === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            self::assertNotFalse($key);
            self::$key = $key;
        }

        return self::$key;
    }

    protected static function publicKey(?\OpenSSLAsymmetricKey $key = null): string
    {
        return trim(openssl_pkey_get_details($key ?? self::key())['key']);
    }

    /** A gzip package signed the way kadupul:package:sign signs one. */
    protected static function package(?\OpenSSLAsymmetricKey $key = null): string
    {
        $key ??= self::key();
        $document = "<xml>\n   <info><name>Signed</name></info>\n   <publickey>" . base64_encode(self::publicKey($key)) . "</publickey>\n   <signature></signature>\n</xml>\n";
        self::assertTrue(openssl_sign($document, $signature, $key, OPENSSL_ALGO_SHA256));

        return (string) gzencode(str_replace('<signature></signature>', '<signature>' . base64_encode($signature) . '</signature>', $document));
    }
}

pest()->extend(TemplateExchangeRoutesFixture::class);

test('anonymous and unauthorized requests stop before the worker', function (): void {
    $export = ['/templates/export', '/templates/export/legacy'];
    $import = ['/templates/import', '/templates/packages', '/templates/import/legacy', '/templates/packages/legacy', '/templates/packages/diff?token=' . str_repeat('a', 32) . '&file=scripts/x.php'];
    $posts = ['/templates/export', '/templates/import', '/templates/import/confirm', '/templates/packages', '/templates/packages/confirm'];
    foreach ([[null, [8, 16, 17], 401, 401], [new Actor(42, 'operator'), [8], 403, 403], [new Actor(42, 'operator'), [8, 17], 403, 200], [new Actor(42, 'operator'), [8, 16], 200, 403]] as [$actor, $realms, $exportStatus, $importStatus]) {
        $this->actor = $actor;
        $this->realms = $realms;
        foreach ($export as $path) {
            $status = $this->get($path)->getStatusCode();
            expect($status)->toBe($exportStatus === 200 && str_ends_with($path, 'legacy') ? 302 : $exportStatus, $path);
        }
        foreach ($import as $path) {
            $status = $this->get($path)->getStatusCode();
            $admitted = str_ends_with($path, 'legacy') ? 302 : (str_contains($path, '/diff') ? 409 : 200);
            expect($status)->toBe($importStatus === 200 ? $admitted : $importStatus, $path);
        }
        foreach ($posts as $path) {
            $expected = str_starts_with($path, '/templates/export') ? $exportStatus : $importStatus;
            $status = $this->kernel->handle(Request::create($path, 'POST', ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']))->getStatusCode();
            if ($expected === 200) {
                self::assertGreaterThanOrEqual(400, $status, $path);
                self::assertNotContains($status, [401, 403], $path);
            } else {
                expect($status)->toBe($expected, $path);
            }
        }
    }
    expect($this->calls)->toBe([]);
});

test('export renders the chosen kind and rejects other kinds', function (): void {
    $response = $this->get('/templates/export?export_type=host_template');
    expect($response->getStatusCode())->toBe(200);
    expect($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $html = (string) $response->getContent();
    expect($html)->toContain('name="template_export[_token]"');
    expect($html)->toContain('value="5"');
    self::assertStringContainsString('value="6"', $html, 'Two templates with one name both stay choosable');
    self::assertStringNotContainsString('<script>alert(1)', $html);
    expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');

    foreach (['/templates/export?export_type=user_auth', '/templates/export?export_type[]=host_template', '/templates/export?export_type=host_template&debug=1'] as $path) {
        expect($this->get($path)->getStatusCode())->toBe(400, $path);
    }
    expect($this->calls)->toBe([]);
});

test('export runs only from a validated post with its token', function (): void {
    $path = '/templates/export?export_type=host_template';
    expect($this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3'], 'https://attacker.invalid')->getStatusCode())->toBe(422);
    expect($this->exportPost($path, ['export_item_id' => '77', 'output_format' => '3'])->getStatusCode())->toBe(422);
    expect($this->exportPost($path, ['export_item_id' => '5', 'output_format' => '4'])->getStatusCode())->toBe(422);
    expect($this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3', 'export_type' => 'graph_template'])->getStatusCode())->toBe(422);
    expect($this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3', 'extra' => '1'])->getStatusCode())->toBe(422);
    expect($this->calls)->toBe([]);

    $download = $this->exportPost($path, ['export_item_id' => '9', 'output_format' => '3', 'include_deps' => '1']);
    expect($download->getStatusCode())->toBe(200);
    expect($this->calls)->toBe([['export', 42, ExportType::DeviceTemplate, 9, true]]);
    expect($download->headers->get('Content-Type'))->toBe('application/xml; charset=UTF-8');
    expect($download->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    $disposition = (string) $download->headers->get('Content-Disposition');
    expect($disposition)->toBe('attachment; filename=cacti_host_template_scriptalert1scriptimg_srcx_onerroralert2_x-injected_1.xml');
    expect($download->getContent())->toBe($this->exported->xml);

    $this->calls = [];
    $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3']);
    expect($this->calls)->toBe([['export', 42, ExportType::DeviceTemplate, 5, false]]);
});

test('export formats and export errors', function (): void {
    $path = '/templates/export?export_type=host_template';
    $page = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '1', 'include_deps' => '1']);
    expect($page->getStatusCode())->toBe(200);
    expect((string) $page->getContent())->toContain('<pre>&lt;?xml version=&quot;1.0&quot;?&gt;');
    self::assertStringNotContainsString('<script>alert(1)', (string) $page->getContent());

    $raw = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '2']);
    expect($raw->headers->get('Content-Type'))->toBe('application/xml; charset=UTF-8');
    expect($raw->headers->get('Content-Disposition'))->toBeNull();
    expect($raw->getContent())->toBe($this->exported->xml);

    $this->exported = new ExportedTemplate('<cacti/>', 2);
    $raw = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '2']);
    expect($raw->getContent())->toBe("WARNING: Export Errors Encountered. Refresh Browser Window for Details!\n<cacti/>");
    $download = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3']);
    expect($download->getStatusCode())->toBe(422);
    expect($download->headers->get('Content-Disposition'))->toBeNull();
    expect((string) $download->getContent())->toContain('WARNING: Export Errors Encountered.');

    // The details lib/export.php raised are shown with the warning, not lost.
    $this->exported = new ExportedTemplate('<cacti/>', 1, ['Graph Template includes deleted CDEFs.  Please run database repair script to identify and/or correct.']);
    foreach (['1' => 200, '3' => 422] as $format => $status) {
        $page = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => (string) $format]);
        expect($page->getStatusCode())->toBe($status);
        expect((string) $page->getContent())->toContain('Graph Template includes deleted CDEFs.');
    }
});

test('export denial and failure from the worker', function (): void {
    $path = '/templates/export?export_type=host_template';
    $this->failure = new TemplateExchangeDenied('revoked');
    expect($this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3'])->getStatusCode())->toBe(403);
    $this->failure = new \RuntimeException('worker exited 255');
    $failed = $this->exportPost($path, ['export_item_id' => '5', 'output_format' => '3']);
    expect($failed->getStatusCode())->toBe(502);
    expect((string) $failed->getContent())->toContain('The export failed. Reload before retrying.');
    self::assertStringNotContainsString('worker exited', (string) $failed->getContent());
});

test('a catalog that cannot be read stops every page before the worker', function (): void {
    $token = $this->previewToken('/templates/import', $this->file('template.xml', $this->templateXml()));
    $this->calls = [];
    $this->catalogFailure = new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused');

    $export = $this->get('/templates/export?export_type=host_template');
    expect($export->getStatusCode())->toBe(502);
    expect($export->getContent())->toBe('Unable to load the templates. Reload before retrying.');
    expect($this->exportPost('/templates/export?export_type=host_template', ['export_item_id' => '5', 'output_format' => '3'])->getStatusCode())->toBe(502);
    foreach (['/templates/import', '/templates/packages'] as $path) {
        $page = $this->get($path);
        expect($page->getStatusCode())->toBe(502, $path);
        expect($page->getContent())->toBe('Unable to load the import form. Reload before retrying.');
        expect($page->headers->get('Cache-Control'))->toBe('no-store, private');
    }
    expect($this->upload('/templates/import', $this->file('template.xml', $this->templateXml()))->getStatusCode())->toBe(502);
    $confirm = $this->confirm('/templates/import/confirm', $token, ['hash_0d0000a1b2c3']);
    expect($confirm->getStatusCode())->toBe(502);
    self::assertStringNotContainsString('SQLSTATE', (string) $confirm->getContent());
    expect($this->calls)->toBe([]);
    expect($this->staged())->toHaveCount(1, 'The upload is still there to confirm once the database answers');

    $this->catalogFailure = null;
    expect($this->confirm('/templates/import/confirm', $token, ['hash_0d0000a1b2c3'])->getStatusCode())->toBe(303);
});

test('the import pages accept only their own query', function (): void {
    foreach (['/templates/import', '/templates/packages'] as $path) {
        foreach (['?debug=1', '?imported=2', '?imported=1&debug=1', '?imported[]=1'] as $query) {
            $response = $this->get($path . $query);
            expect($response->getStatusCode())->toBe(400, $path . $query);
            expect($response->getContent())->toBe('Invalid import request.');
        }
        expect($this->get($path . '?imported=1')->getStatusCode())->toBe(200, $path);
    }
    expect($this->upload('/templates/import?debug=1', $this->file('template.xml', $this->templateXml()))->getStatusCode())->toBe(400);
    expect($this->calls)->toBe([]);
    expect($this->staged())->toBe([]);
});

test('a selection must be a plain list of names', function (): void {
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
        expect($response->getStatusCode())->toBe(400, $case);
        expect($response->getContent())->toBe('Invalid import selection.', $case);
    }
    expect($this->calls)->toBe([]);
    expect($this->staged())->toHaveCount(1, 'A refused selection does not claim the upload');
});

test('a file comparison that is denied refused or fails shows no difference', function (): void {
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
        expect($response->getStatusCode())->toBe($status, $failure::class);
        expect($response->getContent())->toBe($message, $failure::class);
        expect($response->headers->get('Cache-Control'))->toBe('no-store, private');
        expect(array_slice($this->calls[0], 0, 2))->toBe(['diff', 42]);
    }
    expect($this->staged())->toHaveCount(1, 'A failed comparison leaves the upload for the confirm step');

    $this->failure = null;
    expect($this->get($path)->getStatusCode())->toBe(200);
    expect($this->get('/templates/packages/diff?token=' . $token . '&file=' . rawurlencode("scripts/a\n.php"))->getStatusCode())->toBe(400);
    expect($this->get('/templates/packages/diff?token=' . $token)->getStatusCode())->toBe(400);
});

test('template upload needs its token and an xml file', function (): void {
    expect((string) $this->get('/templates/import')->getContent())->toContain('name="import_upload[_token]"');
    expect($this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), origin: 'https://attacker.invalid')->getStatusCode())->toBe(422);
    $png = $this->upload('/templates/import', $this->file('template.xml', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true)));
    expect($png->getStatusCode())->toBe(422);
    expect((string) $png->getContent())->toContain('Select an XML template file.');
    expect($this->upload('/templates/import', null)->getStatusCode())->toBe(422);
    expect($this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), ['graph_width' => '0'])->getStatusCode())->toBe(422);
    expect($this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), ['image_format' => '2'])->getStatusCode())->toBe(422);
    expect($this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), ['data_source_profile' => '99'])->getStatusCode())->toBe(422);
    expect($this->calls)->toBe([]);
    expect($this->staged())->toBe([]);
});

test('template preview is staged for this account and escaped', function (): void {
    $response = $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), ['data_source_profile' => '0', 'remove_orphans' => '1']);
    expect($response->getStatusCode())->toBe(200);
    expect($this->calls)->toHaveCount(1);
    [$operation, $actor, $kind, $path, $options, $bytes] = $this->calls[0];
    expect([$operation, $actor, $kind])->toBe(['preview', 42, ImportKind::Template]);
    expect($bytes)->toBe($this->templateXml());
    expect($this->staged())->toBe([$path]);
    expect(fileperms($path) & 0777)->toBe(0600);
    expect($options)->toEqual(new ImportOptions(null, true, false, 3, 700, 200));

    $html = (string) $response->getContent();
    $document = new \DOMDocument();
    expect(@$document->loadHTML($html))->toBeTrue();
    $xpath = new \DOMXPath($document);
    expect($xpath->query('//main//script|//main//img|//*[@onerror]|//*[@onclick]')->length)->toBe(0);
    // The name cell, the checkbox's accessible name, the difference and the orphan.
    expect(substr_count($html, '&lt;script&gt;alert(1)&lt;/script&gt;'))->toBe(5);
    expect($xpath->query('//input[@name="selection[]"][@value="hash_0d0000a1b2c3"][@checked]')->length)->toBe(1);
    expect(trim($xpath->query('//main//tbody/tr/td[2]')->item(0)?->textContent ?? ''))->toBe('Device Template');
    expect($html)->toContain('Met: 2');
    expect($html)->toContain('Unmet: 1');
    expect($xpath->query('//input[@name="import_confirm[token]"]')->length)->toBe(1);
    expect($xpath->query('//input[@name="import_confirm[_token]"]')->length)->toBe(1);
    expect($xpath->query('//form[@action="/templates/import/confirm"][@method="post"]')->length)->toBe(1);
});

test('a template preview lists the files it uses', function (): void {
    $this->preview = new ImportPreview($this->preview->templates, [
        ['name' => '/var/www/scripts/ss_' . self::HOSTILE . '.php', 'statuses' => ['found']],
        ['name' => '/var/www/resource/query.xml', 'statuses' => ['notreadable']],
        ['name' => '/var/www/scripts/gone.php', 'statuses' => ['missing']],
    ]);
    $response = $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()));
    expect($response->getStatusCode())->toBe(200);
    $document = new \DOMDocument();
    expect(@$document->loadHTML((string) $response->getContent()))->toBeTrue();
    $xpath = new \DOMXPath($document);
    $rows = [];
    foreach ($xpath->query('//table[caption[contains(., "Import Files")]]/tbody/tr') ?: [] as $row) {
        $rows[] = [trim($row->childNodes->item(1)->textContent), trim($xpath->query('.//span', $row)->item(0)->textContent), $xpath->query('.//span', $row)->item(0)->getAttribute('class')];
    }
    expect($rows)->toBe([
        ['/var/www/scripts/ss_' . self::HOSTILE . '.php', 'Exists', 'deviceUp'],
        ['/var/www/resource/query.xml', 'Not Readable', 'deviceRecovering'],
        ['/var/www/scripts/gone.php', 'Not Found', 'deviceDown'],
    ]);
    expect($xpath->query('//input[@name="files[]"]')->length)->toBe(0, 'A template\'s files are listed, not selected');

    // Files alone are not something to import.
    $this->preview = new ImportPreview([], $this->preview->files);
    expect($this->upload('/templates/import', $this->file('template.xml', $this->templateXml()))->getStatusCode())->toBe(422);
    expect($this->staged())->toHaveCount(1, 'Only the first preview is staged');
});

test('confirm imports the selection and removes the upload', function (): void {
    $token = $this->previewToken('/templates/import', $this->file('template.xml', $this->templateXml()));
    $this->calls = [];

    expect($this->confirm('/templates/import/confirm', $token, ['hash_0d0000a1b2c3'], origin: 'https://attacker.invalid')->getStatusCode())->toBe(422);
    expect($this->confirm('/templates/import/confirm', $token, ['hash" onclick="x'])->getStatusCode())->toBe(400);
    expect($this->confirm('/templates/import/confirm', $token, ['hash_0d0000a1b2c3'], ['scripts/x.php'])->getStatusCode())->toBe(422);
    expect($this->confirm('/templates/import/confirm', 'not-a-token', [])->getStatusCode())->toBe(422);
    expect($this->confirm('/templates/import/confirm', str_repeat('b', 32), [])->getStatusCode())->toBe(409);
    expect($this->confirm('/templates/packages/confirm', $token, [])->getStatusCode())->toBe(409, 'A template upload is not a package upload');
    $this->actor = new Actor(43, 'other');
    expect($this->confirm('/templates/import/confirm', $token, [])->getStatusCode())->toBe(409, 'An upload belongs to the account that staged it');
    $this->actor = new Actor(42, 'operator');
    expect($this->calls)->toBe([]);
    expect($this->staged())->toHaveCount(1);

    expect($this->confirm('/templates/import/confirm', $token, [], ["scripts/\xff.php"])->getStatusCode())->toBe(400, 'A file name must be UTF-8');
    $long = array_map(static fn(int $i): string => 'scripts/' . str_pad((string) $i, 500, 'x') . '.php', range(1, 2000));
    expect($this->confirm('/templates/import/confirm', $token, [], $long)->getStatusCode())->toBe(400, 'A selection must fit the worker command');
    expect($this->calls)->toBe([]);

    // While the worker imports, a second confirm of the token finds it claimed.
    $this->duringImport = function (string $path): void {
        self::assertFileExists($path);
        expect($this->staged())->toBe([]);
        expect((new FilesystemImportStaging($this->directory . '/staging'))->claim(42, ImportKind::Template, (string) preg_replace('/\A.*-([0-9a-f]{32})\.claimed\z/', '$1', $path)))->toBeNull();
    };
    $response = $this->confirm('/templates/import/confirm', $token, ['hash_0d0000a1b2c3', 'hash_0d0000a1b2c3'], options: ['data_source_profile' => '2', 'replace_svalues' => '1']);
    expect($response->getStatusCode())->toBe(303);
    expect($response->headers->get('Location'))->toBe('/templates/import?imported=1');
    expect($this->calls)->toHaveCount(1);
    expect(array_slice($this->calls[0], 0, 3))->toBe(['import', 42, ImportKind::Template]);
    expect($this->calls[0][4])->toEqual(new ImportOptions(2, false, true, 3, 700, 200));
    expect($this->calls[0][5])->toBe(['hash_0d0000a1b2c3']);
    expect($this->calls[0][6])->toBe([]);
    expect($this->staged())->toBe([]);
    expect(glob($this->directory . '/staging/*.claimed') ?: [])->toBe([]);
    expect((string) $this->get('/templates/import?imported=1')->getContent())->toContain('<output>The Template Import Succeeded.</output>');
    expect($this->confirm('/templates/import/confirm', $token, [])->getStatusCode())->toBe(409, 'An upload imports once');
});

test('a failed or uncertain import keeps the upload', function (): void {
    $token = $this->previewToken('/templates/import', $this->file('template.xml', $this->templateXml()));
    $this->outcome = new ImportOutcome(false, ['Unmet dependency: ' . self::HOSTILE]);
    $failed = $this->confirm('/templates/import/confirm', $token, []);
    expect($failed->getStatusCode())->toBe(422);
    expect((string) $failed->getContent())->toContain('The Template XML file validation failed.');
    expect((string) $failed->getContent())->toContain('Unmet dependency: &lt;script&gt;');
    expect($this->staged())->toHaveCount(1);

    $this->failure = new \RuntimeException('connection lost');
    $uncertain = $this->confirm('/templates/import/confirm', $token, []);
    expect($uncertain->getStatusCode())->toBe(502);
    expect($this->staged())->toHaveCount(1);

    $this->failure = new TemplateExchangeDenied('revoked');
    expect($this->confirm('/templates/import/confirm', $token, [])->getStatusCode())->toBe(403);
    expect($this->staged())->toHaveCount(1);

    $this->failure = new \InvalidArgumentException('The worker refused the request.');
    expect($this->confirm('/templates/import/confirm', $token, [])->getStatusCode())->toBe(422);
    expect($this->staged())->toHaveCount(1);
    expect(glob($this->directory . '/staging/*.claimed') ?: [])->toBe([]);
});

test('a package that no longer verifies is discarded at confirm', function (): void {
    $this->preview = new ImportPreview([], [['name' => 'scripts/a.php', 'statuses' => ['writable', 'new']]], ['name' => 'Signed', 'author' => '', 'homepage' => '', 'email' => '', 'version' => '', 'copyright' => '', 'class' => '']);
    $token = $this->previewToken('/templates/packages', $this->file('package.xml.gz', self::package()));
    $staged = $this->staged();
    expect($staged)->toHaveCount(1);
    file_put_contents($staged[0], (string) gzencode('<xml/>'));
    $this->calls = [];

    $response = $this->confirm('/templates/packages/confirm', $token, []);
    expect($response->getStatusCode())->toBe(422);
    expect($this->calls)->toBe([]);
    expect($this->staged())->toBe([]);
    expect(glob($this->directory . '/staging/*.claimed') ?: [])->toBe([]);
});

test('a preview that reports problems or fails stages nothing', function (): void {
    $this->preview = new ImportPreview([], [], null, ['XML parse error.']);
    $response = $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()));
    expect($response->getStatusCode())->toBe(422);
    expect((string) $response->getContent())->toContain('XML parse error.');
    expect($this->staged())->toBe([]);

    foreach ([[new \RuntimeException('worker exited 255'), 502], [new TemplateExchangeDenied('revoked'), 403], [new \InvalidArgumentException('refused'), 422]] as [$failure, $status]) {
        $this->failure = $failure;
        expect($this->upload('/templates/import', $this->file('template.xml', $this->templateXml()))->getStatusCode())->toBe($status);
        expect($this->staged())->toBe([], $failure::class);
    }
});

test('a package is verified before it is staged or parsed', function (): void {
    $unsigned = $this->upload('/templates/packages', $this->file('package.xml.gz', (string) gzencode('<xml><info><name>Unsigned</name></info></xml>')));
    expect($unsigned->getStatusCode())->toBe(422);
    expect((string) $unsigned->getContent())->toContain('The package is damaged or is not signed by a trusted key.');
    $plain = $this->upload('/templates/packages', $this->file('package.xml.gz', $this->templateXml()));
    expect($plain->getStatusCode())->toBe(422);
    expect((string) $plain->getContent())->toContain('Select a gzip-compressed package file.');
    $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    self::assertNotFalse($other);
    expect($this->upload('/templates/packages', $this->file('package.xml.gz', self::package($other)))->getStatusCode())->toBe(422);
    expect($this->calls)->toBe([]);
    expect($this->staged())->toBe([]);

    $this->preview = new ImportPreview(
        [['hash' => 'hash_0d0000a1b2c3', 'type' => 'host_template', 'name' => 'Device', 'status' => 'new', 'met' => 0, 'unmet' => 0, 'differences' => [], 'orphans' => []]],
        [['name' => 'scripts/ss_<b>.php', 'statuses' => ['writable', 'differences']], ['name' => 'resource/new.xml', 'statuses' => ['writable', 'new']]],
        ['name' => self::HOSTILE, 'author' => 'Author', 'homepage' => 'javascript:alert(1)', 'email' => 'a@example.com', 'version' => '1', 'copyright' => 'GPL', 'class' => ''],
    );
    $response = $this->upload('/templates/packages', $this->file('package.xml.gz', self::package()));
    expect($response->getStatusCode())->toBe(200);
    expect(array_slice($this->calls[0], 0, 3))->toBe(['preview', 42, ImportKind::Package]);
    $html = (string) $response->getContent();
    self::assertStringNotContainsString('href="javascript:', $html);
    self::assertStringNotContainsString('<script>alert(1)', $html);
    preg_match('#name="import_confirm\[token\]"[^>]*value="([0-9a-f]{32})"#', $html, $match);
    self::assertNotEmpty($match);
    expect($html)->toContain('href="/templates/packages/diff?token=' . $match[1] . '&amp;file=scripts/ss_%3Cb%3E.php"');

    $this->calls = [];
    $diff = $this->get('/templates/packages/diff?token=' . $match[1] . '&file=scripts/ss_%3Cb%3E.php');
    expect($diff->getStatusCode())->toBe(200);
    expect(array_slice($this->calls[0], 0, 2))->toBe(['diff', 42]);
    expect($this->calls[0][3])->toBe('scripts/ss_<b>.php');
    expect((string) $diff->getContent())->toContain('<del>echo &quot;&lt;script&gt;');
    expect($this->get('/templates/packages/diff?token=' . $match[1] . '&file=scripts/x.php&debug=1')->getStatusCode())->toBe(400);
    expect($this->get('/templates/packages/diff?token=' . $match[1] . '&file[]=x')->getStatusCode())->toBe(400);
    $this->actor = new Actor(43, 'other');
    expect($this->get('/templates/packages/diff?token=' . $match[1] . '&file=scripts/x.php')->getStatusCode())->toBe(409);
    $this->actor = new Actor(42, 'operator');

    $this->calls = [];
    $confirmed = $this->confirm('/templates/packages/confirm', $match[1], [], ['scripts/ss_<b>.php']);
    expect($confirmed->getStatusCode())->toBe(303);
    expect($confirmed->headers->get('Location'))->toBe('/templates/packages?imported=1');
    expect($this->calls[0][5])->toBe([]);
    expect($this->calls[0][6])->toBe(['scripts/ss_<b>.php']);
});

test('french requests translate the form and its validation errors', function (): void {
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
    expect($response->getStatusCode())->toBe(422);
    $html = (string) $response->getContent();
    expect($html)->toContain('<html lang="fr">');
    // The validator translates in its own domain; the form hands it this page's French text.
    expect($html)->toContain('Saisissez un nombre entier.');
    self::assertStringNotContainsString('Enter a whole number.', $html);
    // Range keeps Symfony's own message, which the validator translates.
    $range = (string) $this->upload('/templates/import', $this->file('template.xml', $this->templateXml()), ['graph_width' => '0'])->getContent();
    expect($range)->toContain('Cette valeur doit être comprise entre 1 et');
    expect((string) $this->get('/templates/export?export_type=host_template')->getContent())->toContain('Sélectionner');
    expect($this->calls)->toBe([]);
});

test('legacy entries only navigate', function (): void {
    $response = $this->get('/templates/export/legacy?export_type=data_query');
    expect($response->getStatusCode())->toBe(302);
    expect($response->headers->get('Location'))->toBe('/templates/export?export_type=data_query');
    expect($this->get('/templates/export/legacy?export_type=user_auth')->headers->get('Location'))->toBe('/templates/export');
    expect($this->get('/templates/import/legacy?action=import')->headers->get('Location'))->toBe('/templates/import');
    expect($this->get('/templates/packages/legacy')->headers->get('Location'))->toBe('/templates/packages');
    foreach (['/templates/export/legacy', '/templates/import/legacy', '/templates/packages/legacy'] as $path) {
        $old = Request::create($path, 'POST', ['action' => 'save', 'export_item_id' => '5', 'save_component_import' => '1'], [], ['import_file' => $this->file('template.xml', $this->templateXml())], ['HTTP_ORIGIN' => 'http://localhost']);
        expect($this->kernel->handle($old)->getStatusCode())->toBe(409, $path);
    }
    expect($this->calls)->toBe([]);
    expect($this->staged())->toBe([]);
});
