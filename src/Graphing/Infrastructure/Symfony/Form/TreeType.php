<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\Tree\GraphTree;
use Kadupul\Graphing\Domain\Tree\TreeSorting;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** The legacy tree form: a new tree has no Publish box, because it is saved unpublished. */
/** @extends AbstractType<array<string, mixed>> */
final class TreeType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Name',
                'help' => 'A useful name for this graph tree.',
                'required' => false,
                'trim' => false,
                'empty_data' => '',
                'attr' => ['maxlength' => GraphTree::NAME_LENGTH, 'size' => 80],
            ])
            ->add('sort_type', ChoiceType::class, [
                'label' => 'Sorting Type',
                'help' => 'Choose how items in this tree will be sorted.',
                'choices' => array_combine(
                    array_map(static fn(TreeSorting $sorting): string => $sorting->label(), TreeSorting::forTree()),
                    array_map(static fn(TreeSorting $sorting): int => $sorting->value, TreeSorting::forTree()),
                ),
            ]);
        if ($options['existing'] === true) {
            $builder->add('enabled', CheckboxType::class, [
                'label' => 'Publish',
                'help' => 'Should this Tree be published for users to access?',
                'required' => false,
            ]);
        }
        $builder->add('revision', HiddenType::class, ['required' => false]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'tree',
            'csrf_protection' => true,
            'csrf_token_id' => 'graph_tree_edit',
            'method' => 'POST',
            'allow_extra_fields' => false,
            'existing' => false,
        ]);
        $resolver->setAllowedTypes('existing', 'bool');
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'graph_tree';
    }
}
