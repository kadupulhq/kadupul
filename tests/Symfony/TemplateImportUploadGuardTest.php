<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Application\Port\TemplateExchangeCatalog;
use Kadupul\Platform\Application\Port\TemplateExchangeWorker;
use Kadupul\Platform\Infrastructure\Package\FilesystemImportStaging;
use Kadupul\Platform\Infrastructure\Package\PackageVerifier;
use Kadupul\Platform\Infrastructure\Symfony\Controller\TemplateImportController;
use Kadupul\Platform\Infrastructure\Symfony\TemplateExchangeGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Translation\IdentityTranslator;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The upload form's File constraint already refuses a failed, empty or
 * oversized upload (TemplateExchangeRoutesTest). The controller checks the
 * file again when it reads it, so the form here accepts whatever it is given:
 * what the controller then refuses, it refuses on its own.
 */
final class TemplateImportUploadGuardTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/kadupul-import-guard-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
    }

    protected function tearDown(): void
    {
        // A failed test may have staged a file; remove it so the directory can go.
        foreach (array_merge(glob($this->directory . '/staging/*') ?: [], glob($this->directory . '/*') ?: []) as $entry) {
            is_dir($entry) ? rmdir($entry) : unlink($entry);
        }
        rmdir($this->directory);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function uploadsTheFormWouldNotPass(): iterable
    {
        yield 'a template that PHP did not receive as an upload' => ['template', '<cacti/>', false];
        yield 'a package that PHP did not receive as an upload' => ['package', (string) gzencode('<xml/>'), false];
        yield 'a template file that is empty when it is read' => ['template', '', true];
    }

    #[DataProvider('uploadsTheFormWouldNotPass')]
    public function testAnUploadTheControllerCannotReadIsRefusedBeforeStagingOrTheWorker(string $kind, string $bytes, bool $received): void
    {
        $path = $this->directory . '/php-upload';
        self::assertNotFalse(file_put_contents($path, $bytes));
        // Outside test mode an UploadedFile is valid only when PHP itself received it, which this file was not.
        $file = new UploadedFile($path, $kind === 'package' ? 'package.xml.gz' : 'template.xml', null, UPLOAD_ERR_OK, $received);
        self::assertSame($received, $file->isValid());

        $errors = [];
        $form = $this->createMock(FormInterface::class);
        $form->method('handleRequest')->willReturnSelf();
        $form->method('isSubmitted')->willReturn(true);
        $form->method('isValid')->willReturn(true);
        $form->method('getData')->willReturn(['import_file' => $file, 'options' => ['data_source_profile' => 1, 'remove_orphans' => false, 'replace_svalues' => false, 'image_format' => 3, 'graph_width' => 700, 'graph_height' => 200]]);
        $form->method('addError')->willReturnCallback(static function (FormError $error) use (&$errors, $form): FormInterface {
            $errors[] = $error->getMessage();

            return $form;
        });
        $form->method('createView')->willReturn(new FormView());
        $forms = $this->createMock(FormFactoryInterface::class);
        $forms->method('create')->willReturn($form);

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn(new InMemoryUser('42', null));
        $security->method('isGranted')->willReturnCallback(static fn(mixed $attribute): bool => $attribute === TemplateExchangeGate::IMPORT);
        $catalog = $this->createMock(TemplateExchangeCatalog::class);
        $catalog->method('dataSourceProfiles')->willReturn([1 => 'System Default']);
        $catalog->method('defaultProfile')->willReturn(1);
        $catalog->method('graphDefaults')->willReturn(['image_format' => 3, 'graph_width' => 700, 'graph_height' => 200]);
        $worker = $this->createMock(TemplateExchangeWorker::class);
        $worker->expects(self::never())->method(self::anything());
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/templates/import');
        $translator = new IdentityTranslator();
        $staging = $this->directory . '/staging';

        $controller = new TemplateImportController(
            new TemplateExchangeGate($security, $translator),
            $catalog,
            $worker,
            new FilesystemImportStaging($staging),
            new PackageVerifier([]),
            $forms,
            new Environment(new ArrayLoader(['platform/template_import.html.twig' => '{{ kind }} upload form'])),
            $urls,
            $translator,
        );
        $response = $controller->upload(Request::create('/templates/import', 'POST'), $kind);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame($kind . ' upload form', $response->getContent());
        self::assertSame(['Select a valid file to import.'], $errors);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertDirectoryDoesNotExist($staging, 'Nothing was staged');
    }
}
