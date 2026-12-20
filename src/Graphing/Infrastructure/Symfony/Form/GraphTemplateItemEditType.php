<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\GraphTemplateItemEditorState;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Form for creating or editing a Graph Template item.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class GraphTemplateItemEditType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var GraphTemplateItemEditorState $state */
        $state = $options['state'];
        $choices = $state->choices;

        $builder
            ->add('data_template_id', ChoiceType::class, [
                'label' => 'Data Template Filter',
                'help' => 'This filter will limit the Data Sources visible in the Data Source dropdown.',
                'choices' => self::flip($choices['data_templates']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ])
            ->add('graph_type_id', ChoiceType::class, [
                'label' => 'Graph Item Type',
                'help' => 'How data for this item is represented visually on the graph.',
                'choices' => self::flip($choices['graph_types']),
                'choice_translation_domain' => false,
                'required' => true,
            ])
            ->add('task_item_id', ChoiceType::class, [
                'label' => 'Data Source',
                'help' => 'The data source to use for this graph item.',
                'choices' => self::flip($choices['data_sources']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ])
            ->add('color_id', ChoiceType::class, [
                'label' => 'Color',
                'help' => 'The color to use for the legend.',
                'choices' => self::flip($choices['colors']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ])
            ->add('alpha', ChoiceType::class, [
                'label' => 'Opacity/Alpha Channel',
                'help' => 'The opacity/alpha channel of the color.',
                'choices' => self::flip($choices['alphas']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ])
            ->add('consolidation_function_id', ChoiceType::class, [
                'label' => 'Consolidation Function',
                'help' => 'How data for this item is represented statistically on the graph.',
                'choices' => self::flip($choices['consolidation_functions']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ])
            ->add('cdef_id', ChoiceType::class, [
                'label' => 'CDEF Function',
                'help' => 'A CDEF (math) function to apply to this item on the graph or legend.',
                'choices' => self::flip($choices['cdefs']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ])
            ->add('vdef_id', ChoiceType::class, [
                'label' => 'VDEF Function',
                'help' => 'A VDEF (math) function to apply to this item on the graph legend.',
                'choices' => self::flip($choices['vdefs']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ])
            ->add('shift', CheckboxType::class, [
                'label' => 'Shift Data',
                'help' => "Offset your data on the time axis (x-axis) by the amount specified in the 'value' field.",
                'required' => false,
            ])
            ->add('value', TextType::class, [
                'label' => 'Value',
                'help' => '[HRULE|VRULE]: The value of the graph item. [TICK]: The fraction for the tick line. [SHIFT]: The time offset in seconds.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 255, 'size' => 60],
            ])
            ->add('gprint_id', ChoiceType::class, [
                'label' => 'GPRINT Type',
                'help' => 'If this graph item is a GPRINT, you can optionally choose another format here. You can define additional types under "GPRINT Presets".',
                'choices' => self::flip($choices['gprints']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ])
            ->add('textalign', ChoiceType::class, [
                'label' => 'Text Alignment (TEXTALIGN)',
                'help' => 'All subsequent legend line(s) will be aligned as given here.',
                'choices' => self::flip($choices['textaligns']),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ])
            ->add('text_format', TextType::class, [
                'label' => 'Text Format',
                'help' => 'Text that will be displayed on the legend for this graph item.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 255, 'size' => 60],
            ])
            ->add('hard_return', CheckboxType::class, [
                'label' => 'Insert Hard Return',
                'help' => 'Forces the legend to the next line after this item.',
                'required' => false,
            ])
            ->add('line_width', TextType::class, [
                'label' => 'Line Width',
                'help' => 'LINE1, LINE2 and LINE3 use fixed widths. For LINE:STACK, enter a positive width in pixels; integers or decimal values are supported.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 5, 'size' => 5],
            ])
            ->add('dashes', TextType::class, [
                'label' => 'Dashes (dashes[=on_s[,off_s[,on_s,off_s]...]])',
                'help' => 'The dashes modifier enables dashed line style.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 40, 'size' => 30],
            ])
            ->add('dash_offset', TextType::class, [
                'label' => 'Dash Offset (dash-offset=offset)',
                'help' => 'The dash-offset parameter specifies an offset into the pattern at which the stroke begins.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => 4, 'size' => 4],
            ])
            ->add('revision', HiddenType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'graph_template',
            'csrf_protection' => true,
            'csrf_token_id' => 'graph_template_item_edit',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
        $resolver->setRequired(['state']);
        $resolver->setAllowedTypes('state', GraphTemplateItemEditorState::class);
    }

    public function getBlockPrefix(): string
    {
        return 'graph_template_item_edit';
    }

    /**
     * Preserves duplicate display labels by keeping unique keys while Symfony ChoiceType expects label => value.
     * When two records share a display name, suffixes the later label with its ID so ChoiceType never drops an option!
     *
     * @param array<int|string, string> $map value => label
     * @return array<string, string> label => value
     */
    private static function flip(array $map): array
    {
        $counts = array_count_values($map);
        $choices = [];
        foreach ($map as $value => $label) {
            $key = ($counts[$label] ?? 0) > 1 ? sprintf('%s (#%s)', $label, $value) : $label;
            $choices[$key] = (string) $value;
        }

        return $choices;
    }
}
