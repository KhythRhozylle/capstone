<?php

namespace App\Controller;

use App\Entity\User;
use App\Enum\AppointmentStatus;
use App\Enum\MarketplaceProductStatus;
use App\Enum\RequestStatus;
use App\Form\AppointmentMeetingType;
use App\Form\AppointmentRescheduleType;
use App\Repository\AppointmentRepository;
use App\Repository\DocumentRequestRepository;
use App\Repository\MarketplaceProductRepository;
use App\Repository\OfficeUnavailableRepository;
use App\Repository\SasUnitRepository;
use App\Service\AppNotifier;
use App\Service\AppointmentAvailability;
use App\Service\CalendarIcs;
use App\Service\StaffScope;
use App\Service\OfficeProfileContext;
use App\Service\StaffWorkspace;
use App\Service\TrackingService;
use App\Service\WorkspaceActivity;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/staff')]
#[IsGranted('ROLE_STAFF')]
class StaffController extends AbstractController
{
    public function __construct(private readonly StaffWorkspace $workspace)
    {
    }

    #[Route('', name: 'staff_dashboard', methods: ['GET'])]
    public function dashboard(
        #[CurrentUser] User $user,
        AppointmentRepository $appointments,
        DocumentRequestRepository $documents,
        WorkspaceActivity $activity,
        MarketplaceProductRepository $products,
    ): Response {
        $scope = StaffScope::for($user);
        $appointmentRows = $appointments->findForStaff($scope->unit, $scope->campus, $scope->directorateCode);
        $documentRows = $documents->findForStaff($scope->unit, $scope->campus, $scope->directorateCode);

        return $this->render('staff/dashboard.html.twig', [
            'appointments' => \array_slice($appointmentRows, 0, 8),
            'documents' => \array_slice($documentRows, 0, 8),
            'activity' => $activity->summarize($appointmentRows, $documentRows),
            'scope' => $scope,
            // Product Approval section, only for the Head of Student Enterprise Development.
            'marketplaceReview' => $this->isGranted('MARKETPLACE_REVIEWER') ? [
                'counts' => $products->countByStatus(),
                'pending' => \array_slice($products->findForReview(MarketplaceProductStatus::Pending)['products'], 0, 5),
            ] : null,
        ]);
    }

    #[Route('/appointments', name: 'staff_appointments', methods: ['GET'])]
    public function appointments(AppointmentRepository $appointments, #[CurrentUser] User $user, SasUnitRepository $units, OfficeProfileContext $profiles): Response
    {
        $scope = StaffScope::for($user);
        $unit = $profiles->supports($user)
            ? ($units->findOneBy(['code' => 'VPSAS']) ?? throw $this->createNotFoundException('The VPSAS office is not configured.'))
            : $scope->unit;

        return $this->render('staff/appointments/index.html.twig', [
            'appointments' => $appointments->findForStaff($unit, $scope->campus, $scope->directorateCode),
        ]);
    }

    #[Route('/appointments/calendar', name: 'staff_appointment_calendar', methods: ['GET'])]
    public function appointmentCalendar(AppointmentRepository $appointments, #[CurrentUser] User $user, OfficeUnavailableRepository $unavailable, SasUnitRepository $units, OfficeProfileContext $profiles): Response
    {
        $scope = StaffScope::for($user);
        $unit = $profiles->supports($user)
            ? ($units->findOneBy(['code' => 'VPSAS']) ?? throw $this->createNotFoundException('The VPSAS office is not configured.'))
            : $scope->unit;
        $office = $this->workspace->supports($user) ? $this->workspace->personalUnit($user) : null;
        $start = new \DateTimeImmutable('monday this week 00:00');
        $end = $start->modify('+7 days');
        $rows = $appointments->scheduledBetween($unit, $scope->campus, $start, $end, $scope->directorateCode);
        $days = [];
        for ($i = 0; $i < 7; ++$i) {
            $day = $start->modify('+'.$i.' days');
            $days[$day->format('Y-m-d')] = [
                'label' => $day->format('D, M j'),
                'items' => [],
            ];
        }
        foreach ($rows as $appointment) {
            $key = $appointment->getScheduledAt()->format('Y-m-d');
            if (isset($days[$key])) {
                $days[$key]['items'][] = $appointment;
            }
        }

        return $this->render('staff/appointments/calendar.html.twig', [
            'unavailablePeriods' => $office ? $unavailable->periods($office) : [],
            'canEditAvailability' => null !== $office,
            'unavailableDates' => $this->workspace->supports($user) && ($office = $this->workspace->personalUnit($user)) ? $unavailable->dates($office) : [],
            'days' => $days,
            'start' => $start,
            'end' => $end,
            'appointments' => array_values(array_filter(
                $appointments->findForStaff($unit, $scope->campus, $scope->directorateCode),
                static fn (\App\Entity\Appointment $appointment): bool => in_array($appointment->getStatus(), [AppointmentStatus::Approved, AppointmentStatus::Rescheduled, AppointmentStatus::CheckedIn, AppointmentStatus::Completed, AppointmentStatus::NoShow], true),
            )),
        ]);
    }

    #[Route('/appointments/{id}', name: 'staff_appointment_show', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function showAppointment(
        int $id,
        Request $request,
        AppointmentRepository $appointments,
        TrackingService $tracking,
        EntityManagerInterface $entityManager,
        #[CurrentUser] User $user,
    ): Response {
        $appointment = $this->loadStaffAppointment($appointments, $id, $user);
        $meetingForm = null;
        if ($appointment->canManageMeetingUrl()) {
            $meetingForm = $this->createForm(AppointmentMeetingType::class, $appointment);
            $meetingForm->handleRequest($request);
            if ($meetingForm->isSubmitted() && $meetingForm->isValid()) {
                $entityManager->flush();
                $this->addFlash('success', 'Meeting URL saved. The student can view it in their appointment details.');

                return $this->redirectToRoute('staff_appointment_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            }
        } elseif ($request->isMethod('POST')) {
            throw $this->createAccessDeniedException('Meeting URLs can only be set for approved virtual appointments.');
        }

        return $this->render('staff/appointments/show.html.twig', [
            'appointment' => $appointment,
            'history' => $tracking->history($appointment),
            'meetingForm' => $meetingForm,
            'rescheduleForm' => \in_array($appointment->getStatus(), AppointmentStatus::occupying(), true)
                ? $this->createForm(AppointmentRescheduleType::class, $appointment, ['action' => $this->generateUrl('staff_appointment_reschedule', ['id' => $id])])->createView()
                : null,
        ]);
    }

    #[Route('/appointments/{id}/reschedule', name: 'staff_appointment_reschedule', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rescheduleAppointment(
        int $id,
        Request $request,
        AppointmentRepository $appointments,
        EntityManagerInterface $entityManager,
        TrackingService $tracking,
        AppNotifier $notifier,
        #[CurrentUser] User $user,
    ): Response {
        $appointment = $this->loadStaffAppointment($appointments, $id, $user);
        $back = $this->redirectToRoute('staff_appointment_show', ['id' => $id]);
        if (!\in_array($appointment->getStatus(), AppointmentStatus::occupying(), true)) {
            $this->addFlash('danger', 'Only pending or upcoming appointments can be rescheduled.');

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

        $appointment->setStatus(AppointmentStatus::Rescheduled);
        $appointment->setMeetingUrl(null);
        $zone = new \DateTimeZone(AppointmentAvailability::TIMEZONE);
        $note = \sprintf('Rescheduled by staff from %s to %s.', $previous->setTimezone($zone)->format('M j, Y g:i A'), $appointment->getScheduledAt()->setTimezone($zone)->format('M j, Y g:i A'));
        if ($reason = trim((string) $form->get('note')->getData())) {
            $note .= ' Reason: '.$reason;
        }
        $tracking->record($appointment, $from, AppointmentStatus::Rescheduled->label(), $user, $note);
        $entityManager->flush();

        $notifier->notify(
            $appointment->getStudent(),
            'Appointment rescheduled',
            $appointment->getReferenceCode().' has been moved to '.$appointment->getScheduledAt()->setTimezone($zone)->format('M j, Y g:i A').'.',
            $this->generateUrl('portal_appointment_show', ['id' => $id])
        );
        $this->addFlash('success', 'Appointment rescheduled and the student has been notified.');

        return $back;
    }

    #[Route('/appointments/{id}/status', name: 'staff_appointment_status', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function appointmentStatus(
        int $id,
        Request $request,
        AppointmentRepository $appointments,
        EntityManagerInterface $entityManager,
        TrackingService $tracking,
        AppNotifier $notifier,
        #[CurrentUser] User $user,
    ): Response {
        $appointment = $this->loadStaffAppointment($appointments, $id, $user);
        if (!$this->isCsrfTokenValid('appointment-status-'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $status = AppointmentStatus::tryFrom((string) $request->request->get('status'));
        if (!$status) {
            $this->addFlash('danger', 'Invalid status.');

            return $this->redirectToRoute('staff_appointment_show', ['id' => $id]);
        }

        $from = $appointment->getStatus()->label();
        $appointment->setStatus($status);
        $tracking->record($appointment, $from, $status->label(), $user, (string) $request->request->get('note'));
        $entityManager->flush();

        $notifier->notify(
            $appointment->getStudent(),
            'Appointment update',
            $appointment->getReferenceCode().' is now '.$status->label(),
            $this->generateUrl('portal_appointment_show', ['id' => $id])
        );
        $this->addFlash('success', 'Appointment status updated.');

        return $this->redirectToRoute('staff_appointment_show', ['id' => $id]);
    }

    /** The register sheet: one tab per document register (?sheet=), each with its own records and columns. */
    #[Route('/documents', name: 'staff_documents', methods: ['GET'])]
    public function documents(Request $request, \App\Repository\OfficeDocumentRecordRepository $records, \App\Service\OfficeDocumentRowForm $rowForms, \App\Service\OfficeDocumentRegister $register, \App\Service\OfficeDocumentSheets $sheets, \App\Repository\OfficeDocumentColumnRepository $columns, \App\Repository\CampusRepository $campuses, \App\Repository\OfficeDocumentStatusRepository $statuses, #[CurrentUser] User $user): Response
    {
        $session = $request->getSession();
        $requested = $request->query->get('sheet');
        $sheet = $sheets->select($user, is_string($requested) && ctype_digit($requested) ? (int) $requested : null, $session->get(self::LAST_SHEET));
        if (null !== $sheet) {
            // Coming back to the register reopens the tab the official last worked in.
            $session->set(self::LAST_SHEET, $sheet->getId());
        }
        $rows = null === $sheet ? [] : $records->forOfficial($user, false, $sheet);
        $recordForms = [];
        foreach ($rows as $row) {
            $recordForms[$row->getId()] = $rowForms->create($row)->createView();
        }
        // New rows and columns can only be added to the official's own office's tabs.
        $manageable = null !== $sheet && $this->isGranted(\App\Security\OfficeDocumentSheetVoter::MANAGE, $sheet);
        $newRecord = $manageable ? $register->create($user, $sheet) : null;
        $tabs = $sheets->tabsFor($user);
        $own = $sheets->ownUnit($user);

        return $this->render('staff/documents/index.html.twig', [
            'records' => $rows,
            'sheet' => $sheet,
            'tabs' => $tabs,
            'ownUnit' => $own,
            'tabCounts' => $records->countsBySheet($tabs),
            'campuses' => $campuses->alphabetical(),
            'statuses' => $statuses->ordered(),
            'recordForms' => $recordForms,
            'columns' => null === $sheet ? [] : $columns->forSheet($sheet),
            'columnForm' => $newRecord ? $this->createForm(\App\Form\OfficeDocumentColumnType::class, new \App\Entity\OfficeDocumentColumn($sheet), ['action' => $this->generateUrl('office_document_column_new', ['sheet' => $sheet->getId()]), 'attr' => ['data-action' => 'submit->document-sheet#addColumn', 'data-turbo' => 'false']])->createView() : null,
            'newRecord' => $newRecord,
            'newRecordForm' => $newRecord ? $rowForms->create($newRecord)->createView() : null,
        ]);
    }

    private const LAST_SHEET = 'office_document_sheet';

    #[Route('/document-tracking', name: 'staff_document_tracking', methods: ['GET'])]
    public function documentTracking(DocumentRequestRepository $documents, #[CurrentUser] User $user): Response
    {
        $scope = StaffScope::for($user);

        return $this->render('staff/documents/tracking.html.twig', [
            'documents' => $documents->findForStaff($scope->unit, $scope->campus, $scope->directorateCode),
        ]);
    }

    #[Route('/documents/{id}', name: 'staff_document_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function showDocument(int $id, DocumentRequestRepository $documents, TrackingService $tracking, #[CurrentUser] User $user): Response
    {
        $document = $this->loadStaffDocument($documents, $id, $user);

        return $this->render('staff/documents/show.html.twig', [
            'document' => $document,
            'history' => $tracking->history($document),
        ]);
    }

    #[Route('/documents/{id}/status', name: 'staff_document_status', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function documentStatus(
        int $id,
        Request $request,
        DocumentRequestRepository $documents,
        EntityManagerInterface $entityManager,
        TrackingService $tracking,
        AppNotifier $notifier,
        #[CurrentUser] User $user,
    ): Response {
        $document = $this->loadStaffDocument($documents, $id, $user);
        if (!$this->isCsrfTokenValid('document-status-'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $status = RequestStatus::tryFrom((string) $request->request->get('status'));
        if (!$status) {
            $this->addFlash('danger', 'Invalid status.');

            return $this->redirectToRoute('staff_document_show', ['id' => $id]);
        }

        $from = $document->getStatus()->label();
        $document->setStatus($status);
        if ($status === RequestStatus::Released) {
            $document->setReleasedAt(new \DateTimeImmutable());
        }
        $tracking->record($document, $from, $status->label(), $user, (string) $request->request->get('note'));
        $entityManager->flush();
        $notifier->notify($document->getStudent(), 'Document request update', $document->getReferenceCode().' — '.$status->label(), $this->generateUrl('portal_document_show', ['id' => $id]));
        $this->addFlash('success', 'Document status updated.');

        return $this->redirectToRoute('staff_document_show', ['id' => $id]);
    }

    private function loadStaffAppointment(AppointmentRepository $appointments, int $id, User $user): \App\Entity\Appointment
    {
        $appointment = $appointments->find($id);
        if (!$appointment) {
            throw $this->createNotFoundException();
        }
        $this->assertStaffEntityAccess($user, $appointment->getCampus(), $appointment->getUnit());

        return $appointment;
    }

    private function loadStaffDocument(DocumentRequestRepository $documents, int $id, User $user): \App\Entity\DocumentRequest
    {
        $document = $documents->find($id);
        if (!$document) {
            throw $this->createNotFoundException();
        }
        $this->assertStaffEntityAccess($user, $document->getCampus(), $document->getUnit());

        return $document;
    }

    private function assertStaffEntityAccess(User $user, \App\Entity\Campus $campus, \App\Entity\SasUnit $unit): void
    {
        if (!StaffScope::for($user)->allows($campus, $unit)) {
            throw $this->createAccessDeniedException();
        }
    }

}
