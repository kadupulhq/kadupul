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

        self::optional($builder, 'data_template_id', 'Data Template Filter', 'This filter will limit the Data Sources visible in the Data Source dropdown.', $choices['data_templates']);
        $builder->add('graph_type_id', ChoiceType::class, [
            'label' => 'Graph Item Type',
            'help' => 'How data for this item is represented visually on the graph.',
            'choices' => self::flip($choices['graph_types']),
            'choice_translation_domain' => false,
            'required' => true,
        ]);
        self::optional($builder, 'task_item_id', 'Data Source', 'The data source to use for this graph item.', $choices['data_sources']);
        self::optional($builder, 'color_id', 'Color', 'The color to use for the legend.', $choices['colors']);
        self::optional($builder, 'alpha', 'Opacity/Alpha Channel', 'The opacity/alpha channel of the color.', $choices['alphas']);
        self::optional($builder, 'consolidation_function_id', 'Consolidation Function', 'How data for this item is represented statistically on the graph.', $choices['consolidation_functions']);
        self::optional($builder, 'cdef_id', 'CDEF Function', 'A CDEF (math) function to apply to this item on the graph or legend.', $choices['cdefs']);
        self::optional($builder, 'vdef_id', 'VDEF Function', 'A VDEF (math) function to apply to this item on the graph legend.', $choices['vdefs']);
        $builder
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
            ]);
        self::optional($builder, 'gprint_id', 'GPRINT Type', 'If this graph item is a GPRINT, you can optionally choose another format here. You can define additional types under "GPRINT Presets".', $choices['gprints']);
        self::optional($builder, 'textalign', 'Text Alignment (TEXTALIGN)', 'All subsequent legend line(s) will be aligned as given here.', $choices['textaligns']);
        $builder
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
                'attr' => ['maxlength' => 20, 'size' => 20],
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
     * A list the item may leave unset.
     *
     * @param FormBuilderInterface<array<string, mixed>|null> $builder
     * @param array<int|string, string> $map value => label
     */
    private static function optional(FormBuilderInterface $builder, string $field, string $label, string $help, array $map): void
    {
        $builder->add($field, ChoiceType::class, [
            'label' => $label,
            'help' => $help,
            'choices' => self::flip($map),
            'choice_translation_domain' => false,
            'required' => false,
            'placeholder' => false,
        ]);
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
