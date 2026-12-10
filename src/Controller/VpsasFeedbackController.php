<?php

namespace App\Controller;

use App\Dto\FeedbackQuery;
use App\Entity\User;
use App\Enum\FeedbackQuestion;
use App\Repository\FeedbackRepository;
use App\Repository\SasUnitRepository;
use App\Service\FeedbackStatistics;
use App\Service\StaffScope;
use App\Service\StaffWorkspace;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The feedback SAS offices received, with satisfaction statistics calculated automatically per office and per
 * question. Each person sees the offices they oversee: VPSAS all offices, a Director their directorate, a Unit Head
 * their unit.
 */
class VpsasFeedbackController extends AbstractController
{
    #[Route('/vpsas/feedback', name: 'vpsas_feedback', methods: ['GET'])]
    #[Route('/staff/feedback', name: 'staff_feedback', methods: ['GET'])]
    #[IsGranted('ROLE_STAFF')]
    public function index(Request $request, #[CurrentUser] User $user, StaffWorkspace $workspace, FeedbackRepository $feedback, FeedbackStatistics $statistics, SasUnitRepository $allUnits, #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] FeedbackQuery $query = new FeedbackQuery()): Response
    {
        if (!$workspace->supports($user)) {
            throw $this->createAccessDeniedException();
        }

        $units = $workspace->visibleUnits($user);
        $unitIds = null === $units ? null : array_map(static fn ($unit) => $unit->getId(), $units);
        $choices = $units ?? $allUnits->createQueryBuilder('u')->join('u.directorate', 'd')->orderBy('d.id', \SortDirection::Ascending)->addOrderBy('u.name', \SortDirection::Ascending)->getQuery()->getResult();
        if (0 !== $query->office && null !== $unitIds && !\in_array($query->office, $unitIds, true)) {
            throw $this->createAccessDeniedException('This office is outside your scope.');
        }
        $entries = $feedback->inScope($unitIds, StaffScope::for($user)->campus, $query->office ?: null, $query->fromDate(), $query->toDate());

        return $this->render('vpsas/feedback.html.twig', [
            'stats' => $statistics->calculate($entries),
            'feedbacks' => \array_slice($entries, 0, 100),
            'units' => $choices,
            'query' => $query,
            'questions' => FeedbackQuestion::cases(),
            'scale' => FeedbackQuestion::SCALE,
            'feedbackRoute' => (string) $request->attributes->get('_route', 'staff_feedback'),
        ]);
    }
}
