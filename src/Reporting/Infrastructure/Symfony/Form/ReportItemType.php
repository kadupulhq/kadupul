<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Symfony\Form;

use Kadupul\Reporting\Domain\ReportChoices;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A report item. Device, graph template and graph are picked by name through
 * the options endpoint; their ids travel in hidden fields, and -1 means Any
 * and 0 None, as before.
 */
/** @extends AbstractType<array<string, mixed>> */
final class ReportItemType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $special = [-1 => 'Any', 0 => 'None'];
        $builder
            ->add('item_type', ChoiceType::class, ['label' => 'Type'] + LabelledChoices::options([], ReportChoices::ITEM_TYPES))
            ->add('tree_id', ChoiceType::class, ['label' => 'Graph Tree'] + LabelledChoices::options($options['trees'], [0 => 'None']))
            ->add('branch_id', ChoiceType::class, ['label' => 'Graph Tree Branch'] + LabelledChoices::options($options['branches'], [0 => 'All']))
            ->add('tree_cascade', CheckboxType::class, ['label' => 'Cascade to Branches', 'required' => false])
            ->add('graph_name_regexp', TextType::class, ['label' => 'Graph Name Regular Expression', 'required' => false, 'empty_data' => '', 'trim' => false, 'attr' => ['maxlength' => 128, 'size' => 80], 'constraints' => [new Assert\Length(max: 128)]])
            ->add('site_id', ChoiceType::class, ['label' => 'Site'] + LabelledChoices::options($options['sites'], $special))
            ->add('host_template_id', ChoiceType::class, ['label' => 'Device Template'] + LabelledChoices::options($options['device_templates'], $special))
            ->add('host_id', HiddenType::class, ['constraints' => [new Assert\NotNull(), new Assert\Range(min: -1, max: 2147483647)]])
            ->add('graph_template_id', HiddenType::class, ['constraints' => [new Assert\NotNull(), new Assert\Range(min: -1, max: 2147483647)]])
            ->add('local_graph_id', HiddenType::class, ['constraints' => [new Assert\NotNull(), new Assert\Range(min: 0, max: 4294967295)]])
            ->add('timespan', ChoiceType::class, ['label' => 'Graph Timespan'] + LabelledChoices::options([], ReportChoices::TIMESPANS))
            ->add('align', ChoiceType::class, ['label' => 'Alignment'] + LabelledChoices::options([], ReportChoices::ALIGNMENTS))
            ->add('item_text', TextType::class, ['label' => 'Fixed Text', 'required' => false, 'empty_data' => '', 'trim' => false, 'attr' => ['maxlength' => 255], 'constraints' => [new Assert\Length(max: 255)]])
            ->add('revision', HiddenType::class, ['required' => false, 'empty_data' => '', 'constraints' => [new Assert\Regex('/\A([0-9a-f]{64})?\z/')]])
            ->add('font_size', ChoiceType::class, ['label' => 'Font Size'] + LabelledChoices::numbers(ReportChoices::FONT_SIZES));
        foreach (['host_id', 'graph_template_id', 'local_graph_id'] as $field) {
            // A hidden id must be a whole number; anything else is a validation error, never a cast.
            $builder->get($field)->addModelTransformer(new CallbackTransformer(
                static fn(mixed $value): string => is_int($value) ? (string) $value : '0',
                static fn(mixed $value): ?int => is_string($value) && preg_match('/\A-?[0-9]{1,10}\z/', $value) === 1 ? (int) $value : null,
            ));
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'reporting',
            'csrf_protection' => true,
            'csrf_token_id' => 'reporting_report_item',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
        $resolver->setRequired(['trees', 'branches', 'sites', 'device_templates']);
        foreach (['trees', 'branches', 'sites', 'device_templates'] as $option) {
            $resolver->setAllowedTypes($option, 'array');
        }
    }

    public function getBlockPrefix(): string
    {
        return 'report_item';
    }
}
