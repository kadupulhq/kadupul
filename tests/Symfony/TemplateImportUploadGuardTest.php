<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\TemplateImportUploadGuard;

use Kadupul\Platform\Application\Port\TemplateExchangeCatalog;
use Kadupul\Platform\Application\Port\TemplateExchangeWorker;
use Kadupul\Platform\Infrastructure\Package\FilesystemImportStaging;
use Kadupul\Platform\Infrastructure\Package\PackageVerifier;
use Kadupul\Platform\Infrastructure\Symfony\Controller\TemplateImportController;
use Kadupul\Platform\Infrastructure\Symfony\TemplateExchangeGate;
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

// The upload form's File constraint already refuses a failed, empty or
// oversized upload (TemplateExchangeRoutesTest). The controller checks the
// file again when it reads it, so the form here accepts whatever it is given:
// what the controller then refuses, it refuses on its own.

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/kadupul-import-guard-' . bin2hex(random_bytes(8));
    expect(mkdir($this->directory, 0700))->toBeTrue();
});

afterEach(function (): void {
    // A failed test may have staged a file; remove it so the directory can go.
    foreach (array_merge(glob($this->directory . '/staging/*') ?: [], glob($this->directory . '/*') ?: []) as $entry) {
        is_dir($entry) ? rmdir($entry) : unlink($entry);
    }
    rmdir($this->directory);
});

dataset('uploads the form would not pass', function (): iterable {
    yield 'a template that PHP did not receive as an upload' => ['template', '<cacti/>', false];
    yield 'a package that PHP did not receive as an upload' => ['package', (string) gzencode('<xml/>'), false];
    yield 'a template file that is empty when it is read' => ['template', '', true];
});

test('an upload the controller cannot read is refused before staging or the worker', function (string $kind, string $bytes, bool $received): void {
    $path = $this->directory . '/php-upload';
    expect(file_put_contents($path, $bytes))->not->toBeFalse();
    // Outside test mode an UploadedFile is valid only when PHP itself received it, which this file was not.
    $file = new UploadedFile($path, $kind === 'package' ? 'package.xml.gz' : 'template.xml', null, UPLOAD_ERR_OK, $received);
    expect($file->isValid())->toBe($received);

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
    $worker->expects($this->never())->method($this->anything());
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

    expect($response->getStatusCode())->toBe(422)
        ->and($response->getContent())->toBe($kind . ' upload form')
        ->and($errors)->toBe(['Select a valid file to import.'])
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($staging)->not->toBeDirectory('Nothing was staged');
})->with('uploads the form would not pass');
