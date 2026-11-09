<?php

namespace App\Entity;

use App\Enum\DocumentType;
use App\Enum\RequestStatus;
use App\Repository\DocumentRequestRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: DocumentRequestRepository::class)]
class DocumentRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32, unique: true)]
    private string $referenceCode = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $student;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private SasUnit $unit;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Campus $campus;

    #[ORM\Column(enumType: DocumentType::class)]
    private DocumentType $documentType = DocumentType::GoodMoral;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $customDocumentType = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    private string $purpose = '';

    #[ORM\Column(enumType: RequestStatus::class)]
    private RequestStatus $status = RequestStatus::Submitted;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $releasedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReferenceCode(): string
    {
        return $this->referenceCode;
    }

    public function setReferenceCode(string $referenceCode): static
    {
        $this->referenceCode = $referenceCode;

        return $this;
    }

    public function getStudent(): User
    {
        return $this->student;
    }

    public function setStudent(User $student): static
    {
        $this->student = $student;

        return $this;
    }

    public function getUnit(): SasUnit
    {
        return $this->unit;
    }

    public function setUnit(SasUnit $unit): static
    {
        $this->unit = $unit;

        return $this;
    }

    public function getCampus(): Campus
    {
        return $this->campus;
    }

    public function setCampus(Campus $campus): static
    {
        $this->campus = $campus;

        return $this;
    }

    public function getDocumentType(): DocumentType
    {
        return $this->documentType;
    }

    public function setDocumentType(DocumentType $documentType): static
    {
        $this->documentType = $documentType;
        $this->customDocumentType = null;

        return $this;
    }

    #[Assert\NotBlank(message: 'Enter a document type or choose a suggestion.')]
    #[Assert\Length(max: 255)]
    public function getDocumentTypeName(): string
    {
        return DocumentType::Other === $this->documentType ? ($this->customDocumentType ?? '') : $this->documentType->label();
    }

    public function setDocumentTypeName(string $documentTypeName): static
    {
        $documentTypeName = trim($documentTypeName);
        foreach (DocumentType::cases() as $type) {
            if (DocumentType::Other !== $type && ($type->value === $documentTypeName || 0 === strcasecmp($type->label(), $documentTypeName))) {
                return $this->setDocumentType($type);
            }
        }

        $this->documentType = DocumentType::Other;
        $this->customDocumentType = $documentTypeName;

        return $this;
    }

    public function getPurpose(): string
    {
        return $this->purpose;
    }

    public function setPurpose(string $purpose): static
    {
        $this->purpose = $purpose;

        return $this;
    }

    public function getStatus(): RequestStatus
    {
        return $this->status;
    }

    public function setStatus(RequestStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getReleasedAt(): ?\DateTimeImmutable
    {
        return $this->releasedAt;
    }

    public function setReleasedAt(?\DateTimeImmutable $releasedAt): static
    {
        $this->releasedAt = $releasedAt;

        return $this;
    }
}
