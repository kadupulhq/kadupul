<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\GraphItemEditorState;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class GraphItemEditType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var GraphItemEditorState $state */
        $state = $options['state'];

        $alphaChoices = [];
        for ($pct = 100; $pct >= 0; $pct -= 5) {
            $hex = strtoupper(str_pad(dechex((int) round(($pct / 100) * 255)), 2, '0', STR_PAD_LEFT));
            $alphaChoices[sprintf('%d%%', $pct)] = $hex;
        }
        $currentAlpha = strtoupper($state->values['alpha'] ?? 'FF');
        if (!in_array($currentAlpha, $alphaChoices, true) && preg_match('/\A[0-9A-F]{2}\z/', $currentAlpha) === 1) {
            $alphaChoices['0x' . $currentAlpha] = $currentAlpha;
        }

        $builder
            ->add('host_id', ChoiceType::class, [
                'label' => 'Device',
                'choices' => self::choices($state->devices),
                'choice_translation_domain' => false,
                'placeholder' => false,
                'required' => false,
            ])
            ->add('data_template_id', ChoiceType::class, [
                'label' => 'Data Template',
                'choices' => self::choices($state->dataTemplates),
                'choice_translation_domain' => false,
                'placeholder' => false,
                'required' => false,
            ])
            ->add('graph_type_id', ChoiceType::class, [
                'label' => 'Graph Item Type',
                'choices' => self::choices($state->graphTypes),
                'choice_translation_domain' => false,
                'placeholder' => false,
            ])
            ->add('task_item_id', ChoiceType::class, [
                'label' => 'Data Source',
                'choices' => self::choices($state->taskItems),
                'choice_translation_domain' => false,
                'placeholder' => false,
                'required' => false,
            ])
            ->add('color_id', ChoiceType::class, [
                'label' => 'Color',
                'choices' => self::choices($state->colors),
                'choice_translation_domain' => false,
                'placeholder' => false,
                'required' => false,
            ])
            ->add('alpha', ChoiceType::class, [
                'label' => 'Opacity/Alpha Channel',
                'choices' => $alphaChoices,
                'choice_translation_domain' => false,
                'placeholder' => false,
                'required' => false,
            ])
            ->add('consolidation_function_id', ChoiceType::class, [
                'label' => 'Consolidation Function',
                'choices' => self::choices($state->consolidationFunctions),
                'choice_translation_domain' => false,
                'placeholder' => false,
                'required' => false,
            ])
            ->add('cdef_id', ChoiceType::class, [
                'label' => 'CDEF Function',
                'choices' => self::choices($state->cdefs),
                'choice_translation_domain' => false,
                'placeholder' => false,
                'required' => false,
            ])
            ->add('vdef_id', ChoiceType::class, [
                'label' => 'VDEF Function',
                'choices' => self::choices($state->vdefs),
                'choice_translation_domain' => false,
                'placeholder' => false,
                'required' => false,
            ])
            ->add('shift', CheckboxType::class, [
                'label' => 'Shift Data',
                'required' => false,
            ])
            ->add('value', TextType::class, [
                'label' => 'Value',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 255],
            ])
            ->add('gprint_id', ChoiceType::class, [
                'label' => 'GPRINT Type',
                'choices' => self::choices($state->gprints),
                'choice_translation_domain' => false,
                'placeholder' => false,
                'required' => false,
            ])
            ->add('textalign', ChoiceType::class, [
                'label' => 'Text Alignment',
                'choices' => [
                    'None' => '',
                    'Left' => 'left',
                    'Right' => 'right',
                    'Justified' => 'justified',
                    'Center' => 'center',
                ],
                'choice_translation_domain' => false,
                'placeholder' => false,
                'required' => false,
                'empty_data' => '',
            ])
            ->add('text_format', TextType::class, [
                'label' => 'Text Format',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 255],
            ])
            ->add('hard_return', CheckboxType::class, [
                'label' => 'Insert Hard Return',
                'required' => false,
            ])
            ->add('line_width', TextType::class, [
                'label' => 'Line Width',
                'required' => false,
                'trim' => false,
                'empty_data' => '1.00',
                'attr' => ['maxlength' => 5],
            ])
            ->add('dashes', TextType::class, [
                'label' => 'Dashes',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 20],
            ])
            ->add('dash_offset', TextType::class, [
                'label' => 'Dash Offset',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 4],
            ])
            ->add('revision', HiddenType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'graph',
            'csrf_protection' => true,
            'csrf_token_id' => 'graph_item_edit',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
        $resolver->setRequired(['state']);
        $resolver->setAllowedTypes('state', GraphItemEditorState::class);
    }

    public function getBlockPrefix(): string
    {
        return 'graph_item_edit';
    }

    /**
     * @param array<int, string> $items
     * @return array<string, int>
     */
    private static function choices(array $items): array
    {
        $counts = array_count_values($items);
        $choices = [];
        foreach ($items as $id => $name) {
            $label = $name === '' ? sprintf('#%d', $id) : $name;
            $key = ($counts[$name] ?? 0) > 1 ? sprintf('%s (#%d)', $label, $id) : $label;
            $choices[$key] = $id;
        }

        return $choices;
    }
}
