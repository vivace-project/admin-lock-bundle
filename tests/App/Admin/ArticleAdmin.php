<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Tests\App\Admin;

use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Vivace\AdminBundle\Admin\AbstractAdmin;
use Vivace\AdminBundle\Datagrid\ListMapper;
use Vivace\AdminBundle\Form\FormMapper;
use Vivace\AdminBundle\Form\Type\AdminType;
use Vivace\AdminBundle\Form\Type\ModelListType;
use Vivace\AdminBundle\Route\RouteCollectionInterface;
use Vivace\AdminBundle\Show\ShowMapper;
use Vivace\AdminLockBundle\Tests\App\Entity\Article;

/**
 * Edit page (with a select box, the category in the admin's association widget, which edits it in a modal, and the author
 * as an embedded admin form), show page, inline editing of the title in the list, the batch action "delete", and the
 * custom actions of ArticleController.
 *
 * @extends AbstractAdmin<Article>
 */
final class ArticleAdmin extends AbstractAdmin
{
    protected function configureFormFields(FormMapper $form): void
    {
        $form
            ->add('title')
            // a plain select box (without Select2), for the browser tests
            ->add('status', ChoiceType::class, [
                'choices' => ['Draft' => 'draft', 'Published' => 'published'],
                'attr'    => ['data-vivace-select2' => 'false'],
            ])
            ->add('category', ModelListType::class, ['required' => false])
            ->add('author', AdminType::class, ['delete' => false, 'required' => false]);
    }

    protected function configureRoutes(RouteCollectionInterface $collection): void
    {
        $collection->add('publish', $this->getRouterIdParameter() . '/publish', methods: ['POST']);
        $collection->add('archive', $this->getRouterIdParameter() . '/archive', methods: ['POST']);
    }

    protected function configureListFields(ListMapper $list): void
    {
        $list
            ->addIdentifier('id')
            ->add('title', null, ['editable' => true]);
    }

    protected function configureShowFields(ShowMapper $show): void
    {
        $show
            ->add('title')
            ->add('status');
    }
}
