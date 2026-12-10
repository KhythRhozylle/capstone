<?php

namespace App\Controller;

use App\Dto\OfficeFeedbackData;
use App\Entity\Appointment;
use App\Entity\DocumentRequest;
use App\Entity\Feedback;
use App\Entity\User;
use App\Enum\FeedbackKind;
use App\Form\FeedbackType;
use App\Form\OfficeFeedbackType;
use App\Repository\AppointmentRepository;
use App\Repository\DocumentRequestRepository;
use App\Repository\FeedbackRepository;
use App\Service\FeedbackNotifier;
use App\Service\FeedbackPanel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Client satisfaction feedback from students and university staff outside SAS: about a finished appointment or
 * document request, or about an SAS office's service in general. SAS personnel do not rate their own offices.
 */
#[IsGranted('ROLE_STUDENT')]
class FeedbackController extends AbstractController
{
    private const SHOW_ROUTES = [
        'appointment' => 'portal_appointment_show',
        'document' => 'portal_document_show',
    ];

    public function __construct(
        private readonly AppointmentRepository $appointments,
        private readonly DocumentRequestRepository $documents,
        private readonly FeedbackRepository $feedback,
        private readonly FeedbackNotifier $notifier,
    ) {
    }

    #[Route('/portal/feedback', name: 'portal_feedback', methods: ['GET'])]
    public function index(#[CurrentUser] User $user): Response
    {
        $this->denyForSas($user);

        return $this->render('feedback/index.html.twig', ['sent' => $this->feedback->sentBy($user)]);
    }

    #[Route('/portal/feedback/new', name: 'portal_feedback_new', methods: ['GET', 'POST'])]
    public function create(Request $request, EntityManagerInterface $entityManager, #[CurrentUser] User $user): Response
    {
        $this->denyForSas($user);
        $data = new OfficeFeedbackData();
        $form = $this->createForm(OfficeFeedbackType::class, $data);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // One feedback per office a day keeps the statistics fair.
            if ($this->feedback->hasGeneralSince($user, $data->unit, new \DateTimeImmutable('-1 day'))) {
                $form->get('unit')->addError(new FormError('You already rated this office today. Thank you!'));
            } else {
                $entry = Feedback::general($user, $data->unit)->setAnswers($data->answers)->setComment($data->comment)->setAnonymous($data->anonymous);
                $entityManager->persist($entry);
                $entityManager->flush();
                $this->notifier->received($entry);
                $this->addFlash('success', sprintf('Thank you! Your feedback for %s was sent.', $data->unit->getName()));

                return $this->redirectToRoute('portal_feedback', status: Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('feedback/new.html.twig', ['form' => $form], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/portal/feedback/{kind}/{id}', name: 'portal_feedback_submit', requirements: ['kind' => 'appointment|document', 'id' => '\d+'], methods: ['POST'])]
    public function submit(string $kind, int $id, Request $request, EntityManagerInterface $entityManager, #[CurrentUser] User $user): Response
    {
        $subject = $this->subject($kind, $id, $user);
        if (!$subject) {
            throw $this->createNotFoundException();
        }
        $back = $this->redirectToRoute(self::SHOW_ROUTES[$kind], ['id' => $id]);

        if (!FeedbackPanel::isFinished($subject)) {
            $this->addFlash('danger', 'You can rate this once it is finished.');

            return $back;
        }
        if ($this->feedback->forSubject($subject)) {
            $this->addFlash('info', 'You have already rated this. Thank you!');

            return $back;
        }

        $entry = Feedback::forSubject($user, $subject);
        $form = $this->createForm(FeedbackType::class, $entry);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('danger', (string) ($form->getErrors(true)->current()?->getMessage() ?? 'Please answer every question from 1 to 5.'));

            return $back;
        }

        $entityManager->persist($entry);
        $entityManager->flush();
        $this->notifier->received($entry);
        $this->addFlash('success', 'Thank you for your feedback!');

        return $back;
    }

    private function denyForSas(User $user): void
    {
        if ($user->isSas()) {
            throw $this->createAccessDeniedException('SAS personnel receive feedback; they do not rate SAS offices.');
        }
    }

    private function subject(string $kind, int $id, User $user): Appointment|DocumentRequest|null
    {
        $subject = match (FeedbackKind::tryFrom($kind)) {
            FeedbackKind::Appointment => $this->appointments->find($id),
            FeedbackKind::Document => $this->documents->find($id),
            default => null,
        };

        return $subject && $subject->getStudent()->getId() === $user->getId() ? $subject : null;
    }
}
