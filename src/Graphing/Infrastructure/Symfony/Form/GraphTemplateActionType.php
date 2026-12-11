<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\GraphTemplateResize;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Confirms a bulk action on selected graph templates: the selection and the revisions the
 * confirmation page showed. Only Duplicate names anything and only Change Settings sets a
 * size, so only their forms carry those fields.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class GraphTemplateActionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('selection', HiddenType::class)->add('revisions', HiddenType::class);
        if ($options['operation'] === 'duplicate') {
            $builder->add('title_format', TextType::class, [
                'label' => 'Title Format',
                'help' => 'Every <template_title> is replaced by the name of the Graph Template being copied.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => GraphTemplateSelection::TITLE_FORMAT_LENGTH, 'size' => 30],
            ]);
        }
        if ($options['operation'] === 'resize') {
            // Text, so that a value that is not a whole number is refused on its field instead of being coerced.
            foreach (['graph_height' => 'Graph Height', 'graph_width' => 'Graph Width'] as $name => $label) {
                $builder->add($name, TextType::class, ['label' => $label, 'required' => true, 'trim' => true, 'empty_data' => '', 'attr' => ['inputmode' => 'numeric', 'size' => 5, 'maxlength' => 7]]);
            }
            $builder->add('image_format_id', ChoiceType::class, [
                'label' => 'Image Format',
                'choices' => array_flip(GraphTemplateResize::IMAGE_FORMATS),
                'choice_translation_domain' => false,
                'placeholder' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'graph_template',
            'csrf_protection' => true,
            'csrf_token_id' => 'graph_template_action',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'operation' => 'delete',
        ]);
        $resolver->setAllowedValues('operation', ['delete', 'duplicate', 'resize', 'sync', 'quick-sync']);
    }

    public function getBlockPrefix(): string
    {
        return 'graph_template_action';
    }
}
