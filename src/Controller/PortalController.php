<?php

namespace App\Controller;

use App\Entity\Appointment;
use App\Entity\DocumentRequest;
use App\Entity\User;
use App\Enum\AppointmentStatus;
use App\Form\AppointmentRescheduleType;
use App\Form\AppointmentType;
use App\Form\DocumentRequestType;
use App\Repository\AnnouncementRepository;
use App\Repository\AppointmentRepository;
use App\Repository\DocumentRequestRepository;
use App\Repository\NotificationRepository;
use App\Repository\SasUnitRepository;
use App\Service\AppNotifier;
use App\Service\AppointmentAvailability;
use App\Service\CalendarIcs;
use App\Service\ReferenceCodeGenerator;
use App\Service\StudentServiceCatalog;
use App\Service\TrackingService;
use App\Service\WorkspaceActivity;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/portal')]
#[IsGranted('ROLE_STUDENT')]
class PortalController extends AbstractController
{
    #[Route('', name: 'portal_dashboard', methods: ['GET'])]
    public function dashboard(
        #[CurrentUser] User $user,
        AnnouncementRepository $announcements,
        AppointmentRepository $appointments,
        DocumentRequestRepository $documents,
        NotificationRepository $notifications,
        WorkspaceActivity $activity,
    ): Response {
        $appointmentRows = $appointments->findForStudent($user);
        $documentRows = $documents->findForStudent($user);

        return $this->render('portal/dashboard.html.twig', [
            'announcements' => $announcements->visibleFor($user->getCampus(), 5),
            'appointments' => \array_slice($appointmentRows, 0, 5),
            'documents' => \array_slice($documentRows, 0, 5),
            'activity' => $activity->summarize($appointmentRows, $documentRows),
            'unreadCount' => $notifications->unreadCount($user),
        ]);
    }

    #[Route('/announcements', name: 'portal_announcements', methods: ['GET'])]
    public function announcementList(
        AnnouncementRepository $announcements,
        #[CurrentUser] User $user,
    ): Response {
        return $this->render('portal/announcements.html.twig', [
            'announcements' => $announcements->visibleFor($user->getCampus(), 50),
        ]);
    }

    #[Route('/appointments', name: 'portal_appointments', methods: ['GET'])]
    public function appointments(
        AppointmentRepository $appointments,
        #[CurrentUser] User $user,
    ): Response {
        return $this->render('portal/appointments/index.html.twig', [
            'appointments' => $appointments->findForStudent($user),
        ]);
    }

    /** Step one of booking: pick the official to meet, laid out like the organizational chart. */
    #[Route('/appointments/officials', name: 'portal_appointment_officials', methods: ['GET'])]
    public function officials(StudentServiceCatalog $catalog, SasUnitRepository $units): Response
    {
        $bookable = [];
        foreach ($units->findBy(['handlesAppointments' => true]) as $unit) {
            $bookable[$unit->getCode()] = true;
        }

        return $this->render('portal/appointments/officials.html.twig', [
            'officials' => $catalog->officials(),
            'bookable' => $bookable,
        ]);
    }

    /** Step two: with ?unit=CODE the student books that official; without it the plain form is shown. */
    #[Route('/appointments/new', name: 'portal_appointment_new', methods: ['GET', 'POST'])]
    public function newAppointment(
        Request $request,
        EntityManagerInterface $entityManager,
        ReferenceCodeGenerator $codes,
        TrackingService $tracking,
        AppNotifier $notifier,
        SasUnitRepository $units,
        StudentServiceCatalog $catalog,
        #[CurrentUser] User $user,
    ): Response {
        $campus = $user->getCampus();
        if (!$campus) {
            $this->addFlash('danger', 'Your account has no campus assigned. Contact SAS staff.');

            return $this->redirectToRoute('portal_dashboard');
        }

        $appointment = new Appointment();
        $appointment->setStudent($user);
        $appointment->setCampus($campus);

        $lockedUnit = null;
        $unitCode = (string) $request->query->get('unit', '');
        if ('' !== $unitCode) {
            $lockedUnit = $units->findOneBy(['code' => $unitCode]);
            if (!$lockedUnit || !$lockedUnit->handlesAppointments()) {
                $this->addFlash('danger', 'That office is not open for appointments. Please choose another official.');

                return $this->redirectToRoute('portal_appointment_officials');
            }
            $appointment->setUnit($lockedUnit);
        }

        $form = $this->createForm(AppointmentType::class, $appointment, ['detailed' => null !== $lockedUnit, 'locked_unit' => $lockedUnit]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($appointment);
            $entityManager->flush();
            $appointment->setReferenceCode($codes->generate('APT', $appointment));
            $tracking->record($appointment, null, $appointment->getStatus()->label(), $user, 'Appointment submitted.');
            $entityManager->flush();

            $notifier->notify($user, 'Appointment submitted', 'Reference '.$appointment->getReferenceCode().' is pending staff approval.', $this->generateUrl('portal_appointment_show', ['id' => $appointment->getId()]));
            $this->addFlash('success', 'Appointment request submitted. Reference: '.$appointment->getReferenceCode());

            return $this->redirectToRoute('portal_appointment_show', ['id' => $appointment->getId()]);
        }

        if ($lockedUnit) {
            return $this->render('portal/appointments/book.html.twig', [
                'form' => $form,
                'unit' => $lockedUnit,
                'official' => $catalog->officialForUnit($lockedUnit->getCode()),
                'slotsUrl' => $this->generateUrl('appointment_slots'),
                'slotMinutes' => AppointmentAvailability::SLOT_MINUTES,
            ]);
        }

        return $this->render('portal/appointments/form.html.twig', [
            'form' => $form,
            'title' => 'Book an appointment',
        ]);
    }

    #[Route('/appointments/{id}', name: 'portal_appointment_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function showAppointment(
        int $id,
        AppointmentRepository $appointments,
        TrackingService $tracking,
        #[CurrentUser] User $user,
    ): Response {
        $appointment = $this->loadStudentAppointment($appointments, $id, $user);

        return $this->render('portal/appointments/show.html.twig', [
            'appointment' => $appointment,
            'history' => $tracking->history($appointment),
            'rescheduleForm' => $appointment->canStudentChange()
                ? $this->createForm(AppointmentRescheduleType::class, $appointment, ['action' => $this->generateUrl('portal_appointment_reschedule', ['id' => $id])])->createView()
                : null,
        ]);
    }

    #[Route('/appointments/{id}/edit', name: 'portal_appointment_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function editAppointment(
        int $id,
        Request $request,
        AppointmentRepository $appointments,
        EntityManagerInterface $entityManager,
        TrackingService $tracking,
        #[CurrentUser] User $user,
    ): Response {
        $appointment = $this->loadStudentAppointment($appointments, $id, $user);
        if (!$appointment->canStudentChange()) {
            throw $this->createAccessDeniedException('This appointment can no longer be updated.');
        }

        $from = $appointment->getStatus()->label();
        $form = $this->createForm(AppointmentType::class, $appointment);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $appointment->setStatus(AppointmentStatus::Pending);
            $appointment->setMeetingUrl(null);
            $tracking->record($appointment, $from, AppointmentStatus::Pending->label(), $user, 'Student updated the appointment. Awaiting staff approval.');
            $entityManager->flush();
            $this->addFlash('success', 'Appointment updated and submitted for staff approval.');

            return $this->redirectToRoute('portal_appointment_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->render('portal/appointments/form.html.twig', [
            'form' => $form,
            'title' => 'Edit appointment',
            'submit_label' => 'Save changes',
            'appointment' => $appointment,
        ]);
    }

    #[Route('/appointments/{id}/calendar.ics', name: 'portal_appointment_ics', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function appointmentCalendar(
        int $id,
        AppointmentRepository $appointments,
        CalendarIcs $calendar,
        #[CurrentUser] User $user,
    ): Response {
        return $calendar->appointmentResponse($this->loadStudentAppointment($appointments, $id, $user));
    }

    #[Route('/appointments/{id}/reschedule', name: 'portal_appointment_reschedule', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rescheduleAppointment(
        int $id,
        Request $request,
        AppointmentRepository $appointments,
        EntityManagerInterface $entityManager,
        TrackingService $tracking,
        #[CurrentUser] User $user,
    ): Response {
        $appointment = $this->loadStudentAppointment($appointments, $id, $user);
        $back = $this->redirectToRoute('portal_appointment_show', ['id' => $id]);
        if (!$appointment->canStudentChange()) {
            $this->addFlash('danger', 'This appointment can no longer be rescheduled.');

            return $back;
        }

        $from = $appointment->getStatus()->label();
        $previous = $appointment->getScheduledAt();
        $form = $this->createForm(AppointmentRescheduleType::class, $appointment);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('danger', (string) ($form->getErrors(true)->current()?->getMessage() ?? 'Please choose a new date and time.'));

            return $back;
        }

        $appointment->setStatus(AppointmentStatus::Pending);
        $appointment->setMeetingUrl(null);
        $zone = new \DateTimeZone(AppointmentAvailability::TIMEZONE);
        $note = \sprintf('Student requested a new schedule: from %s to %s.', $previous->setTimezone($zone)->format('M j, Y g:i A'), $appointment->getScheduledAt()->setTimezone($zone)->format('M j, Y g:i A'));
        if ($reason = trim((string) $form->get('note')->getData())) {
            $note .= ' Reason: '.$reason;
        }
        $tracking->record($appointment, $from, AppointmentStatus::Pending->label(), $user, $note);
        $entityManager->flush();
        $this->addFlash('success', 'Reschedule request submitted for staff approval.');

        return $this->redirectToRoute('portal_appointment_show', ['id' => $id]);
    }

    #[Route('/appointments/{id}/cancel', name: 'portal_appointment_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cancelAppointment(
        int $id,
        Request $request,
        AppointmentRepository $appointments,
        EntityManagerInterface $entityManager,
        TrackingService $tracking,
        #[CurrentUser] User $user,
    ): Response {
        $appointment = $this->loadStudentAppointment($appointments, $id, $user);
        if (!$this->isCsrfTokenValid('appointment-cancel-'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$appointment->canStudentChange()) {
            $this->addFlash('danger', 'This appointment can no longer be cancelled.');

            return $this->redirectToRoute('portal_appointment_show', ['id' => $id]);
        }

        $from = $appointment->getStatus()->label();
        $appointment->setStatus(AppointmentStatus::Cancelled);
        $tracking->record($appointment, $from, AppointmentStatus::Cancelled->label(), $user, 'Cancelled by student.');
        $entityManager->flush();
        $this->addFlash('success', 'Appointment cancelled.');

        return $this->redirectToRoute('portal_appointment_show', ['id' => $id]);
    }

    #[Route('/documents', name: 'portal_documents', methods: ['GET'])]
    public function documents(
        DocumentRequestRepository $documents,
        #[CurrentUser] User $user,
    ): Response {
        return $this->render('portal/documents/index.html.twig', [
            'documents' => $documents->findForStudent($user),
        ]);
    }

    #[Route('/documents/new', name: 'portal_document_new', methods: ['GET', 'POST'])]
    public function newDocument(
        Request $request,
        EntityManagerInterface $entityManager,
        ReferenceCodeGenerator $codes,
        TrackingService $tracking,
        AppNotifier $notifier,
        #[CurrentUser] User $user,
    ): Response {
        $campus = $user->getCampus();
        if (!$campus) {
            return $this->redirectToRoute('portal_dashboard');
        }

        $document = new DocumentRequest();
        $document->setStudent($user);
        $document->setCampus($campus);
        $form = $this->createForm(DocumentRequestType::class, $document);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($document);
            $entityManager->flush();
            $document->setReferenceCode($codes->generate('DOC', $document));
            $tracking->record($document, null, $document->getStatus()->label(), $user);
            $entityManager->flush();
            $notifier->notify($user, 'Document request submitted', 'Reference '.$document->getReferenceCode(), $this->generateUrl('portal_document_show', ['id' => $document->getId()]));
            $this->addFlash('success', 'Document request submitted.');

            return $this->redirectToRoute('portal_document_show', ['id' => $document->getId()]);
        }

        return $this->render('portal/documents/form.html.twig', ['form' => $form]);
    }

    #[Route('/documents/{id}', name: 'portal_document_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function showDocument(
        int $id,
        DocumentRequestRepository $documents,
        TrackingService $tracking,
        #[CurrentUser] User $user,
    ): Response {
        $document = $documents->find($id);
        if (!$document || $document->getStudent()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }

        return $this->render('portal/documents/show.html.twig', [
            'document' => $document,
            'history' => $tracking->history($document),
        ]);
    }

    private function loadStudentAppointment(AppointmentRepository $appointments, int $id, User $user): Appointment
    {
        $appointment = $appointments->find($id);
        if (!$appointment || $appointment->getStudent()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }

        return $appointment;
    }
}
