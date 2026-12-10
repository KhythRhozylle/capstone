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

    #[Route('/{id}/edit', name: 'staff_announcement_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Announcement $announcement, Request $request, AnnouncementAccess $access, AnnouncementPublisher $publisher, #[CurrentUser] User $user): Response
    {
        $this->denyAccessUnlessGranted(AnnouncementVoter::MANAGE, $announcement, 'Only the person who posted this announcement can edit it.');
        $form = $this->createForm(AnnouncementType::class, $announcement, ['allowed_scopes' => $access->allowedScopes($user)]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $publisher->update($announcement, $user);
            $this->addFlash('success', 'Announcement updated.');

            return $this->redirectToRoute($this->listRoute($request), status: Response::HTTP_SEE_OTHER);
        }

        return $this->render('staff/announcements/form.html.twig', ['form' => $form, 'announcement' => $announcement, 'back' => $this->listRoute($request)], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{id}/delete', name: 'staff_announcement_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Announcement $announcement, Request $request, AnnouncementPublisher $publisher, #[CurrentUser] User $user): Response
    {
        $this->denyAccessUnlessGranted(AnnouncementVoter::MANAGE, $announcement, 'Only the person who posted this announcement can delete it.');
        if (!$this->isCsrfTokenValid('announcement-delete-'.$announcement->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid form token.');
        }
        $publisher->delete($announcement, $user);
        $this->addFlash('success', 'Announcement deleted.');

        return $this->redirectToRoute($this->listRoute($request), status: Response::HTTP_SEE_OTHER);
    }

    /** Back to the list the person came from: the archive or the current announcements. */
    private function listRoute(Request $request): string
    {
        return 'archive' === ($request->query->get('from') ?? $request->request->get('from')) ? 'staff_announcements_archive' : 'staff_announcements';
    }
}
