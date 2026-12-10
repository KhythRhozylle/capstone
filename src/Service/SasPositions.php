<?php

namespace App\Service;

use App\Entity\SasUnit;
use App\Entity\User;
use App\Enum\SasPosition;
use App\Repository\SasUnitRepository;

/**
 * Translates between what an administrator chooses (office + position) and what the existing workspaces read
 * (the account's roles and SAS unit). Keeping that mapping here means the office workspaces, dashboards and
 * access rules work for new accounts exactly as they do for the original ones.
 */
class SasPositions
{
    public const VPSAS_OFFICE = 'VPSAS';
    public const PUBLICATION_UNIT = 'PUB';

    /** Roles that describe a position; anything else an account holds (e.g. ROLE_ADMIN) is kept separately. */
    public const POSITION_ROLES = [
        'ROLE_VPSAS', 'ROLE_VPSAS_SECRETARIAT', 'ROLE_STAFF', 'ROLE_GUIDANCE', 'ROLE_DIRECTOR', 'ROLE_UNIT_HEAD',
        'ROLE_SDS_DIRECTOR', 'ROLE_SWS_DIRECTOR', 'ROLE_ISPS_DIRECTOR', 'ROLE_PUBLICATION', 'ROLE_EMPLOYEE',
    ];

    public function __construct(private readonly SasUnitRepository $units)
    {
    }

    public static function isDirectorateOffice(SasUnit $unit): bool
    {
        return str_ends_with($unit->getCode(), '_OFFICE');
    }

    public static function isVpsasOffice(SasUnit $unit): bool
    {
        return self::VPSAS_OFFICE === $unit->getCode();
    }

    /** The directorate an office belongs to for display and filtering; the VPSAS office stands above them. */
    public static function directorateCode(SasUnit $unit): ?string
    {
        return self::isVpsasOffice($unit) ? null : $unit->getDirectorate()->getCode();
    }

    /** @return list<SasPosition> the positions that exist in this office */
    public function positionsFor(SasUnit $unit): array
    {
        return match (true) {
            self::isVpsasOffice($unit) => [SasPosition::Secretary, SasPosition::OfficeStaff],
            self::isDirectorateOffice($unit) => [SasPosition::Director],
            self::PUBLICATION_UNIT === $unit->getCode() => [SasPosition::UnitHead, SasPosition::Publication],
            default => [SasPosition::UnitHead],
        };
    }

    /** @return list<string> the access roles that open this position's workspace */
    public function rolesFor(SasPosition $position, SasUnit $unit): array
    {
        return match ($position) {
            SasPosition::VicePresident => ['ROLE_VPSAS'],
            SasPosition::Secretary => ['ROLE_VPSAS_SECRETARIAT'],
            SasPosition::OfficeStaff => ['ROLE_STAFF'],
            SasPosition::Director => ['ROLE_'.$unit->getDirectorate()->getCode().'_DIRECTOR', 'ROLE_DIRECTOR'],
            // The CARE desk is opened by ROLE_GUIDANCE, which also grants ROLE_STAFF.
            SasPosition::UnitHead => ['ROLE_UNIT_HEAD', $unit->handlesCare() ? 'ROLE_GUIDANCE' : 'ROLE_STAFF'],
            SasPosition::Publication => ['ROLE_PUBLICATION'],
        };
    }

    /**
     * Reads an account's current office and position from its roles and unit (works for the original accounts too).
     *
     * @return array{position: ?SasPosition, unit: ?SasUnit}
     */
    public function describe(User $user): array
    {
        $roles = $user->getRoles();
        $has = static fn (string $role): bool => \in_array($role, $roles, true);
        if ($has('ROLE_VPSAS')) {
            return ['position' => SasPosition::VicePresident, 'unit' => $this->unit(self::VPSAS_OFFICE)];
        }
        if ($has('ROLE_VPSAS_SECRETARIAT')) {
            return ['position' => SasPosition::Secretary, 'unit' => $this->unit(self::VPSAS_OFFICE)];
        }
        foreach (['SDS', 'SWS', 'ISPS'] as $code) {
            if ($has('ROLE_'.$code.'_DIRECTOR')) {
                return ['position' => SasPosition::Director, 'unit' => $this->unit($code.'_OFFICE')];
            }
        }
        if ($has('ROLE_PUBLICATION')) {
            return ['position' => SasPosition::Publication, 'unit' => $this->unit(self::PUBLICATION_UNIT)];
        }
        if ($has('ROLE_UNIT_HEAD')) {
            return ['position' => SasPosition::UnitHead, 'unit' => $user->getStaffUnit()];
        }
        if (null !== $user->getStaffUnit() || $has('ROLE_STAFF') || $has('ROLE_GUIDANCE')) {
            return ['position' => SasPosition::OfficeStaff, 'unit' => $user->getStaffUnit()];
        }

        return ['position' => null, 'unit' => null];
    }

    /** Gives the account this position: its access roles and SAS unit change; other roles (ROLE_ADMIN) are kept. */
    public function apply(User $user, SasPosition $position, SasUnit $unit): void
    {
        $before = $this->describe($user);
        $kept = array_values(array_diff($user->getRoles(), [...self::POSITION_ROLES, 'ROLE_USER']));
        $user->setRoles(array_values(array_unique([...$this->rolesFor($position, $unit), ...$kept])));
        $user->setStaffUnit(match ($position) {
            // Publication logins have no office workspace of their own (they only post announcements).
            SasPosition::Publication => null,
            // A director who stays director of the same directorate keeps the unit already on the account.
            SasPosition::Director => SasPosition::Director === $before['position'] && $before['unit']?->getId() === $unit->getId() && null !== $user->getStaffUnit() ? $user->getStaffUnit() : $unit,
            default => $unit,
        });
    }

    private function unit(string $code): ?SasUnit
    {
        return $this->units->findOneBy(['code' => $code]);
    }
}
