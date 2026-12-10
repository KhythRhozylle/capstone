<?php

namespace App\Controller;

use App\Dto\ActivityQuery;
use App\Entity\User;
use App\Service\ActivityLogs;
use App\Service\StaffWorkspace;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** The SAS office Activity logs: one list of everything this person may see, like the VPSAS one. */
class StaffActivityController extends AbstractController
{
    #[Route('/staff/activity', name: 'staff_activity', methods: ['GET'])]
    #[IsGranted('ROLE_STAFF')]
    public function index(#[CurrentUser] User $user, StaffWorkspace $workspace, ActivityLogs $logs, #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] ActivityQuery $query = new ActivityQuery()): Response
    {
        if (!$workspace->supports($user)) {
            throw $this->createAccessDeniedException();
        }
        $result = $logs->combined($user, $query->page);

        return $this->render('staff/activity.html.twig', [
            'activities' => $result['items'],
            'page' => $result['page'],
            'pages' => $result['pages'],
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }
}
