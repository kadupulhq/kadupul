<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Form;

use Kadupul\Platform\Domain\TemplateExchange\ImportKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The upload step of templates_import.php and package_import.php. The File
 * constraint checks the size and the MIME type of the file's content, not
 * the type the browser claimed.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ImportUploadType extends AbstractType
{
    public function __construct(private readonly TranslatorInterface $translator) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var ImportKind $kind */
        $kind = $options['kind'];
        $package = $kind === ImportKind::Package;
        $builder
            ->add('import_file', FileType::class, [
                'label' => $package ? 'Local Package Import File' : 'Import Template from Local File',
                'help' => $package ? 'The *.xml.gz file located on your Local machine to Upload and Import.' : 'If the XML file containing template data is located on your local machine, select it here.',
                'attr' => ['accept' => $package ? '.xml.gz' : '.xml'],
                'constraints' => [
                    new NotNull(message: $this->translator->trans('Select a file to import.', [], 'template_exchange')),
                    new File(maxSize: $kind->maxUploadBytes(), mimeTypes: $kind->mimeTypes(), mimeTypesMessage: $package ? $this->translator->trans('Select a gzip-compressed package file.', [], 'template_exchange') : $this->translator->trans('Select an XML template file.', [], 'template_exchange')),
                ],
            ])
            ->add('options', ImportOptionsType::class, ['profiles' => $options['profiles'], 'create_label' => $options['create_label']]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['kind', 'profiles', 'create_label']);
        $resolver->setAllowedTypes('kind', ImportKind::class);
        $resolver->setDefaults(['translation_domain' => 'template_exchange', 'csrf_protection' => true, 'method' => 'POST', 'allow_extra_fields' => false]);
        $resolver->setDefault('csrf_token_id', static fn(Options $options): string => 'platform_' . ($options['kind'] instanceof ImportKind ? $options['kind']->value : 'invalid') . '_import');
    }

    public function getBlockPrefix(): string
    {
        return 'import_upload';
    }
}
