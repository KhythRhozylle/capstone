<?php

namespace App\Controller;

use App\Entity\OfficeDocumentColumn;
use App\Entity\OfficeDocumentRecord;
use App\Entity\OfficeDocumentSheet;
use App\Entity\User;
use App\Form\OfficeDocumentRecordType;
use App\Repository\OfficeDocumentRecordRepository;
use App\Repository\OfficeDocumentSheetRepository;
use App\Security\OfficeDocumentSheetVoter;
use App\Service\DocumentRegisterPdf;
use App\Service\OfficeDocumentRegister;
use App\Service\OfficeDocumentSheets;
use App\Service\TrackingService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_STAFF')]
class OfficeDocumentRecordController extends AbstractController
{
    public function __construct(
        private readonly \App\Repository\OfficeDocumentColumnRepository $columns,
        private readonly OfficeDocumentSheetRepository $sheetRepository,
        private readonly OfficeDocumentSheets $sheets,
    ) {
    }

    #[Route('/staff/document-records/row', name: 'office_document_row', methods: ['GET'])]
    public function row(#[CurrentUser] User $user, OfficeDocumentRegister $register, \App\Service\OfficeDocumentRowForm $rowForms, #[\Symfony\Component\HttpKernel\Attribute\MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] \App\Dto\InsertRowsQuery $query = new \App\Dto\InsertRowsQuery()): Response
    {
        $rows = [];
        $sheet = $this->sheetFor($query->sheet, OfficeDocumentSheetVoter::MANAGE) ?? $this->sheets->defaultFor($register->officeOf($user));
        $columns = $this->columns->forSheet($sheet);
        for ($i = 0; $i < $query->count; ++$i) {
            $record = $register->create($user, $sheet);
            $form = $rowForms->create($record, bin2hex(random_bytes(8)));
            $rows[] = $this->renderView('staff/document_records/_row.html.twig', ['record' => $record, 'form' => $form->createView(), 'columns' => $columns]);
        }

        return $this->json(['html' => implode('', $rows), 'rows' => $rows]);
    }

    #[Route('/staff/document-records/columns/new', name: 'office_document_column_new', methods: ['POST'])]
    public function column(Request $request, #[CurrentUser] User $user, OfficeDocumentRegister $register, \Doctrine\ORM\EntityManagerInterface $manager, \Symfony\Component\Validator\Validator\ValidatorInterface $validator): Response
    {
        $sheet = $this->sheetFor($this->sheetId($request), OfficeDocumentSheetVoter::MANAGE) ?? $this->sheets->defaultFor($register->officeOf($user));
        $column = new \App\Entity\OfficeDocumentColumn($sheet);
        $form = $this->createForm(\App\Form\OfficeDocumentColumnType::class, $column);
        // A deleted column of the same name is dropped for good so the name can be reused. This must run before the
        // form is submitted, because submitting also runs the unique-name validation.
        $submitted = $request->request->all('office_document_column');
        if (is_string($submitted['label'] ?? null)) {
            $this->columns->purgeDeletedNamed($sheet, trim($submitted['label']));
        }
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            $errors = [];
            foreach ($form->getErrors(true) as $error) {
                $errors[] = $error->getMessage();
            }

            return $this->json(['message' => implode(' ', $errors) ?: 'Enter a column name.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $options = $this->parseOptions($form->get('options')->getData());
        if (OfficeDocumentColumn::TYPE_DROPDOWN === $column->getType() && [] === $options) {
            return $this->json(['message' => 'Add at least one dropdown option.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $after = $this->validAnchor((string) $form->get('after')->getData(), $sheet);
        $count = OfficeDocumentColumn::TYPE_TEXT === $column->getType() ? (int) $form->get('count')->getData() : 1;
        $batch = [];
        for ($i = 1; $i <= $count; ++$i) {
            $entry = new \App\Entity\OfficeDocumentColumn($sheet);
            $entry->setLabel(1 === $count ? $column->getLabel() : $column->getLabel().' '.$i);
            $entry->setType($column->getType());
            $entry->setOptions(OfficeDocumentColumn::TYPE_DROPDOWN === $column->getType() ? $options : []);
            $entry->setAfterKey($after);
            $errors = $validator->validate($entry);
            if (count($errors)) {
                $messages = [];
                foreach ($errors as $error) {
                    $messages[] = $error->getMessage();
                }

                return $this->json(['message' => implode(' ', $messages)], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $batch[] = $entry;
        }
        $manager->wrapInTransaction(static function () use ($manager, $batch): void {
            $previous = null;
            foreach ($batch as $entry) {
                // Several columns added together stay in the order typed, one after another.
                if (null !== $previous) {
                    $entry->setAfterKey($previous->getKey());
                }
                $manager->persist($entry);
                $manager->flush();
                $previous = $entry;
            }
        });
        $columns = array_map(fn (OfficeDocumentColumn $entry): array => $this->describe($entry), $batch);

        return $this->json($columns[0] + ['columns' => $columns], Response::HTTP_CREATED);
    }

    #[Route('/staff/document-records/columns/{id}/edit', name: 'office_document_column_edit', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function editColumn(int $id, Request $request, #[CurrentUser] User $user, OfficeDocumentRegister $register, \Doctrine\ORM\EntityManagerInterface $manager, \Symfony\Component\Validator\Validator\ValidatorInterface $validator): Response
    {
        $register->officeOf($user);
        $column = null;
        foreach ($this->columns->forOfficial($user) as $candidate) {
            if ($candidate->getId() === $id) {
                $column = $candidate;
            }
        }
        $column ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('office_document_column', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $column->setLabel(trim((string) $request->request->get('label')));
        $this->columns->purgeDeletedNamed($column->getSheet(), $column->getLabel());
        if (OfficeDocumentColumn::TYPE_DROPDOWN === $column->getType()) {
            $options = $this->parseOptions($request->request->get('options'));
            if ([] === $options) {
                return $this->json(['message' => 'Add at least one dropdown option.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $column->setOptions($options);
        }
        $errors = $validator->validate($column);
        if (count($errors)) {
            return $this->json(['message' => $errors[0]->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $manager->flush();

        return $this->json($this->describe($column));
    }

    #[Route('/staff/document-records/columns/{id}/delete', name: 'office_document_column_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function deleteColumn(int $id, Request $request, #[CurrentUser] User $user, OfficeDocumentRegister $register, \Doctrine\ORM\EntityManagerInterface $manager): Response
    {
        $register->officeOf($user);
        $column = null;
        foreach ($this->columns->forOfficial($user) as $candidate) {
            if ($candidate->getId() === $id) {
                $column = $candidate;
            }
        }
        $column ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('office_document_column', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $manager->wrapInTransaction(function () use ($manager, $column): void {
            // Columns that sat to the right of this one move up to where it was, so the order stays intact.
            foreach ($this->columns->forSheet($column->getSheet()) as $other) {
                if ($other->getAfterKey() === $column->getKey()) {
                    $other->setAfterKey($column->getAfterKey());
                }
            }
            $column->setDeletedAt(new \DateTimeImmutable());
        });

        return $this->json(['deleted' => true, 'id' => $id, 'label' => $column->getLabel()]);
    }

    #[Route('/staff/document-records/columns/{id}/restore', name: 'office_document_column_restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function restoreColumn(int $id, Request $request, #[CurrentUser] User $user, OfficeDocumentRegister $register, \Doctrine\ORM\EntityManagerInterface $manager): Response
    {
        $register->officeOf($user);
        $column = null;
        foreach ($this->columns->forOfficial($user, true) as $candidate) {
            if ($candidate->getId() === $id) {
                $column = $candidate;
            }
        }
        $column ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('office_document_column', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        foreach ($this->columns->forSheet($column->getSheet()) as $live) {
            if ($live->getLabel() === $column->getLabel()) {
                return $this->json(['message' => 'A column named "'.$column->getLabel().'" already exists, so the deleted one cannot be restored.'], Response::HTTP_CONFLICT);
            }
        }
        $column->setDeletedAt(null);
        $manager->flush();

        return $this->json($this->describe($column));
    }

    /** @return list<string> */
    private function parseOptions(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return [];
        }
        return OfficeDocumentColumn::normalizeOptions($decoded);
    }

    /** The header a new column is placed after: a fixed field or an existing column of the same register tab. */
    private function validAnchor(string $after, OfficeDocumentSheet $sheet): ?string
    {
        if (isset(\App\Service\DocumentSheetLayout::FIELDS[$after])) {
            return $after;
        }
        foreach ($this->columns->forSheet($sheet) as $existing) {
            if ($existing->getKey() === $after) {
                return $after;
            }
        }

        return null;
    }

    /** @return array{id: ?int, label: string, unitId: ?int, type: string, options: list<string>, after: ?string, key: string} */
    private function describe(OfficeDocumentColumn $entry): array
    {
        return ['id' => $entry->getId(), 'label' => $entry->getLabel(), 'unitId' => $entry->getUnit()->getId(), 'sheetId' => $entry->getSheet()->getId(), 'type' => $entry->getType(), 'options' => $entry->getOptions(), 'after' => $entry->getAfterKey(), 'key' => $entry->getKey(), 'editUrl' => $this->generateUrl('office_document_column_edit', ['id' => $entry->getId()])];
    }

    #[Route('/staff/document-records/new', name: 'office_document_new', methods: ['GET', 'POST'])]
    #[Route('/staff/document-records/{id}/edit', name: 'office_document_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function form(Request $request, #[CurrentUser] User $user, OfficeDocumentRecordRepository $records, OfficeDocumentRegister $register, \App\Service\OfficeDocumentRowForm $rowForms, ?int $id = null): Response
    {
        // A new record is filed under the tab it was typed into; an existing one never changes tab when edited.
        $record = null === $id ? $register->create($user, $this->sheetFor($this->sheetId($request), OfficeDocumentSheetVoter::MANAGE)) : $this->load($id, $user, $records, $register);
        $previous = null === $id ? null : $record->getStatus()->label();
        $inline = $request->query->getBoolean('inline');
        $form = $inline ? $rowForms->create($record, $request->query->get('row')) : $this->createForm(OfficeDocumentRecordType::class, $record);
        $form->handleRequest($request);
        $columns = $this->columns->forSheet($record->getSheet());
        if ($form->isSubmitted() && $form->isValid()) {
            $register->save($record, $user, $previous);
            if ($inline && 'json' === $request->getPreferredFormat()) {
                $saved = $rowForms->create($record)->createView();
                $blank = null === $id ? $register->create($user, $record->getSheet()) : null;

                return $this->json([
                    'html' => $this->renderView('staff/document_records/_row.html.twig', ['record' => $record, 'form' => $saved, 'columns' => $columns]),
                    'newRow' => $blank ? $this->renderView('staff/document_records/_row.html.twig', ['record' => $blank, 'form' => $rowForms->create($blank)->createView(), 'columns' => $columns]) : null,
                ]);
            }
            if ($inline) {
                return $this->redirectToRoute('staff_documents', ['sheet' => $record->getSheet()->getId()], Response::HTTP_SEE_OTHER);
            }
            $this->addFlash('success', null === $id ? 'Office document recorded.' : 'Office document updated.');

            return $this->redirectToRoute('office_document_show', ['id' => $record->getId()], Response::HTTP_SEE_OTHER);
        }

        if ($inline && $form->isSubmitted() && 'json' === $request->getPreferredFormat()) {
            return $this->json(['html' => $this->renderView('staff/document_records/_row.html.twig', ['record' => $record, 'form' => $form->createView(), 'columns' => $columns])], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->render('staff/document_records/form.html.twig', ['form' => $form, 'record' => $record, 'editing' => null !== $id]);
    }

    #[Route('/staff/document-records/{id}', name: 'office_document_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id, #[CurrentUser] User $user, OfficeDocumentRecordRepository $records, OfficeDocumentRegister $register, TrackingService $tracking): Response
    {
        $record = $this->load($id, $user, $records, $register);

        return $this->render('staff/document_records/show.html.twig', ['record' => $record, 'history' => $tracking->history($record), 'columns' => $this->columns->forSheet($record->getSheet())]);
    }

    #[Route('/staff/document-records/{id}/delete', name: 'office_document_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(int $id, Request $request, #[CurrentUser] User $user, OfficeDocumentRecordRepository $records, OfficeDocumentRegister $register): Response
    {
        $record = $this->load($id, $user, $records, $register);
        if (!$this->isCsrfTokenValid('office-document-delete-'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $register->archive($record, $user);
        if ('json' === $request->getPreferredFormat()) {
            return $this->json(['deleted' => true, 'archived' => true]);
        }
        $this->addFlash('success', 'Office document moved to the archive.');

        return $this->redirectToRoute('staff_documents', ['sheet' => $record->getSheet()->getId()], Response::HTTP_SEE_OTHER);
    }

    /** The archive of one register tab (?sheet=), or of every tab the official sees when none is named. */
    #[Route('/staff/document-records/archive', name: 'office_documents_archive', methods: ['GET'])]
    public function archive(Request $request, #[CurrentUser] User $user, OfficeDocumentRecordRepository $records, OfficeDocumentRegister $register): Response
    {
        $register->officeOf($user);

        return $this->render('staff/document_records/_archive.html.twig', ['records' => $records->forOfficial($user, true, $this->sheetFor($this->sheetId($request), OfficeDocumentSheetVoter::VIEW))]);
    }

    #[Route('/staff/document-records/{id}/restore', name: 'office_document_restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function restore(int $id, Request $request, #[CurrentUser] User $user, OfficeDocumentRecordRepository $records, OfficeDocumentRegister $register, \App\Service\OfficeDocumentRowForm $rowForms): Response
    {
        $record = $this->load($id, $user, $records, $register);
        if (!$this->isCsrfTokenValid('office-document-restore-'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $register->restore($record, $user);

        return $this->json(['html' => $this->renderView('staff/document_records/_row.html.twig', ['record' => $record, 'form' => $rowForms->create($record)->createView(), 'columns' => $this->columns->forSheet($record->getSheet())])]);
    }

    #[Route('/staff/campuses/new', name: 'office_campus_new', defaults: ['id' => null], methods: ['POST'])]
    #[Route('/staff/campuses/{id}/edit', name: 'office_campus_edit', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function campus(Request $request, #[CurrentUser] User $user, OfficeDocumentRegister $register, \App\Repository\CampusRepository $campuses, \Doctrine\ORM\EntityManagerInterface $manager, ?int $id = null): Response
    {
        $register->officeOf($user);
        if (!$this->isCsrfTokenValid('office-campus', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $name = trim((string) $request->request->get('name'));
        if ('' === $name || mb_strlen($name) > 180) {
            return $this->json(['message' => 'Enter a campus name of up to 180 characters.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($campuses->nameTaken($name, $id)) {
            return $this->json(['message' => 'A campus with this name already exists.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (null === $id) {
            $code = strtoupper(substr(preg_replace('/[^A-Za-z0-9]+/', '-', $name) ?: 'CAMPUS', 0, 24)).'-'.strtoupper(bin2hex(random_bytes(3)));
            $campus = new \App\Entity\Campus($code, $name);
            $manager->persist($campus);
        } else {
            $campus = $campuses->find($id) ?? throw $this->createNotFoundException();
            $campus->setName($name);
        }
        $manager->flush();

        return $this->json(['id' => $campus->getId(), 'name' => $campus->getName()], null === $id ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    #[Route('/staff/document-statuses/new', name: 'office_status_new', defaults: ['id' => null], methods: ['POST'])]
    #[Route('/staff/document-statuses/{id}/edit', name: 'office_status_edit', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function status(Request $request, #[CurrentUser] User $user, OfficeDocumentRegister $register, \App\Repository\OfficeDocumentStatusRepository $statuses, \Doctrine\ORM\EntityManagerInterface $manager, ?int $id = null): Response
    {
        $register->officeOf($user);
        if (!$this->isCsrfTokenValid('office-status', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $label = trim((string) $request->request->get('name'));
        $color = strtolower((string) $request->request->get('color', '#e2e8f0'));
        if ('' === $label || mb_strlen($label) > 80) {
            return $this->json(['message' => 'Enter a status name of up to 80 characters.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!preg_match('/^#[0-9a-f]{6}$/D', $color)) {
            return $this->json(['message' => 'Choose a valid colour.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($statuses->labelTaken($label, $id)) {
            return $this->json(['message' => 'A status with this name already exists.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (null === $id) {
            $status = new \App\Entity\OfficeDocumentStatus('custom_'.bin2hex(random_bytes(6)), $label, $color);
            $manager->persist($status);
        } else {
            $status = $statuses->find($id) ?? throw $this->createNotFoundException();
            $status->setLabel($label);
            $status->setColor($color);
        }
        $manager->flush();

        return $this->json(['id' => $status->getId(), 'name' => $status->getLabel(), 'color' => $status->getColor(), 'textColor' => $status->getTextColor()], null === $id ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    #[Route('/staff/document-records/print', name: 'office_documents_print', defaults: ['pdf' => false], methods: ['GET'])]
    #[Route('/staff/document-records/pdf', name: 'office_documents_pdf', defaults: ['pdf' => true], methods: ['GET'])]
    #[Route('/staff/document-records/{id}/print', name: 'office_document_print', requirements: ['id' => '\d+'], defaults: ['pdf' => false], methods: ['GET'])]
    #[Route('/staff/document-records/{id}/pdf', name: 'office_document_pdf', requirements: ['id' => '\d+'], defaults: ['pdf' => true], methods: ['GET'])]
    /**
     * Prints or exports one register tab (?sheet=, as the page's buttons do) or a single record.
     * Without ?sheet= every register the official sees is exported, grouped by register.
     */
    public function export(bool $pdf, Request $request, #[CurrentUser] User $user, OfficeDocumentRecordRepository $records, OfficeDocumentRegister $register, DocumentRegisterPdf $renderer, ?int $id = null): Response
    {
        $sheet = null;
        if (null === $id) {
            $sheet = $this->sheetFor($this->sheetId($request), OfficeDocumentSheetVoter::VIEW);
            $rows = $records->forOfficial($user, false, $sheet);
        } else {
            $rows = [$this->load($id, $user, $records, $register)];
            $sheet = $rows[0]->getSheet();
        }
        $groups = $this->groupBySheet($rows, null === $sheet ? [] : [$sheet]);
        if (!$pdf) {
            return $this->render('staff/document_records/print.html.twig', ['groups' => $groups, 'pdf' => false, 'single' => null !== $id || null !== $sheet]);
        }
        $name = null === $id ? (null === $sheet ? 'office-document-registers' : 'office-document-register-'.(new \Symfony\Component\String\Slugger\AsciiSlugger())->slug($sheet->getName())->lower()) : 'office-document-'.$id;

        return new Response($renderer->render($groups, null !== $id || null !== $sheet), headers: [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name.'.pdf'),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @param list<OfficeDocumentRecord> $rows
     * @param list<OfficeDocumentSheet>  $sheets tabs to list even when they have no records
     *
     * @return list<array{sheet: OfficeDocumentSheet, records: list<OfficeDocumentRecord>, columns: list<OfficeDocumentColumn>}>
     */
    private function groupBySheet(array $rows, array $sheets): array
    {
        $groups = [];
        foreach ($sheets as $sheet) {
            $groups[$sheet->getId()] = ['sheet' => $sheet, 'records' => []];
        }
        foreach ($rows as $row) {
            $groups[$row->getSheet()->getId()] ??= ['sheet' => $row->getSheet(), 'records' => []];
            $groups[$row->getSheet()->getId()]['records'][] = $row;
        }
        foreach ($groups as &$group) {
            $group['columns'] = $this->columns->forSheet($group['sheet']);
        }
        unset($group);
        // Registers follow the tab order, office by office.
        usort($groups, static fn (array $a, array $b): int => [$a['sheet']->getUnit()->getName(), $a['sheet']->getPosition(), $a['sheet']->getId()] <=> [$b['sheet']->getUnit()->getName(), $b['sheet']->getPosition(), $b['sheet']->getId()]);

        return $groups;
    }

    /** The ?sheet= id sent with the request, if any. */
    private function sheetId(Request $request): ?int
    {
        $raw = $request->query->get('sheet');

        return is_string($raw) && ctype_digit($raw) ? (int) $raw : null;
    }

    /** Loads a register tab and checks the official may use it this way; null when no tab was named. */
    private function sheetFor(?int $id, string $attribute): ?OfficeDocumentSheet
    {
        if (null === $id) {
            return null;
        }
        $sheet = $this->sheetRepository->find($id) ?? throw $this->createNotFoundException('That register page no longer exists.');
        $this->denyAccessUnlessGranted($attribute, $sheet);

        return $sheet;
    }

    private function load(int $id, User $user, OfficeDocumentRecordRepository $records, OfficeDocumentRegister $register): OfficeDocumentRecord
    {
        $record = $records->find($id) ?? throw $this->createNotFoundException();
        $register->assertAccess($record, $user);

        return $record;
    }
}
