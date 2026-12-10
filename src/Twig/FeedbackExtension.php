<?php

namespace App\Twig;

use App\Entity\Appointment;
use App\Entity\DocumentRequest;
use App\Entity\ServiceRequest;
use App\Enum\FeedbackQuestion;
use App\Service\FeedbackPanel;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Attribute\AsTwigFunction;

class FeedbackExtension
{
    public function __construct(private readonly FeedbackPanel $panel, private readonly Security $security)
    {
    }

    /** Excellent, Good, Moderate, Poor or Very poor, for an average score from 1 to 5. */
    #[AsTwigFunction('adjectival_rating')]
    public function adjectivalRating(?float $score): string
    {
        return FeedbackQuestion::adjectival($score);
    }

    /** @return array<string, mixed>|null */
    #[AsTwigFunction('feedback_panel')]
    public function feedbackPanel(Appointment|ServiceRequest|DocumentRequest $subject): ?array
    {
        return $this->panel->build($subject, $this->security->getUser());
    }
}
