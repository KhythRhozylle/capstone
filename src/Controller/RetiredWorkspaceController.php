<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class RetiredWorkspaceController extends AbstractController
{
    // Keep old bookmarks and notification links safe without exposing the retired pages or accepting writes.
    #[Route('/portal/{section}/{path}', name: 'retired_portal_pages', defaults: ['path' => ''], requirements: ['section' => 'services|concerns|care', 'path' => '.*'])]
    #[Route('/staff/{section}/{path}', name: 'retired_staff_pages', defaults: ['path' => ''], requirements: ['section' => 'services|concerns', 'path' => '.*'])]
    #[Route('/care/{path}', name: 'retired_care_pages', defaults: ['path' => ''], requirements: ['path' => '.*'])]
    public function redirectToWorkspace(): Response
    {
        return $this->redirectToRoute('app_home', status: Response::HTTP_SEE_OTHER);
    }
}
