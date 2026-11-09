<?php

namespace App\Controller;

use App\Entity\Announcement;
use App\Entity\User;
use App\Form\AnnouncementType;
use App\Repository\AnnouncementRepository;
use App\Security\AnnouncementVoter;
use App\Service\AnnouncementAccess;
use App\Service\AnnouncementPublisher;
use App\Service\StaffWorkspace;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/staff/announcements')]
#[IsGranted(AnnouncementVoter::ACCESS)]
class AnnouncementController extends AbstractController
{
    #[Route('', name: 'staff_announcements', methods: ['GET'])]
    public function index(AnnouncementRepository $announcements, StaffWorkspace $workspace, AnnouncementAccess $access, ClockInterface $clock, #[CurrentUser] User $user): Response
    {
        $office = $access->isOffice($user);

        return $this->render('staff/announcements/index.html.twig', [
            'announcements' => $workspace->supports($user)
                ? $announcements->forArchiveView($clock->now()->modify('-7 days'), false, $office)
                : $announcements->visibleFor($office ? null : $user->getCampus(), 50, $office),
            'archived' => false,
        ]);
    }

    #[Route('/archive', name: 'staff_announcements_archive', methods: ['GET'])]
    public function archive(AnnouncementRepository $announcements, StaffWorkspace $workspace, AnnouncementAccess $access, ClockInterface $clock, #[CurrentUser] User $user): Response
    {
        if (!$workspace->supports($user) && !$access->isPublication($user)) {
            throw $this->createAccessDeniedException();
        }

        return $this->render('staff/announcements/index.html.twig', [
            'announcements' => $announcements->forArchiveView($clock->now()->modify('-7 days'), true, $access->isOffice($user)),
            'archived' => true,
        ]);
    }

    #[Route('/new', name: 'staff_announcement_new', methods: ['GET', 'POST'])]
    #[IsGranted(AnnouncementVoter::PUBLISH)]
    public function form(Request $request, AnnouncementAccess $access, AnnouncementPublisher $publisher, #[CurrentUser] User $user): Response
    {
        $announcement = new Announcement();
        $announcement->setPublishedBy($user);
        $form = $this->createForm(AnnouncementType::class, $announcement, ['allowed_scopes' => $access->allowedScopes($user)]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $publisher->publish($announcement, $user);
            $this->addFlash('success', 'Announcement published.');

            return $this->redirectToRoute('staff_announcements');
        }

        return $this->render('staff/announcements/form.html.twig', ['form' => $form]);
    }
}
