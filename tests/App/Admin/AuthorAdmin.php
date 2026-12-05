<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Tests\App\Admin;

use Vivace\AdminBundle\Admin\AbstractAdmin;
use Vivace\AdminBundle\Datagrid\ListMapper;
use Vivace\AdminBundle\Form\FormMapper;
use Vivace\AdminLockBundle\Tests\App\Entity\Author;

/**
 * Embedded in the article's form (AdminType), and with an edit page of its own.
 *
 * @extends AbstractAdmin<Author>
 */
final class AuthorAdmin extends AbstractAdmin
{
    protected function configureFormFields(FormMapper $form): void
    {
        $form->add('name', null, ['required' => false]);
    }

    protected function configureListFields(ListMapper $list): void
    {
        $list->addIdentifier('name');
    }
}
