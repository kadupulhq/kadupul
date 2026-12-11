<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * How each graph template item is aggregated: its color template and whether
 * it is skipped or totaled. An item the legacy page forces to Skip has no
 * boxes, and an item without a color has no color template.
 *
 * @extends AbstractType<array<int, array<string, mixed>>>
 */
final class AggregateTemplateItemsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $templates = [];
        /** @var list<array{id: int, name: string}> $colorTemplates */
        $colorTemplates = $options['color_templates'];
        foreach ($colorTemplates as $template) {
            $templates[$template['name']] = (string) $template['id'];
        }
        /** @var list<array{id: int, color: string, forced: bool}> $items the worker's items, parsed by AggregateTemplateEditorState */
        $items = $options['items'];
        foreach ($items as $item) {
            $row = $builder->create((string) $item['id'], FormType::class, ['label' => false, 'allow_extra_fields' => false]);
            if ($item['color'] !== '') {
                // Color templates are installation data, so their names are shown as they are; "None" is the placeholder.
                $row->add('color_template', ChoiceType::class, ['label' => 'Color Template', 'choices' => $templates, 'choice_translation_domain' => false,
                    'placeholder' => 'None', 'required' => false]);
            }
            if (!$item['forced']) {
                $row->add('skip', CheckboxType::class, ['label' => 'Skip', 'required' => false]);
                $row->add('total', CheckboxType::class, ['label' => 'Total', 'required' => false]);
            }
            $builder->add($row);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['translation_domain' => 'aggregate_template', 'items' => [], 'color_templates' => []]);
        $resolver->setAllowedTypes('items', 'array');
        $resolver->setAllowedTypes('color_templates', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'aggregate_template_items';
    }
}
