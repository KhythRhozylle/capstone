<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\GlobalSearch;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
class SearchController extends AbstractController
{
    #[Route('/search', name: 'app_search', methods: ['GET'])]
    public function __invoke(Request $request, #[CurrentUser] User $user, GlobalSearch $search): JsonResponse
    {
        $response = $this->json(['groups' => $search->search($user, mb_substr((string) $request->query->get('q', ''), 0, 120))]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
