<?php

namespace App\Controller;

use App\Entity\MarketplaceProduct;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class MarketplaceContactController extends AbstractController
{
    #[Route('/marketplace/{id}/contact', name: 'marketplace_contact', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function contact(MarketplaceProduct $product, Request $request, #[CurrentUser] User $user): Response
    {
        if (!$this->isCsrfTokenValid('marketplace-contact-'.$product->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid contact request.');
        }
        if (!$product->isApproved()) {
            throw $this->createNotFoundException('Product not found.');
        }
        if ($product->getSeller()->getId() === $user->getId()) {
            throw $this->createAccessDeniedException('You cannot contact yourself about your own listing.');
        }

        return $this->redirectToRoute('vpsas_chat_thread', ['id' => $product->getSeller()->getId(), 'product' => $product->getId()], Response::HTTP_SEE_OTHER);
    }
}
