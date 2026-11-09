<?php

namespace App\Enum;

enum AnnouncementScope: string
{
    case University = 'university';
    case Campus = 'campus';
    case Offices = 'offices';

    public function label(): string
    {
        return match ($this) {
            self::University => 'University-wide',
            self::Campus => 'Campus',
            self::Offices => 'Offices',
        };
    }
}
