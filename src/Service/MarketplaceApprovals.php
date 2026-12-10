<?php

namespace App\Service;

use App\Entity\MarketplaceProduct;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** Records the SED Head's decision on a pending listing and tells the seller. */
class MarketplaceApprovals
{
    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly LockFactory $locks,
        private readonly MarketplaceReviewers $reviewers,
        private readonly AppNotifier $notifier,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /** @param string|null $version the listing version the Head reviewed (see versionOf()) */
    public function approve(User $reviewer, MarketplaceProduct $product, ?string $version = null): void
    {
        $this->decide($reviewer, $product, $version, static fn () => $product->approve($reviewer));
        $this->notifier->notify(
            $product->getSeller(),
            'Product approved: '.$product->getName(),
            'Your product listing was approved and is now visible in the Enterprise Marketplace.',
            $this->urls->generate('marketplace_show', ['id' => $product->getId()]),
        );
    }

    public function reject(User $reviewer, MarketplaceProduct $product, string $reason, ?string $version = null): void
    {
        $this->decide($reviewer, $product, $version, static fn () => $product->reject($reviewer, $reason));
        $this->notifier->notify(
            $product->getSeller(),
            'Product rejected: '.$product->getName(),
            'Your product listing was not approved. Reason: '.$product->getRejectionReason()."\nYou can edit the listing and submit it again.",
            $this->urls->generate('marketplace_show', ['id' => $product->getId()]),
        );
    }

    public static function versionOf(MarketplaceProduct $product): string
    {
        return $product->getUpdatedAt()->format('U');
    }

    /** @param callable(): void $decision */
    private function decide(User $reviewer, MarketplaceProduct $product, ?string $version, callable $decision): void
    {
        $this->assertCanReview($reviewer, $product);
        // Same lock as seller edits, so a decision never applies to details the Head has not seen.
        $lock = $this->locks->createLock('marketplace-product-'.$product->getId());
        $lock->acquire(true);
        try {
            if (0 === $this->manager->getRepository(MarketplaceProduct::class)->count(['id' => $product->getId()])) {
                throw new \InvalidArgumentException('This listing is no longer available.');
            }
            $this->manager->refresh($product);
            $this->assertCanReview($reviewer, $product);
            if (!$product->isPending()) {
                throw new \InvalidArgumentException('This listing has already been reviewed.');
            }
            if (null !== $version && $version !== self::versionOf($product)) {
                throw new \InvalidArgumentException('The seller updated this listing while you were reviewing it. Check the latest details and decide again.');
            }
            $decision();
            $this->manager->flush();
        } finally {
            $lock->release();
        }
    }

    private function assertCanReview(User $reviewer, MarketplaceProduct $product): void
    {
        if (!$this->reviewers->isReviewer($reviewer)) {
            throw new AccessDeniedException('Only the Head of Student Enterprise Development can review products.');
        }
        if ($reviewer->getId() === $product->getSeller()->getId()) {
            throw new AccessDeniedException('You cannot review your own product listing.');
        }
    }
}
