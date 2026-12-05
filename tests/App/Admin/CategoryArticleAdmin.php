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
use Vivace\AdminLockBundle\Tests\App\Entity\Article;

/**
 * The articles of a category: a child admin of CategoryAdmin (/category/{id}/article/{childId}/edit). The same
 * articles as ArticleAdmin, through another admin.
 *
 * @extends AbstractAdmin<Article>
 */
final class CategoryArticleAdmin extends AbstractAdmin
{
    /**
     * As a child admin /category/{id}/article/{childId}. The admin registers the routes of every admin on its own as well:
     * there they must not take the routes of ArticleAdmin, which are generated from the same class.
     */
    protected function generateBaseRoutePattern(bool $isChildAdmin = false): string
    {
        return $isChildAdmin ? 'article' : '/tests/app/category-articles';
    }

    protected function generateBaseRouteName(bool $isChildAdmin = false): string
    {
        return $isChildAdmin ? 'article' : 'admin_tests_app_category_articles';
    }

    protected function configureFormFields(FormMapper $form): void
    {
        $form->add('title');
    }

    protected function configureListFields(ListMapper $list): void
    {
        $list->addIdentifier('title');
    }
}
