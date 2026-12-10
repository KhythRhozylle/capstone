<?php

namespace App\Entity;

use App\Repository\OfficeDocumentSheetRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One tab of an office's document register (like a sheet in a spreadsheet).
 * Every office record and custom column belongs to exactly one sheet.
 */
#[ORM\Entity(repositoryClass: OfficeDocumentSheetRepository::class)]
#[ORM\UniqueConstraint(name: 'office_document_sheet_name', fields: ['unit', 'name'])]
#[UniqueEntity(fields: ['unit', 'name'], message: 'Your office already has a register with this name.', errorPath: 'name')]
class OfficeDocumentSheet
{
    /** Tabs a new office starts with; the office can rename, delete or add to them. */
    public const DEFAULT_NAMES = ['CORRESPONDENCE', 'OIC TRANSACTIONS', 'OFF-CAMPUS / ORGANIZATION RENEWAL', 'PURCHASE REQUEST', 'PURCHASE ORDER', 'CHECKS / LDDAP', 'DV / ORS'];

    /** Holds records made before registers existed, whose category cannot be known. */
    public const UNCATEGORIZED = 'UNCATEGORIZED';

    /** Tab colours an office can pick from, value => name. */
    public const COLORS = ['#DBEAFE' => 'Blue', '#F3E8FF' => 'Purple', '#DCFCE7' => 'Green', '#FEF9C3' => 'Yellow', '#FFEDD5' => 'Orange', '#FCE7F3' => 'Pink', '#E0F2F1' => 'Teal'];
    public const COLOR_VALUES = ['#DBEAFE', '#F3E8FF', '#DCFCE7', '#FEF9C3', '#FFEDD5', '#FCE7F3', '#E0F2F1'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private SasUnit $unit;

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank(message: 'Enter a page name.', normalizer: 'trim')]
    #[Assert\Length(max: 80, maxMessage: 'Page names can be up to {{ limit }} characters.')]
    private string $name;

    #[ORM\Column(options: ['default' => 0])]
    private int $position;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** Optional tab colour, one of COLORS; null for the plain tab. */
    #[ORM\Column(length: 7, nullable: true)]
    private ?string $color = null;

    public function getColor(): ?string
    {
        return $this->color;
    }

    public function setColor(?string $color): void
    {
        $color = null === $color || '' === $color ? null : strtoupper($color);
        if (null !== $color && !isset(self::COLORS[$color])) {
            throw new \InvalidArgumentException('Unknown tab colour.');
        }
        $this->color = $color;
    }

    public function __construct(SasUnit $unit, string $name, int $position = 0)
    {
        $this->unit = $unit;
        $this->setName($name);
        $this->position = $position;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUnit(): SasUnit
    {
        return $this->unit;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        // Collapse runs of whitespace so "PURCHASE  ORDER" and "PURCHASE ORDER" count as the same name.
        $this->name = trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): void
    {
        $this->position = $position;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
