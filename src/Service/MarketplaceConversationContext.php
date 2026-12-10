<?php

namespace App\Service;

use App\Entity\MarketplaceProduct;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class MarketplaceConversationContext
{
    public function __construct(private readonly EntityManagerInterface $manager)
    {
    }

    public function resolve(?int $productId, User $user, ?User $recipient): ?MarketplaceProduct
    {
        if (null === $productId) {
            return null;
        }
        $product = $this->manager->find(MarketplaceProduct::class, $productId);
        if (null === $product) {
            // Existing inquiry notifications must still open after their listing is deleted.
            return null;
        }
        if (null === $recipient || !in_array($product->getSeller()->getId(), [$user->getId(), $recipient->getId()], true)) {
            throw new AccessDeniedHttpException('The product seller must be part of this conversation.');
        }
        if (!$product->isApproved() && $product->getSeller()->getId() !== $user->getId()) {
            // Buyers cannot start inquiries about listings that are not publicly approved.
            return null;
        }

        return $this->hasInquiry($product, $user, $recipient) ? null : $product;
    }

    public function hasInquiry(MarketplaceProduct $product, User $user, User $recipient): bool
    {
        return null !== $this->manager->createQuery('SELECT message.id FROM App\Entity\OfficeMessage message
            WHERE message.marketplaceProduct = :product
            AND ((message.sender = :self AND message.recipient = :other)
                OR (message.sender = :other AND message.recipient = :self))')
            ->setParameter('product', $product)->setParameter('self', $user)->setParameter('other', $recipient)
            ->setMaxResults(1)->getOneOrNullResult();
    }
}
