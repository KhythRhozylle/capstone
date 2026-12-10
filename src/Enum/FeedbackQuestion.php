<?php

namespace App\Enum;

/**
 * The client satisfaction questions every feedback answers, each rated from 1 (lowest) to 5 (highest).
 * The keys are stored with each answer, so wording can be improved later without losing earlier answers.
 */
enum FeedbackQuestion: string
{
    case Courtesy = 'courtesy';
    case Timeliness = 'timeliness';
    case Clarity = 'clarity';
    case Competence = 'competence';
    case Accessibility = 'accessibility';
    case Overall = 'overall';

    /** What each rating means. */
    public const SCALE = [5 => 'Excellent', 4 => 'Good', 3 => 'Moderate', 2 => 'Poor', 1 => 'Very poor'];

    public function label(): string
    {
        return match ($this) {
            self::Courtesy => 'The staff were courteous, polite and respectful.',
            self::Timeliness => 'I was attended to promptly, without unnecessary waiting.',
            self::Clarity => 'The instructions, requirements and information given were clear.',
            self::Competence => 'The staff were knowledgeable and able to help with my concern.',
            self::Accessibility => 'The office was easy to reach and the process was convenient.',
            self::Overall => 'Overall, I am satisfied with the service of this office.',
        };
    }

    /** Short name for statistics. */
    public function short(): string
    {
        return match ($this) {
            self::Courtesy => 'Courtesy',
            self::Timeliness => 'Timeliness',
            self::Clarity => 'Clarity of information',
            self::Competence => 'Staff competence',
            self::Accessibility => 'Accessibility',
            self::Overall => 'Overall satisfaction',
        };
    }

    /** The adjectival rating of an average score (1.00 to 5.00). */
    public static function adjectival(?float $score): string
    {
        return match (true) {
            null === $score => 'No rating yet',
            $score >= 4.5 => 'Excellent',
            $score >= 3.5 => 'Good',
            $score >= 2.5 => 'Moderate',
            $score >= 1.5 => 'Poor',
            default => 'Very poor',
        };
    }
}
