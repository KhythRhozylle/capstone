<?php

namespace App\Controller;

use App\Dto\MarketplaceQuery;
use App\Entity\MarketplaceProduct;
use App\Entity\User;
use App\Enum\MarketplaceCategory;
use App\Form\MarketplaceProductType;
use App\Repository\MarketplaceProductRepository;
use App\Service\MarketplaceImageStorage;
use App\Service\MarketplaceListings;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class MarketplaceController extends AbstractController
{
    public function __construct(private readonly MarketplaceListings $listings, private readonly LoggerInterface $logger)
    {
    }

    #[Route('/marketplace', name: 'marketplace_index', methods: ['GET'])]
    public function index(MarketplaceProductRepository $products, #[MapQueryString(validationFailedStatusCode: 422)] MarketplaceQuery $query = new MarketplaceQuery()): Response
    {
        $results = $products->search($query);

        return $this->render('marketplace/index.html.twig', [...$results,
            'categories' => MarketplaceCategory::cases(),
            'filters' => ['q' => $query->q, 'category' => $query->category, 'minPrice' => $query->minPrice, 'maxPrice' => $query->maxPrice],
        ], $this->privateResponse());
    }

    #[Route('/marketplace/new', name: 'marketplace_new', methods: ['GET', 'POST'])]
    public function create(Request $request, #[CurrentUser] User $user): Response
    {
        return $this->listingForm($request, new MarketplaceProduct($user), $user);
    }

    #[Route('/marketplace/{id}', name: 'marketplace_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('MARKETPLACE_VIEW', subject: 'product', message: 'Product not found.', statusCode: 404)]
    public function show(MarketplaceProduct $product): Response
    {
        return $this->render('marketplace/show.html.twig', ['product' => $product], $this->privateResponse());
    }

    #[Route('/marketplace/{id}/edit', name: 'marketplace_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[IsGranted('MARKETPLACE_MANAGE', subject: 'product')]
    public function edit(Request $request, MarketplaceProduct $product, #[CurrentUser] User $user): Response
    {
        return $this->listingForm($request, $product, $user);
    }

    #[Route('/marketplace/{id}/delete', name: 'marketplace_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('MARKETPLACE_MANAGE', subject: 'product')]
    public function delete(Request $request, MarketplaceProduct $product, #[CurrentUser] User $user): Response
    {
        if (!$this->isCsrfTokenValid('marketplace-delete-'.$product->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid delete request.');
        }
        try {
            $this->listings->delete($user, $product);
            $this->addFlash('success', 'Your product listing has been deleted.');
        } catch (\InvalidArgumentException $error) {
            $this->addFlash('error', $error->getMessage());
        } catch (DatabaseException $error) {
            $this->logger->error('A marketplace listing could not be deleted.', ['exception' => $error]);
            $this->addFlash('error', 'The listing could not be deleted. Please try again.');
        }

        return $this->redirectToRoute('marketplace_index', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/marketplace/sellers/{id}', name: 'marketplace_seller', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function seller(User $seller, MarketplaceProductRepository $products, #[CurrentUser] User $user): Response
    {
        // Sellers also see their pending and rejected listings, with their approval status.
        $own = $seller->getId() === $user->getId();

        return $this->render('marketplace/seller.html.twig', ['seller' => $seller, 'products' => $products->findBySeller($seller, $own)], $this->privateResponse());
    }

    #[Route('/marketplace/{id}/images/{filename}', name: 'marketplace_image', requirements: ['id' => '\d+', 'filename' => '[a-f0-9]{32}\.(?:jpg|png|webp)'], methods: ['GET'])]
    #[IsGranted('MARKETPLACE_VIEW', subject: 'product', message: 'Product photo not found.', statusCode: 404)]
    public function image(MarketplaceProduct $product, string $filename, MarketplaceImageStorage $images): BinaryFileResponse
    {
        if (!in_array($filename, $product->getImages(), true) || !is_file($images->path($filename))) {
            throw $this->createNotFoundException('Product photo not found.');
        }
        $type = match (pathinfo($filename, PATHINFO_EXTENSION)) {
            'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        };
        $response = $this->file($images->path($filename), $filename, ResponseHeaderBag::DISPOSITION_INLINE);
        $response->headers->set('Content-Type', $type);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function listingForm(Request $request, MarketplaceProduct $product, User $user): Response
    {
        $new = null === $product->getId();
        // Invalid requests must not modify the managed listing or its existing image references.
        $details = clone $product;
        $form = $this->createForm(MarketplaceProductType::class, $details, [
            'action' => $new ? $this->generateUrl('marketplace_new') : $this->generateUrl('marketplace_edit', ['id' => $product->getId()]),
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->listings->save($user, $product, $details, $form->get('images')->getData() ?? [], $form->has('removeImages') ? $form->get('removeImages')->getData() : []);
                $this->addFlash('success', $new
                    ? 'Your product listing was submitted for approval. It will appear in the marketplace once the Head of Student Enterprise Development approves it.'
                    : 'Your product listing was updated and sent for approval again. It is hidden from the marketplace until it is approved.');

                return $this->redirectToRoute('marketplace_show', ['id' => $product->getId()], Response::HTTP_SEE_OTHER);
            } catch (FileException|\InvalidArgumentException $error) {
                $form->addError(new FormError($error instanceof FileException ? 'The photos could not be saved. Please select them again and retry.' : $error->getMessage()));
            } catch (DatabaseException $error) {
                $this->logger->error('A marketplace listing could not be saved.', ['exception' => $error]);
                $form->addError(new FormError('The listing could not be saved. Please try again.'));
            }
        }

        return $this->render('marketplace/form.html.twig', ['product' => $details, 'form' => $form->createView()], $this->privateResponse($form->isSubmitted() ? 422 : 200));
    }

    private function privateResponse(int $status = 200): Response
    {
        return new Response(status: $status, headers: ['Cache-Control' => 'private, no-store']);
    }
}

