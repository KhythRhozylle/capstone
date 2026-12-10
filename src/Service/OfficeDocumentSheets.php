<?php

namespace App\Service;

use App\Entity\OfficeDocumentSheet;
use App\Entity\SasUnit;
use App\Entity\User;
use App\Repository\OfficeDocumentRecordRepository;
use App\Repository\OfficeDocumentSheetRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The register tabs ("pages") of the Document Monitoring sheet.
 * Each office owns its tabs; officials with a wider scope also see other offices' tabs that hold records.
 */
class OfficeDocumentSheets
{
    public function __construct(
        private readonly OfficeDocumentSheetRepository $sheets,
        private readonly OfficeDocumentRecordRepository $records,
        private readonly StaffWorkspace $workspace,
        private readonly EntityManagerInterface $manager,
        private readonly LockFactory $locks,
    ) {
    }

    /** The office whose register this official writes into, or null when they only review other offices. */
    public function ownUnit(User $official): ?SasUnit
    {
        return $this->workspace->supports($official) ? $this->workspace->personalUnit($official) : $official->getStaffUnit();
    }

    /**
     * The office's tabs in order. An office opening the register for the first time gets the starter tabs.
     *
     * @return list<OfficeDocumentSheet>
     */
    public function forUnit(SasUnit $unit): array
    {
        $sheets = $this->sheets->forUnit($unit);
        if ([] !== $sheets) {
            return $sheets;
        }
        // Two first visits at once must not both create the starter tabs.
        $lock = $this->locks->createLock('office-document-sheets-'.$unit->getId(), 10);
        $lock->acquire(true);
        try {
            $sheets = $this->sheets->forUnit($unit);
            if ([] === $sheets) {
                foreach (OfficeDocumentSheet::DEFAULT_NAMES as $position => $name) {
                    $sheets[] = $sheet = new OfficeDocumentSheet($unit, $name, $position);
                    $this->manager->persist($sheet);
                }
                $this->manager->flush();
            }
        } finally {
            $lock->release();
        }

        return $sheets;
    }

    /**
     * Every tab the official sees: their own office's first, then other offices' tabs that hold records.
     *
     * @return list<OfficeDocumentSheet>
     */
    public function tabsFor(User $official): array
    {
        $own = $this->ownUnit($official);

        return [...(null === $own ? [] : $this->forUnit($own)), ...$this->sheets->othersWithRecords($official, $own)];
    }

    /** The tab to open: the requested one if visible, else the remembered one, else the first. */
    public function select(User $official, ?int $requested, ?int $remembered = null): ?OfficeDocumentSheet
    {
        $tabs = $this->tabsFor($official);
        foreach ([$requested, $remembered] as $id) {
            foreach ($tabs as $tab) {
                if (null !== $id && $tab->getId() === $id) {
                    return $tab;
                }
            }
        }

        return $tabs[0] ?? null;
    }

    /** The default tab new records go to when no tab was named (the office's first tab). */
    public function defaultFor(SasUnit $unit): OfficeDocumentSheet
    {
        return $this->forUnit($unit)[0];
    }

    public function create(SasUnit $unit, string $name): OfficeDocumentSheet
    {
        $this->forUnit($unit);
        $sheet = new OfficeDocumentSheet($unit, $name, $this->sheets->nextPosition($unit));
        $this->assertNameFree($sheet, $sheet->getName());
        $this->manager->persist($sheet);
        $this->manager->flush();

        return $sheet;
    }

    /** Renaming only changes the label: the tab keeps its id, so its records and columns stay attached. */
    public function rename(OfficeDocumentSheet $sheet, string $name): void
    {
        $probe = new OfficeDocumentSheet($sheet->getUnit(), $name);
        $this->assertNameFree($sheet, $probe->getName());
        $sheet->setName($probe->getName());
        $this->manager->flush();
    }

    /**
     * Deletes an empty tab. A tab that still lists records is never deleted, and a tab whose only records
     * are archived hands them to another tab's archive, so nothing is ever removed with it.
     *
     * @return OfficeDocumentSheet the tab archived records were moved to, or the tab to open next
     *
     * @throws SheetChangeRejected when the tab cannot be deleted, with the reason to show
     */
    public function delete(OfficeDocumentSheet $sheet): OfficeDocumentSheet
    {
        $lock = $this->locks->createLock('office-document-sheets-'.$sheet->getUnit()->getId(), 10);
        $lock->acquire(true);
        try {
            $siblings = array_values(array_filter($this->sheets->forUnit($sheet->getUnit()), static fn (OfficeDocumentSheet $other): bool => $other->getId() !== $sheet->getId()));
            if ([] === $siblings) {
                throw new SheetChangeRejected('An office needs at least one register page, so the last page cannot be deleted.');
            }
            $counts = $this->records->countsForSheet($sheet);
            if ($counts['active'] > 0) {
                throw new SheetChangeRejected(sprintf('"%s" still has %d record%s. Delete or archive %s first; registers with records cannot be deleted.', $sheet->getName(), $counts['active'], 1 === $counts['active'] ? '' : 's', 1 === $counts['active'] ? 'it' : 'them'));
            }
            $heir = $siblings[0];
            $this->manager->wrapInTransaction(function () use ($sheet, $heir): void {
                foreach ($this->records->findBy(['sheet' => $sheet]) as $archived) {
                    $archived->moveToSheet($heir);
                }
                // Custom columns belong to the tab and hold no records of their own any more.
                $this->manager->createQuery('DELETE FROM App\Entity\OfficeDocumentColumn c WHERE c.sheet = :sheet')->setParameter('sheet', $sheet)->execute();
                $this->manager->remove($sheet);
            });

            return $heir;
        } finally {
            $lock->release();
        }
    }

    private function assertNameFree(OfficeDocumentSheet $sheet, string $name): void
    {
        if ('' === $name) {
            throw new SheetChangeRejected('Enter a page name.');
        }
        if (mb_strlen($name) > 80) {
            throw new SheetChangeRejected('Page names can be up to 80 characters.');
        }
        if ($this->sheets->nameTaken($sheet->getUnit(), $name, $sheet->getId())) {
            throw new SheetChangeRejected('Your office already has a register page named "'.$name.'".');
        }
    }
}
