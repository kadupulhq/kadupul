<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Moves one item of a graph template: the revision of the template's items the editor showed and the
 * item whose Move Up or Move Down button was pressed. The page's own buttons carry the item id, so exactly one of
 * the two is posted.
 *
 * @extends AbstractType<array{revision: string, moveUp: ?string, moveDown: ?string}>
 */
final class GraphTemplateItemMoveType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('revision', HiddenType::class)
            ->add('moveUp', HiddenType::class, ['required' => false])
            ->add('moveDown', HiddenType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'graph_template',
            'csrf_protection' => true,
            'csrf_token_id' => 'graph_template_item_move',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'graph_template_item_move';
    }
}
