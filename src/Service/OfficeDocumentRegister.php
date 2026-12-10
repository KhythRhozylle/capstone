<?php

namespace App\Service;

use App\Entity\OfficeDocumentRecord;
use App\Entity\OfficeDocumentSheet;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class OfficeDocumentRegister
{
    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly TrackingService $tracking,
        private readonly ClockInterface $clock,
        private readonly OfficeProfileContext $profiles,
        private readonly OfficeDocumentSheets $sheets,
    ) {
    }

    /** The office the official records documents for; officials without one cannot change the register. */
    public function officeOf(User $official): \App\Entity\SasUnit
    {
        return $this->sheets->ownUnit($official) ?? throw new AccessDeniedException('An assigned office is required to receive documents.');
    }

    /** A blank record for the official's office, filed under the given tab (or the office's first tab). */
    public function create(User $official, ?OfficeDocumentSheet $sheet = null): OfficeDocumentRecord
    {
        $unit = $this->sheets->ownUnit($official);
        if (null === $unit) {
            throw new AccessDeniedException('An assigned office is required to receive documents.');
        }
        if (null !== $sheet && $sheet->getUnit()->getId() !== $unit->getId()) {
            throw new AccessDeniedException('Documents can only be recorded in your own office\'s registers.');
        }
        $record = new OfficeDocumentRecord($sheet ?? $this->sheets->defaultFor($unit));
        $record->setReceivedBy($this->profiles->actorName($official));
        // The official picks the status; a new row starts without one.
        $record->setStatus(null);

        return $record;
    }

    public function assertAccess(OfficeDocumentRecord $record, User $official): void
    {
        $scope = StaffScope::for($official);
        // The selected campus is the document's origin, not the receiving office's campus.
        $officeScope = new StaffScope(null, $scope->unit, $scope->unrestricted, $scope->directorateCode);
        if ((!$scope->unrestricted && null === $scope->unit && null === $scope->directorateCode)
            || !$officeScope->allows($record->getCampus(), $record->getUnit())) {
            throw new AccessDeniedException();
        }
    }

    public function save(OfficeDocumentRecord $record, User $official, ?string $previousStatus): void
    {
        $this->assertAccess($record, $official);
        $this->manager->wrapInTransaction(function () use ($record, $official, $previousStatus): void {
            $new = null === $record->getId();
            $this->manager->persist($record);
            $this->tracking->record($record, $previousStatus, $record->getStatus()->label(), $official, $new ? 'Office document received.' : 'Office document record updated.');
        });
    }

    public function archive(OfficeDocumentRecord $record, User $official): void
    {
        $this->assertAccess($record, $official);
        $this->manager->wrapInTransaction(function () use ($record, $official): void {
            $record->setArchivedAt($this->clock->now());
            $this->tracking->record($record, $record->getStatus()?->label(), 'Archived', $official, 'Office document record moved to the archive.');
        });
    }

    public function restore(OfficeDocumentRecord $record, User $official): void
    {
        $this->assertAccess($record, $official);
        $this->manager->wrapInTransaction(function () use ($record, $official): void {
            $record->setArchivedAt(null);
            $this->tracking->record($record, 'Archived', $record->getStatus()?->label() ?? 'Restored', $official, 'Office document record restored from the archive.');
        });
    }

    public function delete(OfficeDocumentRecord $record, User $official): void
    {
        $this->assertAccess($record, $official);
        $this->manager->wrapInTransaction(function () use ($record, $official): void {
            $this->tracking->record($record, $record->getStatus()->label(), 'Deleted', $official, 'Office document record deleted.');
            $this->manager->remove($record);
        });
    }
}
