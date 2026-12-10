<?php

namespace App\Service;

use App\Entity\SasUnit;
use App\Entity\User;

/**
 * Who someone is at the moment of an activity: their role and their office (and its directorate). Stored with
 * each log entry, so the history stays correct after a person is reassigned or the account changes.
 */
class ActivityActor
{
    public function __construct(private readonly OfficeProfileContext $profiles, private readonly StaffWorkspace $workspace)
    {
    }

    public function role(User $user): string
    {
        return $this->profiles->supports($user) ? $this->profiles->current($user)->title() : $user->getRoleLabel();
    }

    /** The office the person works from: the workspace office for SAS staff, otherwise their assigned unit. */
    public function office(User $user): ?SasUnit
    {
        return $this->workspace->personalUnit($user) ?? $user->getStaffUnit();
    }

    /** @return array{role: string, unitId: ?int, office: ?string, directorate: ?string} */
    public function describe(User $user): array
    {
        $unit = $this->office($user);

        return ['role' => mb_substr($this->role($user), 0, 120), 'unitId' => $unit?->getId(), 'office' => $unit?->getName(), 'directorate' => self::directorateOf($unit)];
    }

    /** "VPSAS" for the Office of the VPSAS, otherwise the directorate code (SDS, SWS, ISPS). */
    public static function directorateOf(?SasUnit $unit): ?string
    {
        if (null === $unit) {
            return null;
        }

        return SasPositions::isVpsasOffice($unit) ? SasPositions::VPSAS_OFFICE : $unit->getDirectorate()->getCode();
    }
}
