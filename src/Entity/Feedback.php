<?php

namespace App\Entity;

use App\Enum\FeedbackKind;
use App\Enum\FeedbackQuestion;
use App\Repository\FeedbackRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Feedback from a student or a university employee outside SAS about an SAS office: about a finished appointment or
 * request, or about the office's service in general. Each satisfaction question is rated 1 to 5; the score is the
 * average of the answers and `rating` its rounded value (older feedback has only the single rating).
 */
#[ORM\Entity(repositoryClass: FeedbackRepository::class)]
#[ORM\Index(name: 'feedback_unit_time', columns: ['unit_id', 'created_at'])]
class Feedback
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $student;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private SasUnit $unit;

    #[ORM\Column(enumType: FeedbackKind::class)]
    private FeedbackKind $kind;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?Appointment $appointment = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?ServiceRequest $serviceRequest = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?DocumentRequest $documentRequest = null;

    #[ORM\Column(type: Types::SMALLINT)]
    #[Assert\NotBlank(message: 'Please choose a rating from 1 to 5.')]
    #[Assert\Range(min: 1, max: 5, notInRangeMessage: 'Please choose a rating from 1 to 5.')]
    private ?int $rating = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 1000)]
    private ?string $comment = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @var array<string, int>|null question key => rating from 1 to 5 */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $answers = null;

    /** Average of the answers, from 1.00 to 5.00. */
    #[ORM\Column(nullable: true)]
    private ?float $score = null;

    /** "student" or "employee" (university staff outside SAS), as the respondent was when answering. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $respondentType = null;

    /** The sender chose to hide their name from the office; only "Anonymous" is shown. */
    #[ORM\Column(options: ['default' => false])]
    private bool $anonymous = false;

    public function isAnonymous(): bool
    {
        return $this->anonymous;
    }

    public function setAnonymous(bool $anonymous): static
    {
        $this->anonymous = $anonymous;

        return $this;
    }

    /** The name the office sees: the sender's, or "Anonymous" when they chose to hide it. */
    public function getRespondentName(): string
    {
        return $this->anonymous ? 'Anonymous' : ($this->student->getFullName() ?: $this->student->getEmail());
    }

    public function __construct(User $student, SasUnit $unit, FeedbackKind $kind)
    {
        $this->student = $student;
        $this->unit = $unit;
        $this->kind = $kind;
        $this->createdAt = new \DateTimeImmutable();
        $this->respondentType = $student->isEmployee() ? 'employee' : 'student';
    }

    /** Feedback about an office's service, not tied to one appointment or request. */
    public static function general(User $respondent, SasUnit $unit): self
    {
        return new self($respondent, $unit, FeedbackKind::General);
    }

    /** @return array<string, int|null> every question, with its answer when given */
    public function getAnswers(): array
    {
        $answers = [];
        foreach (FeedbackQuestion::cases() as $question) {
            $answers[$question->value] = $this->answers[$question->value] ?? null;
        }

        return $answers;
    }

    /**
     * Sets the answers and calculates the score (their average) and the overall rating (the score rounded).
     *
     * @param array<string, int|string|null> $answers
     */
    public function setAnswers(array $answers): static
    {
        $clean = [];
        foreach (FeedbackQuestion::cases() as $question) {
            $value = $answers[$question->value] ?? null;
            if (null !== $value && '' !== $value && (int) $value >= 1 && (int) $value <= 5) {
                $clean[$question->value] = (int) $value;
            }
        }
        $this->answers = $clean;
        // Only a complete set of answers gives a score; otherwise validation asks for the missing ones.
        $complete = \count($clean) === \count(FeedbackQuestion::cases());
        $this->score = $complete ? round(array_sum($clean) / \count($clean), 2) : null;
        $this->rating = $complete ? (int) round($this->score) : null;

        return $this;
    }

    public function getAnswer(FeedbackQuestion $question): ?int
    {
        return $this->answers[$question->value] ?? null;
    }

    public function hasAnswers(): bool
    {
        return [] !== ($this->answers ?? []);
    }

    /** The response's overall score: the average of its answers, or the single rating of older feedback. */
    public function getScore(): ?float
    {
        return $this->score ?? (null === $this->rating ? null : (float) $this->rating);
    }

    public function getRespondentType(): string
    {
        return $this->respondentType ?? 'student';
    }

    public function getRespondentLabel(): string
    {
        return 'employee' === $this->getRespondentType() ? 'University staff' : 'Student';
    }

    public static function forSubject(User $student, Appointment|ServiceRequest|DocumentRequest $subject): self
    {
        $feedback = match (true) {
            $subject instanceof Appointment => new self($student, $subject->getUnit(), FeedbackKind::Appointment),
            $subject instanceof ServiceRequest => new self($student, $subject->getUnit(), FeedbackKind::Service),
            $subject instanceof DocumentRequest => new self($student, $subject->getUnit(), FeedbackKind::Document),
        };
        match (true) {
            $subject instanceof Appointment => $feedback->appointment = $subject,
            $subject instanceof ServiceRequest => $feedback->serviceRequest = $subject,
            $subject instanceof DocumentRequest => $feedback->documentRequest = $subject,
        };

        return $feedback;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStudent(): User
    {
        return $this->student;
    }

    public function getUnit(): SasUnit
    {
        return $this->unit;
    }

    public function getKind(): FeedbackKind
    {
        return $this->kind;
    }

    public function getRating(): ?int
    {
        return $this->rating;
    }

    public function setRating(?int $rating): static
    {
        $this->rating = $rating;

        return $this;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function setComment(?string $comment): static
    {
        $this->comment = null !== $comment && '' !== trim($comment) ? trim($comment) : null;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
