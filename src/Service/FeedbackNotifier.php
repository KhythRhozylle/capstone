<?php

namespace App\Service;

use App\Entity\Feedback;
use App\Enum\FeedbackQuestion;
use App\Repository\UserRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Lets the people who run an office know that it received feedback. */
class FeedbackNotifier
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly StaffWorkspace $workspace,
        private readonly AppNotifier $notifier,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function received(Feedback $feedback): void
    {
        $recipients = array_filter(
            $this->users->findSasAccounts(),
            fn ($user): bool => $user->isActive() && $this->workspace->owns($user, $feedback->getUnit()),
        );
        if ([] === $recipients) {
            return;
        }
        $score = $feedback->getScore();
        $this->notifier->notifyMany(
            $recipients,
            'New feedback for '.$feedback->getUnit()->getName(),
            sprintf('A %s rated the office %s / 5 (%s).', strtolower($feedback->getRespondentLabel()), null === $score ? '–' : number_format($score, 2), FeedbackQuestion::adjectival($score)),
            $this->urls->generate('staff_feedback'),
        );
    }
}
