<?php

namespace App\Service;

use App\Entity\MarketplaceProduct;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class MarketplaceListings
{
    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly MarketplaceImageStorage $images,
        private readonly LockFactory $locks,
        private readonly ValidatorInterface $validator,
        private readonly MarketplaceReviewers $reviewers,
        private readonly AppNotifier $notifier,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @param list<UploadedFile> $uploads
     * @param list<string> $removed
     */
    public function save(User $actor, MarketplaceProduct $product, MarketplaceProduct $details, array $uploads, array $removed = []): MarketplaceProduct
    {
        $this->assertOwner($actor, $product);
        $lock = null === $product->getId() ? null : $this->locks->createLock('marketplace-product-'.$product->getId());
        $lock?->acquire(true);
        $stored = [];
        $previous = clone $product;
        try {
            if (null !== $product->getId()) {
                $this->assertAvailable($product);
                $this->manager->refresh($product);
                $previous = clone $product;
            }
            $this->assertOwner($actor, $product);
            if (count($this->validator->validate($details)) > 0) {
                throw new \InvalidArgumentException('Check the product details and try again.');
            }
            $oldImages = $product->getImages();
            if (array_diff($removed, $oldImages)) {
                throw new \InvalidArgumentException('Choose only photos belonging to this listing.');
            }
            $kept = array_values(array_diff($oldImages, $removed));
            if (count($kept) + count($uploads) < 1 || count($kept) + count($uploads) > 6) {
                throw new \InvalidArgumentException('Your listing must have between 1 and 6 photos.');
            }
            foreach ($uploads as $upload) {
                if (!$upload instanceof UploadedFile) {
                    throw new \InvalidArgumentException('Choose valid product photos.');
                }
                $stored[] = $this->images->store($upload);
            }
            $product->setName($details->getName())->setDescription($details->getDescription())
                ->setPrice($this->normalizePrice($details->getPrice()))->setCategory($details->getCategory())
                ->setImages([...$kept, ...$stored]);
            // Every new or edited listing must be (re)approved before it is public again.
            $product->submitForReview();
            $product->touch();
            $this->manager->persist($product);
            $this->manager->flush();
        } catch (\Throwable $error) {
            foreach ($stored as $filename) {
                $this->images->remove($filename);
            }
            $product->setName($previous->getName())->setDescription($previous->getDescription())
                ->setPrice($previous->getPrice())->setCategory($previous->getCategory())->setImages($previous->getImages());
            $product->restoreReviewFrom($previous);
            throw $error;
        } finally {
            $lock?->release();
        }
        // Keep the old files intact until their database references have been committed.
        foreach ($removed as $filename) {
            $this->images->remove($filename);
        }
        $this->notifyReviewers($actor, $product);

        return $product;
    }

    public function delete(User $actor, MarketplaceProduct $product): void
    {
        $this->assertOwner($actor, $product);
        $lock = $this->locks->createLock('marketplace-product-'.$product->getId());
        $lock->acquire(true);
        try {
            $this->assertAvailable($product);
            $this->manager->refresh($product);
            $this->assertOwner($actor, $product);
            $filenames = $product->getImages();
            $this->manager->remove($product);
            $this->manager->flush();
            foreach ($filenames as $filename) {
                $this->images->remove($filename);
            }
        } finally {
            $lock->release();
        }
    }

    private function notifyReviewers(User $seller, MarketplaceProduct $product): void
    {
        // A Head who sells cannot approve their own listing, so they are not asked to.
        $reviewers = array_filter($this->reviewers->all(), static fn (User $reviewer) => $reviewer->getId() !== $seller->getId());
        if ([] === $reviewers) {
            return;
        }
        $this->notifier->notifyMany(
            $reviewers,
            'Product awaiting approval: '.$product->getName(),
            ($seller->getFullName() ?: 'A marketplace member').' submitted a product listing for review.',
            $this->urls->generate('marketplace_review_show', ['id' => $product->getId()]),
        );
    }

    private function assertAvailable(MarketplaceProduct $product): void
    {
        if (0 === $this->manager->getRepository(MarketplaceProduct::class)->count(['id' => $product->getId()])) {
            throw new \InvalidArgumentException('This listing is no longer available.');
        }
    }

    private function assertOwner(User $actor, MarketplaceProduct $product): void
    {
        if (null === $actor->getId() || $actor->getId() !== $product->getSeller()->getId()) {
            throw new AccessDeniedException('You can manage only your own product listings.');
        }
    }

    private function normalizePrice(string $price): string
    {
        [$whole, $fraction] = array_pad(explode('.', $price, 2), 2, '');

        return $whole.'.'.str_pad($fraction, 2, '0');
    }
}


