<?php

namespace App\Service;

use App\Entity\Feedback;
use App\Enum\FeedbackQuestion;

/**
 * Calculates the satisfaction statistics of a set of feedback: overall score, distribution of scores, the average of
 * each question, and the same per office. A response's score is the average of its answers (older feedback has a
 * single rating, which counts for the overall score but not for the individual questions).
 */
class FeedbackStatistics
{
    /**
     * @param iterable<Feedback> $feedback
     *
     * @return array{
     *     responses: int, average: ?float, rating: string, distribution: array<int, int>,
     *     respondents: array{student: int, employee: int},
     *     questions: list<array{question: FeedbackQuestion, average: ?float, rating: string, answers: int}>,
     *     offices: list<array{unit: \App\Entity\SasUnit, responses: int, average: ?float, rating: string, questions: array<string, ?float>}>
     * }
     */
    public function calculate(iterable $feedback): array
    {
        $all = ['scores' => [], 'answers' => []];
        $offices = [];
        $distribution = array_fill_keys([5, 4, 3, 2, 1], 0);
        $respondents = ['student' => 0, 'employee' => 0];
        foreach ($feedback as $entry) {
            $score = $entry->getScore();
            if (null === $score) {
                continue;
            }
            $unitId = $entry->getUnit()->getId();
            $offices[$unitId] ??= ['unit' => $entry->getUnit(), 'scores' => [], 'answers' => []];
            $all['scores'][] = $score;
            $offices[$unitId]['scores'][] = $score;
            ++$distribution[max(1, min(5, (int) round($score)))];
            ++$respondents['employee' === $entry->getRespondentType() ? 'employee' : 'student'];
            foreach (FeedbackQuestion::cases() as $question) {
                if (null !== $answer = $entry->getAnswer($question)) {
                    $all['answers'][$question->value][] = $answer;
                    $offices[$unitId]['answers'][$question->value][] = $answer;
                }
            }
        }

        $average = self::average($all['scores']);
        $officeRows = [];
        foreach ($offices as $office) {
            $officeAverage = self::average($office['scores']);
            $officeRows[] = [
                'unit' => $office['unit'],
                'responses' => \count($office['scores']),
                'average' => $officeAverage,
                'rating' => FeedbackQuestion::adjectival($officeAverage),
                'questions' => array_combine(
                    array_map(static fn (FeedbackQuestion $q) => $q->value, FeedbackQuestion::cases()),
                    array_map(static fn (FeedbackQuestion $q) => self::average($office['answers'][$q->value] ?? []), FeedbackQuestion::cases()),
                ),
            ];
        }
        // Best rated first; offices with more responses first when tied.
        usort($officeRows, static fn (array $a, array $b): int => [$b['average'], $b['responses']] <=> [$a['average'], $a['responses']]);

        return [
            'responses' => \count($all['scores']),
            'average' => $average,
            'rating' => FeedbackQuestion::adjectival($average),
            'distribution' => $distribution,
            'respondents' => $respondents,
            'questions' => array_map(static function (FeedbackQuestion $question) use ($all): array {
                $average = self::average($all['answers'][$question->value] ?? []);

                return ['question' => $question, 'average' => $average, 'rating' => FeedbackQuestion::adjectival($average), 'answers' => \count($all['answers'][$question->value] ?? [])];
            }, FeedbackQuestion::cases()),
            'offices' => $officeRows,
        ];
    }

    /** @param list<int|float> $values */
    private static function average(array $values): ?float
    {
        return [] === $values ? null : round(array_sum($values) / \count($values), 2);
    }
}
