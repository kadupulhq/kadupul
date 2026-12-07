<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\Platform\Application\Port\ImportStaging;
use Kadupul\Platform\Application\Port\TemplateExchangeCatalog;
use Kadupul\Platform\Application\Port\TemplateExchangeDenied;
use Kadupul\Platform\Application\Port\TemplateExchangeWorker;
use Kadupul\Platform\Application\ReadModel\ImportPreview;
use Kadupul\Platform\Domain\TemplateExchange\ImportKind;
use Kadupul\Platform\Infrastructure\Package\PackageRejected;
use Kadupul\Platform\Infrastructure\Package\PackageVerifier;
use Kadupul\Platform\Infrastructure\Symfony\Form\ImportConfirmType;
use Kadupul\Platform\Infrastructure\Symfony\Form\ImportOptionsType;
use Kadupul\Platform\Infrastructure\Symfony\Form\ImportUploadType;
use Kadupul\Platform\Infrastructure\Symfony\TemplateExchangeGate;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * templates_import.php and package_import.php. A POST with a CSRF token
 * uploads the file; a package's signature is verified before anything parses
 * it. The upload is staged and previewed, and a second POST with its own
 * token imports the selected templates and files.
 */
final readonly class TemplateImportController
{
    public const int MAX_SELECTION = 10000;
    private const array ROUTES = ['template' => 'platform_template_import', 'package' => 'platform_package_import'];

    public function __construct(
        private TemplateExchangeGate $gate,
        private TemplateExchangeCatalog $catalog,
        private TemplateExchangeWorker $worker,
        private ImportStaging $staging,
        private PackageVerifier $verifier,
        private FormFactoryInterface $forms,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {}

    #[Route('/templates/import', name: 'platform_template_import', defaults: ['kind' => 'template'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/templates/packages', name: 'platform_package_import', defaults: ['kind' => 'package'], methods: ['GET', 'HEAD', 'POST'])]
    public function upload(Request $request, string $kind): Response
    {
        $kind = ImportKind::from($kind);
        $actor = $this->gate->admit(TemplateExchangeGate::IMPORT);
        if ($actor instanceof Response) {
            return $actor;
        }
        $query = $request->query->all();
        if ($query !== [] && $query !== ['imported' => '1']) {
            return $this->gate->refuse('Invalid import request.', 400);
        }
        try {
            $profiles = $this->catalog->dataSourceProfiles();
            $defaults = $this->defaults();
        } catch (\Throwable) {
            return $this->gate->refuse('Unable to load the import form. Reload before retrying.', 502);
        }
        $form = $this->forms->create(ImportUploadType::class, ['options' => $defaults], $this->formOptions($kind, $profiles) + [
            'action' => $this->urls->generate(self::ROUTES[$kind->value]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{import_file: UploadedFile, options: array<string, mixed>} $data */
            $data = $form->getData();
            try {
                $options = ImportOptionsType::toOptions($data['options']);
                $bytes = $this->read($kind, $data['import_file']);
                $token = $this->staging->stage($actor, $kind, $bytes);
                $path = $this->staging->path($actor, $kind, $token) ?? throw new \RuntimeException('Staged upload missing.');
                $preview = $this->worker->preview($actor, $kind, $path, $options);
                if ($preview->messages !== [] || ($preview->templates === [] && $preview->files === [])) {
                    $this->staging->discard($actor, $kind, $token);
                    $form->addError(new FormError($this->translator->trans($kind === ImportKind::Package ? 'The package could not be previewed.' : 'The Template XML file validation failed.', [], 'template_exchange')));
                    foreach ($preview->messages as $message) {
                        $form->addError(new FormError($message));
                    }
                } else {
                    $confirm = $this->forms->create(ImportConfirmType::class, ['token' => $token, 'options' => $data['options']], $this->formOptions($kind, $profiles) + [
                        'action' => $this->urls->generate(self::ROUTES[$kind->value] . '_confirm'),
                    ]);

                    return $this->render($kind, $form, $confirm, $preview, $token, 200);
                }
            } catch (TemplateExchangeDenied) {
                return $this->gate->refuse('Access denied.', 403);
            } catch (PackageRejected) {
                $form->addError(new FormError($this->translator->trans('The package is damaged or is not signed by a trusted key.', [], 'template_exchange')));
            } catch (\InvalidArgumentException) {
                $form->addError(new FormError($this->translator->trans('Select a valid file to import.', [], 'template_exchange')));
            } catch (\Throwable) {
                $status = 502;
                $form->addError(new FormError($this->translator->trans('The preview failed. Reload before retrying.', [], 'template_exchange')));
            }
        }

        return $this->render($kind, $form, null, null, null, $status, isset($query['imported']));
    }

    #[Route('/templates/import/confirm', name: 'platform_template_import_confirm', defaults: ['kind' => 'template'], methods: ['POST'])]
    #[Route('/templates/packages/confirm', name: 'platform_package_import_confirm', defaults: ['kind' => 'package'], methods: ['POST'])]
    public function confirm(Request $request, string $kind): Response
    {
        $kind = ImportKind::from($kind);
        $actor = $this->gate->admit(TemplateExchangeGate::IMPORT);
        if ($actor instanceof Response) {
            return $actor;
        }
        try {
            $profiles = $this->catalog->dataSourceProfiles();
        } catch (\Throwable) {
            return $this->gate->refuse('Unable to load the import form. Reload before retrying.', 502);
        }
        $form = $this->forms->create(ImportConfirmType::class, null, $this->formOptions($kind, $profiles));
        $form->handleRequest($request);
        if (!$form->isSubmitted() || $request->query->all() !== []) {
            return $this->gate->refuse('Invalid import request.', 400);
        }
        try {
            $hashes = self::list($request, 'selection', '/\A[A-Za-z0-9_]{1,128}\z/D');
            $files = self::list($request, 'files', '/\A[^\x00-\x1f]{1,512}\z/D');
        } catch (\InvalidArgumentException|BadRequestException) {
            return $this->gate->refuse('Invalid import selection.', 400);
        }
        if (!$form->isValid() || ($kind === ImportKind::Template && $files !== [])) {
            return $this->gate->refuse('Invalid import request.', 422);
        }
        /** @var array{token: string, options: array<string, mixed>} $data */
        $data = $form->getData();
        $path = $this->staging->path($actor, $kind, $data['token']);
        if ($path === null) {
            return $this->gate->refuse('The upload expired or was already imported. Upload the file again.', 409);
        }
        try {
            if ($kind === ImportKind::Package) {
                // The staged copy is ours, but verify again before the worker reads it.
                $this->verifier->verify($path);
            }
            $outcome = $this->worker->import($actor, $kind, $path, ImportOptionsType::toOptions($data['options']), $hashes, $files);
        } catch (TemplateExchangeDenied) {
            return $this->gate->refuse('Access denied.', 403);
        } catch (\Throwable) {
            // The outcome is unknown: keep the upload so the operator can check and retry.
            return $this->gate->refuse('The import outcome is uncertain. Check the templates before retrying.', 502);
        }
        if (!$outcome->succeeded) {
            $upload = $this->forms->create(ImportUploadType::class, ['options' => $data['options']], $this->formOptions($kind, $profiles) + [
                'action' => $this->urls->generate(self::ROUTES[$kind->value]),
            ]);
            $upload->addError(new FormError($this->translator->trans($kind === ImportKind::Package ? 'The Package Import Failed.' : 'The Template XML file validation failed.', [], 'template_exchange')));
            foreach ($outcome->messages as $message) {
                $upload->addError(new FormError($message));
            }

            return $this->render($kind, $upload, null, null, null, 422, false, $outcome->files);
        }
        $this->staging->discard($actor, $kind, $data['token']);

        return new RedirectResponse($this->urls->generate(self::ROUTES[$kind->value], ['imported' => '1']), 303, TemplateExchangeGate::HEADERS);
    }

    #[Route('/templates/packages/diff', name: 'platform_package_diff', methods: ['GET', 'HEAD'])]
    public function diff(Request $request): Response
    {
        $actor = $this->gate->admit(TemplateExchangeGate::IMPORT);
        if ($actor instanceof Response) {
            return $actor;
        }
        $query = $request->query->all();
        $token = $query['token'] ?? null;
        $file = $query['file'] ?? null;
        if (array_diff(array_keys($query), ['token', 'file']) !== [] || !is_string($token) || !is_string($file)
            || preg_match('/\A[^\x00-\x1f]{1,512}\z/D', $file) !== 1) {
            return $this->gate->refuse('Invalid file comparison request.', 400);
        }
        $path = $this->staging->path($actor, ImportKind::Package, $token);
        if ($path === null) {
            return $this->gate->refuse('The upload expired or was already imported. Upload the file again.', 409);
        }
        try {
            $diff = $this->worker->packageFileDiff($actor, $path, $file);
        } catch (TemplateExchangeDenied) {
            return $this->gate->refuse('Access denied.', 403);
        } catch (\InvalidArgumentException) {
            return $this->gate->refuse('Invalid file comparison request.', 400);
        } catch (\Throwable) {
            return $this->gate->refuse('Unable to compare the file. Reload before retrying.', 502);
        }

        return new Response($request->isMethod('HEAD') ? '' : $this->twig->render('platform/package_file_diff.html.twig', ['diff' => $diff]), 200, TemplateExchangeGate::HEADERS);
    }

    /** @throws \InvalidArgumentException|PackageRejected */
    private function read(ImportKind $kind, UploadedFile $file): string
    {
        // isValid() is UPLOAD_ERR_OK plus is_uploaded_file() outside tests.
        if (!$file->isValid()) {
            throw new \InvalidArgumentException('Invalid upload.');
        }
        if ($kind === ImportKind::Package) {
            // Before any XML parsing, staging or worker: a package must verify.
            $this->verifier->verify($file->getPathname());
        }
        $bytes = file_get_contents($file->getPathname(), false, null, 0, $kind->maxUploadBytes() + 1);
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > $kind->maxUploadBytes()) {
            throw new \InvalidArgumentException('Invalid upload.');
        }

        return $bytes;
    }

    /**
     * @return list<string>
     * @throws \InvalidArgumentException|BadRequestException
     */
    private static function list(Request $request, string $name, string $pattern): array
    {
        $values = $request->request->all($name);
        if (!array_is_list($values) || count($values) > self::MAX_SELECTION) {
            throw new \InvalidArgumentException('Invalid selection.');
        }
        foreach ($values as $value) {
            if (!is_string($value) || preg_match($pattern, $value) !== 1) {
                throw new \InvalidArgumentException('Invalid selection.');
            }
        }

        /** @var list<string> $values */
        return array_values(array_unique($values));
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        $graph = $this->catalog->graphDefaults();

        return [
            'data_source_profile' => $this->catalog->defaultProfile() ?? 0,
            'remove_orphans' => false,
            'replace_svalues' => false,
            'image_format' => $graph['image_format'],
            'graph_width' => $graph['graph_width'],
            'graph_height' => $graph['graph_height'],
        ];
    }

    /**
     * @param array<int, string> $profiles
     * @return array<string, mixed>
     */
    private function formOptions(ImportKind $kind, array $profiles): array
    {
        return ['kind' => $kind, 'profiles' => $profiles, 'create_label' => $this->translator->trans('Create New from Template', [], 'template_exchange')];
    }

    /**
     * @param FormInterface<mixed> $upload
     * @param FormInterface<mixed>|null $confirm
     * @param array<string, string> $written
     */
    private function render(ImportKind $kind, FormInterface $upload, ?FormInterface $confirm, ?ImportPreview $preview, ?string $token, int $status, bool $imported = false, array $written = []): Response
    {
        return new Response($this->twig->render('platform/template_import.html.twig', [
            'kind' => $kind->value,
            'upload' => $upload->createView(),
            'confirm' => $confirm?->createView(),
            'preview' => $preview,
            'token' => $token,
            'imported' => $imported,
            'written' => $written,
        ]), $status, TemplateExchangeGate::HEADERS);
    }
}
