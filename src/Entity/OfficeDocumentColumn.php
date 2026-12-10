<?php

namespace App\Entity;

use App\Repository\OfficeDocumentColumnRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: OfficeDocumentColumnRepository::class)]
#[ORM\UniqueConstraint(name: 'office_document_column_sheet_label', fields: ['sheet', 'label'])]
#[UniqueEntity(fields: ['sheet', 'label'], message: 'This column already exists in this register.')]
class OfficeDocumentColumn
{
    public const TYPE_TEXT = 'text';
    public const TYPE_DROPDOWN = 'dropdown';
    public const TYPE_DATE = 'date';
    public const TYPE_AMOUNT = 'amount';
    public const TYPES = [self::TYPE_TEXT, self::TYPE_DROPDOWN, self::TYPE_DATE, self::TYPE_AMOUNT];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private SasUnit $unit;

    /** Each register tab has its own custom columns. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private OfficeDocumentSheet $sheet;

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    private string $label = '';

    #[ORM\Column(length: 16, options: ['default' => 'text'])]
    #[Assert\Choice(choices: self::TYPES)]
    private string $type = self::TYPE_TEXT;

    /** @var list<string> Dropdown choices; empty for other types. */
    #[ORM\Column]
    private array $options = [];

    /** Header this column sits right of: a built-in field name or "column:<id>". Null for columns created before positions existed. */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $afterKey = null;

    /** Set when the column is deleted; kept so Undo can bring it back with its values. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    public function __construct(OfficeDocumentSheet $sheet)
    {
        $this->sheet = $sheet;
        $this->unit = $sheet->getUnit();
    }

    public function getSheet(): OfficeDocumentSheet
    {
        return $this->sheet;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUnit(): SasUnit
    {
        return $this->unit;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setLabel(string $label): void
    {
        $this->label = $label;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }

    /** @return list<string> */
    public function getOptions(): array
    {
        return $this->options;
    }

    /** @param list<string> $options */
    public function setOptions(array $options): void
    {
        $this->options = self::normalizeOptions($options);
    }

    /**
     * Trims, drops blanks and repeats, and caps the list.
     *
     * @param array<mixed> $options
     *
     * @return list<string>
     */
    public static function normalizeOptions(array $options): array
    {
        $clean = [];
        foreach ($options as $option) {
            if (!is_string($option)) {
                continue;
            }
            $option = mb_substr(trim($option), 0, 80);
            if ('' !== $option && !in_array($option, $clean, true)) {
                $clean[] = $option;
            }
        }

        return array_slice($clean, 0, 50);
    }

    public function getAfterKey(): ?string
    {
        return $this->afterKey;
    }

    public function setAfterKey(?string $afterKey): void
    {
        $this->afterKey = $afterKey;
    }

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?\DateTimeImmutable $deletedAt): void
    {
        $this->deletedAt = $deletedAt;
    }

    public function getKey(): string
    {
        return 'column:'.$this->id;
    }
}
