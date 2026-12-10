<?php

namespace App\Controller;

use App\Dto\MarketplaceReviewQuery;
use App\Entity\MarketplaceProduct;
use App\Entity\User;
use App\Enum\MarketplaceProductStatus;
use App\Form\MarketplaceRejectionType;
use App\Repository\MarketplaceProductRepository;
use App\Service\MarketplaceApprovals;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Product Approval section of the Head of Student Enterprise Development's workspace. */
#[Route('/staff/marketplace-approvals')]
#[IsGranted('MARKETPLACE_REVIEWER')]
class MarketplaceReviewController extends AbstractController
{
    public function __construct(private readonly MarketplaceApprovals $approvals, private readonly LoggerInterface $logger)
    {
    }

    #[Route('', name: 'marketplace_review_index', methods: ['GET'])]
    public function index(MarketplaceProductRepository $products, #[MapQueryString(validationFailedStatusCode: 422)] MarketplaceReviewQuery $query = new MarketplaceReviewQuery()): Response
    {
        $status = MarketplaceProductStatus::from($query->status);

        return $this->render('staff/marketplace_reviews/index.html.twig', [
            ...$products->findForReview($status, $query->page),
            'status' => $status,
            'statuses' => MarketplaceProductStatus::cases(),
            'counts' => $products->countByStatus(),
        ], $this->privateResponse());
    }

    #[Route('/{id}', name: 'marketplace_review_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(MarketplaceProduct $product): Response
    {
        return $this->renderReview($product, $this->rejectionForm($product));
    }

    #[Route('/{id}/approve', name: 'marketplace_review_approve', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('MARKETPLACE_REVIEW', subject: 'product')]
    public function approve(Request $request, MarketplaceProduct $product, #[CurrentUser] User $user): Response
    {
        if (!$this->isCsrfTokenValid('marketplace-approve-'.$product->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid approval request.');
        }
        try {
            $this->approvals->approve($user, $product, $request->getPayload()->getString('version'));
            $this->addFlash('success', '“'.$product->getName().'” was approved and is now visible in the marketplace.');

            return $this->redirectToRoute('marketplace_review_index', status: Response::HTTP_SEE_OTHER);
        } catch (\InvalidArgumentException $error) {
            $this->addFlash('error', $error->getMessage());
        } catch (DatabaseException $error) {
            $this->logger->error('A marketplace listing could not be approved.', ['exception' => $error]);
            $this->addFlash('error', 'The decision could not be saved. Please try again.');
        }

        return $this->redirectToRoute('marketplace_review_show', ['id' => $product->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/reject', name: 'marketplace_review_reject', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('MARKETPLACE_REVIEW', subject: 'product')]
    public function reject(Request $request, MarketplaceProduct $product, #[CurrentUser] User $user): Response
    {
        $form = $this->rejectionForm($product);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->approvals->reject($user, $product, $form->get('reason')->getData(), (string) $form->get('version')->getData());
                $this->addFlash('success', '“'.$product->getName().'” was rejected. The seller has been notified.');

                return $this->redirectToRoute('marketplace_review_index', status: Response::HTTP_SEE_OTHER);
            } catch (\InvalidArgumentException $error) {
                $form->addError(new FormError($error->getMessage()));
            } catch (DatabaseException $error) {
                $this->logger->error('A marketplace listing could not be rejected.', ['exception' => $error]);
                $form->addError(new FormError('The decision could not be saved. Please try again.'));
            }
        }

        return $this->renderReview($product, $form, 422);
    }

    private function rejectionForm(MarketplaceProduct $product): FormInterface
    {
        return $this->createForm(MarketplaceRejectionType::class, ['version' => MarketplaceApprovals::versionOf($product)], [
            'action' => $this->generateUrl('marketplace_review_reject', ['id' => $product->getId()]),
        ]);
    }

    private function renderReview(MarketplaceProduct $product, FormInterface $rejection, int $status = 200): Response
    {
        return $this->render('staff/marketplace_reviews/show.html.twig', [
            'product' => $product,
            'version' => MarketplaceApprovals::versionOf($product),
            'rejection' => $rejection->createView(),
        ], $this->privateResponse($status));
    }

    private function privateResponse(int $status = 200): Response
    {
        return new Response(status: $status, headers: ['Cache-Control' => 'private, no-store']);
    }
}
