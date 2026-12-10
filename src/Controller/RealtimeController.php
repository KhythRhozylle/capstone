<?php

namespace App\Controller;

use App\Entity\User;
use App\Realtime\RealtimeAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class RealtimeController extends AbstractController
{
    /** A fresh hub token for the signed-in person (pages renew with it; a mobile app would too). */
    #[Route('/api/realtime/token', name: 'realtime_token', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED')]
    public function token(Request $request, #[CurrentUser] User $user, RealtimeAccess $access): JsonResponse
    {
        $response = $this->json($access->clientConfig($request, $user));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
