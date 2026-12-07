<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\DataQuery\Suggestion;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Adds a suggested value to one list of an association.
 *
 * @extends AbstractType<array{field: string, text: string}>
 */
final class DataQuerySuggestionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('field', TextType::class, ['label' => 'Field Name', 'constraints' => [new NotBlank(), new Length(max: Suggestion::FIELD_LENGTH)],
                'empty_data' => '', 'attr' => ['maxlength' => Suggestion::FIELD_LENGTH, 'size' => 15]])
            ->add('text', TextType::class, ['label' => 'Suggested Value', 'constraints' => [new NotBlank(), new Length(max: Suggestion::TEXT_LENGTH)],
                'empty_data' => '', 'attr' => ['maxlength' => Suggestion::TEXT_LENGTH, 'size' => 60]]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'data_query',
            'csrf_protection' => true,
            'csrf_token_id' => 'data_query_suggestion',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'data_query_suggestion';
    }
}
