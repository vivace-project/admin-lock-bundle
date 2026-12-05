<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AdminLockBundle\Tests\App\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Vivace\AdminBundle\Controller\CRUDController;
use Vivace\AdminLockBundle\Attribute\RefuseWhileLocked;
use Vivace\AdminLockBundle\Tests\App\Entity\Article;

/**
 * A project's controller of ArticleAdmin: its edit and delete actions are the admin's, "publish" is a custom action that
 * changes the record.
 *
 * @extends CRUDController<Article>
 */
final class ArticleController extends CRUDController
{
    #[RefuseWhileLocked]
    public function publishAction(Request $request): RedirectResponse
    {
        $article = $this->assertObjectExists($request, true);
        \assert($article instanceof Article);
        $this->admin->checkAccess('edit', $article);

        $article->setStatus('published');
        $this->admin->update($article);
        $this->addFlash('vivace_flash_success', 'Published.');

        return new RedirectResponse($this->admin->generateObjectUrl('show', $article));
    }

    /**
     * The same change without the attribute: only the safety net of the extension (preUpdate()) applies.
     */
    public function archiveAction(Request $request): RedirectResponse
    {
        $article = $this->assertObjectExists($request, true);
        \assert($article instanceof Article);

        $article->setStatus('archived');
        $this->admin->update($article);

        return new RedirectResponse($this->admin->generateObjectUrl('show', $article));
    }
}
