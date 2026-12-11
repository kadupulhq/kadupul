<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Kadupul\Graphing\Domain\GraphTemplateEditorState;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The editor of a graph template: its name and flags and the graph configuration
 * every graph of the template starts from. What it offers comes from the worker's
 * snapshot; the worker that saves checks it again.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class GraphTemplateEditType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var GraphTemplateEditorState $state the option is required and typed by configureOptions() */
        $state = $options['state'];
        $builder
            ->add('name', TextType::class, ['label' => 'Name', 'help' => 'The name given to this graph template.', 'trim' => false, 'empty_data' => '', 'required' => false,
                'attr' => ['maxlength' => GraphTemplateSelection::NAME_LENGTH, 'size' => 60]])
            ->add('multiple', CheckboxType::class, ['label' => 'Multiple Instances', 'help' => 'Check this checkbox if there can be more than one Graph of this type per Device.', 'required' => false])
            ->add('test_source', CheckboxType::class, ['label' => 'Test Data Sources', 'help' => 'Check this checkbox if you wish to test the Data Sources prior to their creation.  With Test Data Sources enabled, if the Data Source does not return valid data, the Graph will not be created.  This setting is important if you wish to have a more generic Device Template that can include more Graph Templates that can be selectively applied depending on the characteristics of the Device itself.  Note: If you have a long running script as a Data Source, the time to create Graphs will be increased.', 'required' => false])
            ->add('parameters', GraphParametersType::class, ['fields' => $state->fields, 'label' => false, 'inherit' => false,
                'override_label' => 'Allow graphs to override'])
            ->add('graph_template_graph_id', HiddenType::class, ['required' => false])
            ->add('revision', HiddenType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'graph_template',
            'csrf_protection' => true,
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
        $resolver->setRequired(['state', 'csrf_token_id']);
        $resolver->setAllowedTypes('state', GraphTemplateEditorState::class);
    }

    public function getBlockPrefix(): string
    {
        return 'graph_template_edit';
    }
}
