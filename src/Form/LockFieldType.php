<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The hidden field of the edit form with the id of the page's lock (LockAdminExtension::configureFormFields()). Its
 * view is built after the admin's controller handled the submitted form and before it renders the page: the option
 * "on_view" runs then, with the field.
 */
final class LockFieldType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('on_view', null);
        $resolver->setAllowedTypes('on_view', ['null', 'callable']);
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        if (\is_callable($options['on_view'])) {
            $options['on_view']($form);
        }
    }

    public function getParent(): string
    {
        return HiddenType::class;
    }
}
