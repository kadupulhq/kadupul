<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A confirmed POST for one report or a bulk action. The selection is a
 * comma-separated id list; duplication adds the name format.
 */
/** @extends AbstractType<array{selection: string, name_format?: string}> */
final class ReportActionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('selection', HiddenType::class, ['constraints' => [new Assert\NotBlank(), new Assert\Length(max: 10999), new Assert\Regex('/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*+\z/')]]);
        if ($options['duplicate'] === true) {
            $builder->add('name_format', TextType::class, ['label' => 'Name Format:', 'required' => false, 'empty_data' => '', 'trim' => false, 'attr' => ['maxlength' => 255, 'size' => 30], 'constraints' => [new Assert\Length(max: 255)]]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'reporting',
            'csrf_protection' => true,
            'csrf_token_id' => 'reporting_report_action',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'duplicate' => false,
        ]);
        $resolver->setAllowedTypes('duplicate', 'bool');
    }

    public function getBlockPrefix(): string
    {
        return 'report_action';
    }
}
