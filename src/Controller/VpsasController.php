<?php

namespace App\Controller;

use App\Dto\StudentDirectoryQuery;
use App\Repository\UserRepository;
use App\Service\DashboardStats;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/vpsas')]
#[IsGranted('ROLE_VPSAS')]
class VpsasController extends AbstractController
{
    #[Route('', name: 'vpsas_dashboard', methods: ['GET'])]
    public function dashboard(DashboardStats $stats): Response
    {
        return $this->render('vpsas/dashboard.html.twig', [
            'stats' => $stats->compile(),
        ]);
    }

    /** Opened from the "Students" card on the executive dashboard. */
    #[Route('/students', name: 'vpsas_students', methods: ['GET'])]
    public function students(UserRepository $users, #[MapQueryString(validationFailedStatusCode: 422)] StudentDirectoryQuery $query = new StudentDirectoryQuery()): Response
    {
        return $this->render('vpsas/students.html.twig', [
            ...$users->findStudentDirectory($query->q, $query->page),
            'q' => $query->q,
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }
}
