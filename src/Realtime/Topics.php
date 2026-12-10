<?php

namespace App\Realtime;

/**
 * Names of the real-time channels. They are identifiers only, never fetched: Mercure matches
 * topics as URLs, which lets one subscription pattern cover every unit.
 */
final class Topics
{
    public const BASE = 'https://sas.local/';
    public const ANNOUNCEMENTS = self::BASE.'announcements';
    /** URL pattern matching every unit topic (university-wide staff). */
    public const ALL_UNITS = self::BASE.'unit/:id';

    public static function user(int $id): string
    {
        return self::BASE.'user/'.$id;
    }

    public static function unit(int $id): string
    {
        return self::BASE.'unit/'.$id;
    }
}
