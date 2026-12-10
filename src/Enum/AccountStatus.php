<?php

namespace App\Enum;

/** Whether an account may sign in. Accounts are deactivated or suspended instead of deleted, so their history stays. */
enum AccountStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Suspended = 'suspended';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Inactive => 'Inactive',
            self::Suspended => 'Suspended',
        };
    }

    /** Message shown on the sign-in page; it never reveals the internal reason. */
    public function signInMessage(): string
    {
        return match ($this) {
            self::Active => '',
            self::Inactive => 'This account has been deactivated. Please contact the VPSAS office.',
            self::Suspended => 'This account is suspended. Please contact the VPSAS office.',
        };
    }
}
