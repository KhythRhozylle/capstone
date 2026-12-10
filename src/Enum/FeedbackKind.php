<?php

namespace App\Enum;

/** What a feedback is about: a finished appointment or request, or an office's service in general. */
enum FeedbackKind: string
{
    case Appointment = 'appointment';
    case Service = 'service';
    case Document = 'document';
    case General = 'general';

    public function label(): string
    {
        return match ($this) {
            self::Appointment => 'appointment',
            self::Service => 'service request',
            self::Document => 'document request',
            self::General => 'office service',
        };
    }
}
