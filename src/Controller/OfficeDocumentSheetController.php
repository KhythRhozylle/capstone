<?php

namespace App\Controller;

use App\Dto\DocumentSheetColor;
use App\Dto\DocumentSheetName;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\OfficeDocumentSheet;
use App\Entity\User;
use App\Repository\OfficeDocumentRecordRepository;
use App\Security\OfficeDocumentSheetVoter;
use App\Service\OfficeDocumentRegister;
use App\Service\OfficeDocumentSheets;
use App\Service\SheetChangeRejected;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Adds, renames and deletes the register tabs ("pages") of the Document Monitoring sheet. */
#[IsGranted('ROLE_STAFF')]
#[Route('/staff/document-records/sheets')]
class OfficeDocumentSheetController extends AbstractController
{
    public const CSRF = 'office-document-sheet';

    public function __construct(private readonly OfficeDocumentSheets $sheets)
    {
    }

    #[Route('/new', name: 'office_document_sheet_new', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $user, OfficeDocumentRegister $register, #[MapRequestPayload(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] DocumentSheetName $payload): JsonResponse
    {
        $this->assertToken($request);
        try {
            $sheet = $this->sheets->create($register->officeOf($user), $payload->name);
        } catch (SheetChangeRejected $rejected) {
            return $this->json(['message' => $rejected->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->describe($sheet), Response::HTTP_CREATED);
    }

    #[Route('/{id}/rename', name: 'office_document_sheet_rename', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(OfficeDocumentSheetVoter::MANAGE, subject: 'sheet')]
    public function rename(Request $request, OfficeDocumentSheet $sheet, #[MapRequestPayload(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] DocumentSheetName $payload): JsonResponse
    {
        $this->assertToken($request);
        try {
            $this->sheets->rename($sheet, $payload->name);
        } catch (SheetChangeRejected $rejected) {
            return $this->json(['message' => $rejected->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->describe($sheet));
    }

    #[Route('/{id}/color', name: 'office_document_sheet_color', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(OfficeDocumentSheetVoter::MANAGE, subject: 'sheet')]
    public function color(Request $request, OfficeDocumentSheet $sheet, EntityManagerInterface $manager, #[MapRequestPayload(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] DocumentSheetColor $payload): JsonResponse
    {
        $this->assertToken($request);
        $sheet->setColor($payload->color);
        $manager->flush();

        return $this->json($this->describe($sheet));
    }

    #[Route('/{id}/delete', name: 'office_document_sheet_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(OfficeDocumentSheetVoter::MANAGE, subject: 'sheet')]
    public function delete(Request $request, OfficeDocumentSheet $sheet, OfficeDocumentRecordRepository $records): JsonResponse
    {
        $this->assertToken($request);
        // The page shows the confirmation; the server still refuses unless it was explicitly confirmed.
        if ('DELETE' !== $request->request->get('confirm')) {
            return $this->json(['message' => 'Confirm the deletion first.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $name = $sheet->getName();
        $archived = $records->countsForSheet($sheet)['archived'];
        try {
            $next = $this->sheets->delete($sheet);
        } catch (SheetChangeRejected $rejected) {
            return $this->json(['message' => $rejected->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json(['deleted' => true, 'name' => $name, 'movedArchived' => $archived, 'next' => $this->describe($next)]);
    }

    private function assertToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }

    /** @return array{id: ?int, name: string, url: string} */
    private function describe(OfficeDocumentSheet $sheet): array
    {
        return [
            'id' => $sheet->getId(),
            'name' => $sheet->getName(),
            'color' => $sheet->getColor(),
            'url' => $this->generateUrl('staff_documents', ['sheet' => $sheet->getId()]),
            'renameUrl' => $this->generateUrl('office_document_sheet_rename', ['id' => $sheet->getId()]),
            'deleteUrl' => $this->generateUrl('office_document_sheet_delete', ['id' => $sheet->getId()]),
        ];
    }
}
