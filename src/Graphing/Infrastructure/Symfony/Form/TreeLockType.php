<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Takes or releases a tree's editing lock; it carries only the CSRF token. */
/** @extends AbstractType<array<string, mixed>> */
final class TreeLockType extends AbstractType
{
    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'tree',
            'csrf_protection' => true,
            'csrf_token_id' => 'graph_tree_lock',
            'method' => 'POST',
            'allow_extra_fields' => false,
        ]);
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'graph_tree_lock';
    }
}
