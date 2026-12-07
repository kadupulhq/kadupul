<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\DataQuery\DataQueryGraphChange;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * An association's name and graph template and, once it exists, one mapping
 * row per template data source: whether it is mapped and the XML output
 * column that feeds it. Rows are named s<data template>_<data source>.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DataQueryGraphType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $templates = self::labels($options['graph_templates']);
        $fields = self::labels($options['fields']);
        $builder
            ->add('graph_template_id', ChoiceType::class, [
                'label' => 'Graph Template',
                'help' => 'Choose the Graph Template to use for this Data Query Graph Template item.',
                // Choices are IDs, so templates that share a name stay distinct.
                'choices' => array_keys($templates),
                'choice_label' => static fn(int|string $id): string => $templates[$id] ?? '',
                'choice_translation_domain' => false,
                'placeholder' => 'Choose a Graph Template',
                'constraints' => [new NotBlank(message: 'Choose a Graph Template.')],
            ])
            ->add('name', TextType::class, [
                'label' => 'Name',
                'help' => 'A name for this associated graph.',
                'empty_data' => '',
                'constraints' => [new NotBlank(), new Length(max: DataQueryGraphChange::NAME_LENGTH)],
                'attr' => ['maxlength' => DataQueryGraphChange::NAME_LENGTH, 'size' => 60],
            ])
            ->add('revision', HiddenType::class);
        $mappings = $builder->create('mappings', null, ['compound' => true, 'label' => false]);
        foreach (self::labels($options['sources']) as $key => $label) {
            $row = $builder->create((string) $key, null, ['compound' => true, 'label' => $label, 'translation_domain' => false]);
            $row->add('field', ChoiceType::class, [
                'label' => 'XML output column',
                'translation_domain' => 'data_query',
                'choices' => array_map('strval', array_keys($fields)),
                'choice_label' => static fn(string $name): string => $fields[$name] ?? '',
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => 'None',
            ]);
            $row->add('enabled', CheckboxType::class, [
                'label' => 'Map this data source',
                'translation_domain' => 'data_query',
                'required' => false,
                'help' => 'If this Graph Template requires the Data Template Data Source to the left, select the correct XML output column and then to enable the mapping either check or toggle here.',
            ]);
            $mappings->add($row);
        }
        $builder->add($mappings);
    }

    /** @return array<int|string, string> */
    private static function labels(mixed $values): array
    {
        $labels = [];
        foreach (is_array($values) ? $values : [] as $key => $label) {
            if (is_string($label)) {
                $labels[$key] = $label;
            }
        }
        return $labels;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'data_query',
            'csrf_protection' => true,
            'csrf_token_id' => 'data_query_graph',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'graph_templates' => [],
            'sources' => [],
            'fields' => [],
        ]);
        $resolver->setAllowedTypes('graph_templates', 'array');
        $resolver->setAllowedTypes('sources', 'array');
        $resolver->setAllowedTypes('fields', 'array');
    }

    public function getBlockPrefix(): string
    {
        return 'data_query_graph';
    }
}
