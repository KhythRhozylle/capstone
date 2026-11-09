<?php

namespace App\Entity;

use App\Repository\OfficeDocumentStatusRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OfficeDocumentStatusRepository::class)]
class OfficeDocumentStatus
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 40, unique: true)]
    private string $code;

    #[ORM\Column(length: 80)]
    private string $label;

    #[ORM\Column(length: 7)]
    private string $color;

    /** Statuses that mark a document as released require a release date and releaser. */
    #[ORM\Column(options: ['default' => false])]
    private bool $releasing = false;

    public function __construct(string $code, string $label, string $color = '#e2e8f0', bool $releasing = false)
    {
        $this->code = $code;
        $this->label = $label;
        $this->color = $color;
        $this->releasing = $releasing;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function setLabel(string $label): void
    {
        $this->label = $label;
    }

    public function getColor(): string
    {
        return $this->color;
    }

    public function setColor(string $color): void
    {
        $this->color = $color;
    }

    public function isReleasing(): bool
    {
        return $this->releasing;
    }

    /** Readable text colour (dark or white) for the status background. */
    public function getTextColor(): string
    {
        [$r, $g, $b] = sscanf($this->color, '#%02x%02x%02x') ?: [255, 255, 255];

        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 150 ? '#1d2b3a' : '#ffffff';
    }

    public function __toString(): string
    {
        return $this->label;
    }
}
