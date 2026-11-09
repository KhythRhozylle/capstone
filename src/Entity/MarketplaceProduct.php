<?php

namespace App\Entity;

use App\Enum\MarketplaceCategory;
use App\Repository\MarketplaceProductRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: MarketplaceProductRepository::class)]
#[ORM\Index(name: 'marketplace_newest_idx', columns: ['created_at', 'id'])]
#[ORM\Index(name: 'marketplace_category_idx', columns: ['category'])]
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
}
