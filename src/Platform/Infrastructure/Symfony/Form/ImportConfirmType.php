<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Form;

use Kadupul\Platform\Domain\TemplateExchange\ImportKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * The confirmation step: the staged upload's token and the overrides, which
 * may still be changed. The template and file checkboxes are posted beside
 * the form as selection[] and files[] and are validated by the controller.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ImportConfirmType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('token', HiddenType::class, ['constraints' => [new NotBlank(), new Regex(pattern: '/\A[0-9a-f]{32}\z/D')]])
            ->add('options', ImportOptionsType::class, ['profiles' => $options['profiles'], 'create_label' => $options['create_label']]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['kind', 'profiles', 'create_label']);
        $resolver->setAllowedTypes('kind', ImportKind::class);
        $resolver->setDefaults(['translation_domain' => 'template_exchange', 'csrf_protection' => true, 'method' => 'POST', 'allow_extra_fields' => false]);
        $resolver->setDefault('csrf_token_id', static fn(Options $options): string => 'platform_' . ($options['kind'] instanceof ImportKind ? $options['kind']->value : 'invalid') . '_import_confirm');
    }

    public function getBlockPrefix(): string
    {
        return 'import_confirm';
    }
}
