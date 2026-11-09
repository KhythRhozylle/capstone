<?php

namespace App\Service;

use App\Entity\Notification;
use App\Entity\MarketplaceProduct;
use App\Entity\OfficeMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Lock\LockFactory;

class ChatMessageSender
{
    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly ChatPhotoStorage $photos,
        private readonly ChatFileStorage $files,
        private readonly UrlGeneratorInterface $urls,
        private readonly LockFactory $locks,
        private readonly MarketplaceConversationContext $productContext,
    ) {
    }

    public function send(OfficeMessage $message): void
    {
        if ($message->getSender()->getId() === $message->getRecipient()->getId()) {
            throw new \DomainException('Choose another user to message.');
        }

        $filename = null;
        $attachment = null;
        $product = $message->getMarketplaceProduct();
        $lock = $product ? $this->locks->createLock('marketplace-product-'.$product->getId()) : null;
        $lock?->acquire(true);
        try {
            if ($product && 0 === $this->manager->getRepository(MarketplaceProduct::class)->count(['id' => $product->getId()])) {
                $this->manager->detach($product);
                throw new \DomainException('This listing is no longer available. Continue in general chat instead.');
            }
            if ($product && $this->productContext->hasInquiry($product, $message->getSender(), $message->getRecipient())) {
                $message->clearMarketplaceProduct();
            }
            if ($message->getPhotoUpload()) {
                $filename = $this->photos->store($message->getPhotoUpload());
                $message->setPhotoFilename($filename);
            }
            if ($file = $message->getAttachmentUpload()) {
                $name = $this->files->originalName($file);
                $size = $file->getSize();
                $attachment = $this->files->store($file);
                $message->setAttachment($attachment, $name, $size);
            }
            $this->manager->persist($message);
            $threadParameters = ['id' => $message->getSender()->getId()];

            $this->manager->persist(new Notification($message->getRecipient(), 'New message from '.$message->getSenderName(), $message->getProductName() ? 'Product inquiry: '.$message->getProductName() : 'Open chat to read and reply.', $this->urls->generate('vpsas_chat_thread', $threadParameters)));
            $this->manager->flush();
        } catch (\Throwable $error) {
            if (null !== $filename) {
                $this->photos->remove($filename);
                $message->setPhotoFilename(null);
            }
            if (null !== $attachment) {
                $this->files->remove($attachment);
                $message->setAttachment(null);
            }
            throw $error;
        } finally {
            $lock?->release();
        }
    }
}
