<?php

namespace App\Entity;

use App\Enum\MarketplaceCategory;
use App\Enum\MarketplaceProductStatus;
use App\Repository\MarketplaceProductRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: MarketplaceProductRepository::class)]
#[ORM\Index(name: 'marketplace_newest_idx', columns: ['created_at', 'id'])]
#[ORM\Index(name: 'marketplace_category_idx', columns: ['category'])]
#[ORM\Index(name: 'marketplace_status_idx', columns: ['status', 'created_at'])]
class MarketplaceProduct
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $seller;

    #[ORM\Column(length: 160)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 160)]
    private string $name = '';

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 10000)]
    private string $description = '';

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/D', message: 'Enter a price from 0 to 99,999,999.99 with at most two decimal places.')]
    private string $price = '';

    #[ORM\Column(length: 40, enumType: MarketplaceCategory::class)]
    #[Assert\NotNull(message: 'Choose a product category.')]
    private ?MarketplaceCategory $category = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $images = [];

    // New listings stay out of public views until the Head of Student Enterprise Development approves them.
    #[ORM\Column(length: 20, enumType: MarketplaceProductStatus::class)]
    private MarketplaceProductStatus $status = MarketplaceProductStatus::Pending;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $rejectionReason = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $reviewedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $reviewedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(User $seller)
    {
        $this->seller = $seller;
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSeller(): User
    {
        return $this->seller;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = trim($name);

        return $this;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setDescription(string $description): static
    {
        $this->description = trim($description);

        return $this;
    }

    public function getPrice(): string
    {
        return $this->price;
    }

    public function setPrice(string $price): static
    {
        $this->price = trim($price);

        return $this;
    }

    public function getCategory(): ?MarketplaceCategory
    {
        return $this->category;
    }

    public function setCategory(MarketplaceCategory|string|null $category): static
    {
        $this->category = is_string($category) ? MarketplaceCategory::from($category) : $category;

        return $this;
    }

    /** @return list<string> */
    public function getImages(): array
    {
        return $this->images;
    }

    /** @param list<string> $images */
    public function setImages(array $images): static
    {
        $this->images = array_values($images);

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getStatus(): MarketplaceProductStatus
    {
        return $this->status;
    }

    public function isApproved(): bool
    {
        return MarketplaceProductStatus::Approved === $this->status;
    }

    public function isPending(): bool
    {
        return MarketplaceProductStatus::Pending === $this->status;
    }

    public function getRejectionReason(): ?string
    {
        return $this->rejectionReason;
    }

    public function getReviewedBy(): ?User
    {
        return $this->reviewedBy;
    }

    public function getReviewedAt(): ?\DateTimeImmutable
    {
        return $this->reviewedAt;
    }

    /** Sends the listing (back) to the approval queue, hiding it from public views. */
    public function submitForReview(): void
    {
        $this->status = MarketplaceProductStatus::Pending;
        $this->rejectionReason = null;
        $this->reviewedBy = null;
        $this->reviewedAt = null;
    }

    public function approve(User $reviewer): void
    {
        $this->review($reviewer, MarketplaceProductStatus::Approved, null);
    }

    public function reject(User $reviewer, string $reason): void
    {
        $reason = trim($reason);
        if ('' === $reason) {
            throw new \InvalidArgumentException('Provide a reason for rejecting this product.');
        }
        $this->review($reviewer, MarketplaceProductStatus::Rejected, $reason);
    }

    /** Restores the review state captured before a failed save. */
    public function restoreReviewFrom(self $snapshot): void
    {
        $this->status = $snapshot->status;
        $this->rejectionReason = $snapshot->rejectionReason;
        $this->reviewedBy = $snapshot->reviewedBy;
        $this->reviewedAt = $snapshot->reviewedAt;
    }

    private function review(User $reviewer, MarketplaceProductStatus $status, ?string $reason): void
    {
        $this->status = $status;
        $this->rejectionReason = $reason;
        $this->reviewedBy = $reviewer;
        $this->reviewedAt = new \DateTimeImmutable();
    }
}
