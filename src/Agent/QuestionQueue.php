<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\Question;
use ArnaudMoncondhuy\Synapse\QuestionClosing;
use ArnaudMoncondhuy\Synapse\QuestionRefused;
use ArnaudMoncondhuy\Synapse\Questions;
use ArnaudMoncondhuy\Synapse\SecretMask;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * La file des questions laissées aux personnes hors de la discussion, que l'application pose
 * elle-même (un réveil, une relecture) ou que l'assistant pose par l'outil leave_question.
 *
 * Une personne n'a qu'un petit nombre de questions ouvertes à la fois, une seule par défaut,
 * remises à plus tard comprises. Une question déjà posée ne se repose pas, même à la ponctuation,
 * aux accents ou à quelques mots près. Une question ne demande jamais un secret : sa réponse
 * repartirait en clair vers l'IA. Ce que pose l'application se compte en plus comme le geste
 * {@see self::GESTURE}, que les réglages bornent par personne (`ceilings.gestures`) : un texte
 * piégé ne remplit pas l'écran de questions. Le texte, les réponses proposées et la raison perdent les
 * signes que la personne ne verrait pas. Une question ouverte trop longtemps expire : elle ne
 * se montre plus, et se ferme à la question suivante ({@see self::expireStale()}).
 */
final readonly class QuestionQueue
{
    public const string GESTURE = 'leave_question';

    public const int OPEN = 1;

    public const int EXPIRE_DAYS = 7;

    /** Les dernières questions relues pour trouver un doublon. */
    private const int COMPARED = 200;

    /** À partir de cette part de lettres en commun, deux questions se lisent pareil. */
    private const float SAME = 85.0;

    /** Les petits mots qui ne changent pas une question. */
    private const array SMALL_WORDS = ['est', 'ce', 'que', 'qu', 'le', 'la', 'les', 'l', 'un', 'une', 'des', 'de', 'du', 'd', 'a', 'au', 'aux', 'et', 'tu', 't', 'il', 'y', 'en', 'vous', 'the', 'is', 'do', 'you'];

    private const array ACCENTS = ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u', 'ÿ' => 'y', 'ñ' => 'n', 'œ' => 'oe', 'æ' => 'ae', '’' => "'"];

    /**
     * @param int $open       les questions ouvertes à la fois, au plus, par personne
     * @param int $expireDays les jours qu'une question reste ouverte sans réponse
     */
    public function __construct(
        private Questions $questions,
        private ClockInterface $clock,
        private ?GestureQuota $quota = null,
        private int $open = self::OPEN,
        private int $expireDays = self::EXPIRE_DAYS,
    ) {
    }

    /**
     * Pourquoi cette question ne se pose pas maintenant, ou rien quand elle se pose.
     *
     * @param list<string> $choices
     * @param bool         $counted vrai pour une question que l'application pose seule, comptée comme un geste
     */
    public function refusal(string $account, string $text, array $choices = [], bool $counted = true): ?string
    {
        $text = trim(Fence::undisguised($text));

        if ('' === $account) {
            return 'Personne n\'est connecté : la question n\'a personne à qui se poser.';
        }

        if ('' === $text || mb_strlen($text) > Question::LENGTH) {
            return \sprintf('Une question tient en une ou deux phrases, de 1 à %d caractères.', Question::LENGTH);
        }

        if (SecretMask::names($text)) {
            return 'Une question ne demande ni code ni mot de passe.';
        }

        $refused = self::choicesRefusal($choices);

        if (null !== $refused) {
            return $refused;
        }

        if (\count($this->questions->open($account)) >= $this->open) {
            return 1 === $this->open
                ? 'Une question attend déjà la réponse de la personne : n\'en pose pas d\'autre.'
                : \sprintf('%d questions attendent déjà la réponse de la personne : n\'en pose pas d\'autre.', $this->open);
        }

        foreach ($this->questions->latest($account, self::COMPARED) as $earlier) {
            if (self::same($earlier->text, $text)) {
                return 'Cette question a déjà été posée.';
            }
        }

        if ($counted && null !== $this->quota && !$this->quota->allows(self::GESTURE, $account)) {
            $limit = $this->quota->limitOf(self::GESTURE);

            return \sprintf('%d questions posées %s : la suivante attendra.', $limit['max'] ?? 0, null === ($limit['hours'] ?? null) ? 'aujourd\'hui' : \sprintf('en %d heures', $limit['hours']));
        }

        return null;
    }

    /**
     * Pose la question.
     *
     * @param list<string> $choices les réponses toutes faites, deux à quatre, ou aucune
     * @param bool         $counted vrai pour une question que l'application pose seule, comptée comme un geste ;
     *                              l'outil leave_question est compté par la boucle de l'assistant
     *
     * @throws QuestionRefused quand elle ne se pose pas maintenant ; le message dit pourquoi
     */
    public function ask(string $account, string $text, array $choices = [], ?string $subject = null, ?string $reason = null, bool $counted = true): Question
    {
        $text = trim(Fence::undisguised($text));
        $reason = trim(Fence::undisguised($reason ?? ''));
        $choices = self::tidyChoices($choices);
        $this->expireStale();
        $refused = $this->refusal($account, $text, $choices, $counted);

        if (null !== $refused) {
            throw new QuestionRefused($refused);
        }

        $question = new Question(
            Uuid::v7()->toRfc4122(),
            $account,
            $text,
            $this->clock->now(),
            $choices,
            null === $subject || '' === $subject ? null : mb_substr($subject, 0, 190),
            '' === $reason ? null : SecretMask::cut(SecretMask::hide($reason), Question::WHY_LENGTH),
        );
        $this->questions->add($question);

        if ($counted) {
            $this->quota?->record(self::GESTURE, $account);
        }

        return $question;
    }

    /**
     * @return list<Question> les questions à montrer à la personne maintenant, de la plus ancienne à la plus récente
     */
    public function shown(string $account): array
    {
        $now = $this->clock->now();
        $oldest = $now->modify(\sprintf('-%d days', $this->expireDays));

        return array_values(array_filter($this->questions->open($account), static fn (Question $question): bool => $question->shownAt($now) && $question->askedAt >= $oldest));
    }

    /**
     * La réponse de la personne à sa question : faux si la question n'est pas la sienne ou déjà fermée.
     */
    public function answer(string $account, string $id, string $answer): bool
    {
        $answer = trim($answer);

        if ('' === $answer || !$this->opensFor($account, $id)) {
            return false;
        }

        return $this->questions->close($id, QuestionClosing::Answered, $this->clock->now(), mb_substr($answer, 0, Question::ANSWER_LENGTH));
    }

    /**
     * Remet la question à plus tard : elle ne se montre plus jusque-là, mais reste ouverte.
     */
    public function postpone(string $account, string $id, \DateTimeImmutable $until): bool
    {
        return $until > $this->clock->now() && $this->opensFor($account, $id) && $this->questions->postpone($id, $until);
    }

    /**
     * La personne écarte la question sans répondre.
     */
    public function dismiss(string $account, string $id): bool
    {
        return $this->opensFor($account, $id) && $this->questions->close($id, QuestionClosing::Dismissed, $this->clock->now());
    }

    /**
     * Celui qui l'a posée retire la question : elle n'a plus lieu d'être, ou une autre la remplace.
     */
    public function withdraw(string $id, string $why, QuestionClosing $as = QuestionClosing::Withdrawn): bool
    {
        if (!\in_array($as, [QuestionClosing::Withdrawn, QuestionClosing::Replaced], true)) {
            throw new \InvalidArgumentException('Une question se retire, ou se remplace.');
        }

        return $this->questions->close($id, $as, $this->clock->now(), why: mb_substr(trim($why), 0, Question::WHY_LENGTH));
    }

    /**
     * Ferme les questions restées ouvertes trop longtemps.
     *
     * @return int combien
     */
    public function expireStale(): int
    {
        $now = $this->clock->now();

        return $this->questions->expire($now->modify(\sprintf('-%d days', $this->expireDays)), $now);
    }

    /**
     * Deux questions qui se lisent pareil : mêmes mots, à la ponctuation, aux accents et aux petits
     * mots près, ou presque toutes les lettres en commun.
     */
    public static function same(string $a, string $b): bool
    {
        [$a, $b] = [self::words($a), self::words($b)];

        if ($a === $b) {
            return true;
        }

        similar_text($a, $b, $percent);

        return $percent >= self::SAME;
    }

    private function opensFor(string $account, string $id): bool
    {
        $question = $this->questions->get($id);

        return null !== $question && $question->account === $account && $question->isOpen();
    }

    private static function words(string $text): string
    {
        $text = strtr(mb_strtolower(trim($text)), self::ACCENTS);
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_values(array_diff($words, self::SMALL_WORDS)));
    }

    /**
     * @param list<string> $choices
     *
     * @return list<string>
     */
    private static function tidyChoices(array $choices): array
    {
        $kept = [];

        foreach ($choices as $choice) {
            $choice = trim((string) preg_replace('/\s+/u', ' ', Fence::undisguised($choice)));

            if ('' !== $choice && !\in_array(mb_strtolower($choice), array_map(mb_strtolower(...), $kept), true)) {
                $kept[] = $choice;
            }
        }

        return $kept;
    }

    /**
     * @param list<string> $choices
     */
    private static function choicesRefusal(array $choices): ?string
    {
        $choices = self::tidyChoices($choices);

        if (1 === \count($choices) || \count($choices) > Question::CHOICES) {
            return \sprintf('Une question propose de 2 à %d réponses toutes faites, ou aucune.', Question::CHOICES);
        }

        foreach ($choices as $choice) {
            if (mb_strlen($choice) > Question::CHOICE_LENGTH) {
                return \sprintf('Une réponse toute faite tient en %d caractères au plus.', Question::CHOICE_LENGTH);
            }

            if (SecretMask::names($choice)) {
                return 'Une réponse toute faite ne demande ni code ni mot de passe.';
            }
        }

        return null;
    }
}
