<?php

namespace App\Enum;

/** An SAS designation. Administrators pick one; the system derives the access roles and workspace from it. */
enum SasPosition: string
{
    case VicePresident = 'vice_president';
    case Secretary = 'secretary';
    case OfficeStaff = 'office_staff';
    case Director = 'director';
    case UnitHead = 'unit_head';
    case Publication = 'publication';

    public function label(): string
    {
        return match ($this) {
            self::VicePresident => 'Vice President',
            self::Secretary => 'Secretary',
            self::OfficeStaff => 'Office Staff',
            self::Director => 'Director',
            self::UnitHead => 'Unit Head',
            self::Publication => 'Student Publication',
        };
    }

    /** Positions an administrator may give. The Vice President is the shared VPSAS office account, not assigned here. */
    public function isAssignable(): bool
    {
        return self::VicePresident !== $this;
    }

    /** Only one active account may hold these per office or directorate. */
    public function isSingleHolder(): bool
    {
        return \in_array($this, [self::VicePresident, self::Director, self::UnitHead], true);
    }

    /** @return list<self> */
    public static function assignable(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $position) => $position->isAssignable()));
    }
}
