<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Question;
use ArnaudMoncondhuy\Synapse\QuestionClosing;
use ArnaudMoncondhuy\Synapse\Questions;

/**
 * Les questions laissées aux personnes, en mémoire, pour les tests d'une application.
 */
final class InMemoryQuestions implements Questions
{
    /** @var array<string, Question> */
    private array $questions = [];

    public function add(Question $question): void
    {
        $this->questions[$question->id] = $question;
    }

    public function get(string $id): ?Question
    {
        return $this->questions[$id] ?? null;
    }

    public function open(string $account): array
    {
        $open = array_values(array_filter($this->questions, static fn (Question $question): bool => $question->account === $account && $question->isOpen()));
        usort($open, static fn (Question $a, Question $b): int => [$a->askedAt, $a->id] <=> [$b->askedAt, $b->id]);

        return $open;
    }

    public function latest(string $account, int $limit): array
    {
        $mine = array_values(array_filter($this->questions, static fn (Question $question): bool => $question->account === $account));
        usort($mine, static fn (Question $a, Question $b): int => [$b->askedAt, $b->id] <=> [$a->askedAt, $a->id]);

        return \array_slice($mine, 0, max(1, $limit));
    }

    public function postpone(string $id, \DateTimeImmutable $until): bool
    {
        $question = $this->questions[$id] ?? null;

        if (null === $question || !$question->isOpen()) {
            return false;
        }

        $this->questions[$id] = new Question($question->id, $question->account, $question->text, $question->askedAt, $question->choices, $question->subject, $question->reason, $until);

        return true;
    }

    public function close(string $id, QuestionClosing $as, \DateTimeImmutable $at, ?string $answer = null, ?string $why = null): bool
    {
        $question = $this->questions[$id] ?? null;

        if (null === $question || !$question->isOpen()) {
            return false;
        }

        $this->questions[$id] = new Question($question->id, $question->account, $question->text, $question->askedAt, $question->choices, $question->subject, $question->reason, $question->laterUntil, $answer, $at, $as, $why);

        return true;
    }

    public function expire(\DateTimeImmutable $askedBefore, \DateTimeImmutable $at): int
    {
        $expired = 0;

        foreach ($this->questions as $question) {
            if ($question->isOpen() && $question->askedAt < $askedBefore) {
                $expired += $this->close($question->id, QuestionClosing::Expired, $at) ? 1 : 0;
            }
        }

        return $expired;
    }
}
