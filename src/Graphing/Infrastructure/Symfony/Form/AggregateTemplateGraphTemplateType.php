<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The first step of a new aggregate template: the graph template it is based
 * on. It is a plain GET form, so choosing writes nothing and needs no script
 * to submit it. The choices are ids, so templates that share a name stay distinct.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class AggregateTemplateGraphTemplateType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $choices = [];
        /** @var list<array{id: int, name: string}> $graphTemplates */
        $graphTemplates = $options['graph_templates'];
        foreach ($graphTemplates as $template) {
            $choices[$template['id']] = $template['name'];
        }
        $builder->add('graph_template_id', ChoiceType::class, ['label' => 'Source Graph Template', 'help' => 'The Graph Template that this Aggregate Template is based upon.',
            'choices' => array_keys($choices), 'choice_label' => static fn(int $id): string => $choices[$id], 'choice_translation_domain' => false,
            'placeholder' => 'Choose a graph template', 'required' => true]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['translation_domain' => 'aggregate_template', 'csrf_protection' => false, 'method' => 'GET', 'allow_extra_fields' => false, 'graph_templates' => []]);
        $resolver->setAllowedTypes('graph_templates', 'array');
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
