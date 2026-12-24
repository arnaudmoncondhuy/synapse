<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\KeepsWords;
use ArnaudMoncondhuy\Synapse\KeptWord;
use ArnaudMoncondhuy\Synapse\LendsHands;
use ArnaudMoncondhuy\Synapse\StagedPurpose;
use ArnaudMoncondhuy\Synapse\TwoStageWake;
use ArnaudMoncondhuy\Synapse\WakeDay;
use ArnaudMoncondhuy\Synapse\WakeGesture;
use ArnaudMoncondhuy\Synapse\WakeHand;
use ArnaudMoncondhuy\Synapse\WakeMoment;
use ArnaudMoncondhuy\Synapse\WakeRules;
use ArnaudMoncondhuy\Synapse\WakeSituation;
use ArnaudMoncondhuy\Synapse\WakeWord;

/**
 * Un réveil à deux étages d'essai, réglé par ses propriétés : ce qu'il regarde, ce qu'il permet, sa
 * journée, ses mains et ses lieux ; il garde ce qu'il remet, ce qu'il retient et ce qui sonne.
 */
final class TestTwoStageWake implements TwoStageWake, LendsHands, KeepsWords
{
    /** @var list<string> */
    public array $lines = ['Le dossier 14 attend la relance du client.'];

    public ?string $held = null;

    public ?string $direct = null;

    public bool $outside = false;

    /** @var list<WakeGesture> */
    public array $gestures = [WakeGesture::Say, WakeGesture::Ask, WakeGesture::Keep];

    /** @var list<WakeHand> */
    public array $hands = [];

    public ?WakeMoment $due = null;

    /** Pourquoi il retient tout ce qu'on lui remet ; nul : il ne retient rien. */
    public ?string $refusing = null;

    /** @var list<string|null> ce que répondent ses prochaines remises, dans l'ordre, avant `refusing` : une raison retient le mot, nul le laisse partir */
    public array $refusals = [];

    public bool $night = false;

    /** @var array<string, string> */
    public array $places = ['Travail' => 'lieu-travail'];

    /** @var array<string, string> pourquoi un mot ne peut pas parler de cette chose, par son identifiant */
    public array $refusedAbout = [];

    /** @var array<string, string> pourquoi un mot gardé tombe, par une chose dont il parle */
    public array $falling = [];

    /** @var list<array{account: string, word: WakeWord, initiative: Initiative}> */
    public array $delivered = [];

    /** @var list<array{account: string, word: WakeWord, initiative: Initiative}> ce qu'il a retenu */
    public array $refused = [];

    /** @var list<array{account: string, words: list<string>}> */
    public array $rung = [];

    /** @var list<string> les étages dont les mots ont été demandés */
    public array $instructed = [];

    /**
     * @param list<string> $accounts
     */
    public function __construct(
        private readonly array $accounts = ['anne'],
        public WakeRules $rules = new WakeRules(),
    ) {
    }

    public function name(): string
    {
        return 'veille';
    }

    public function purpose(): StagedPurpose
    {
        return WatchPurpose::Watch;
    }

    public function accounts(): iterable
    {
        return $this->accounts;
    }

    public function due(string $account, \DateTimeImmutable $now, ?Initiative $last): ?WakeMoment
    {
        return $this->due;
    }

    public function instructions(string $account, string $stage): string
    {
        $this->instructed[] = $stage;

        return 'Tu veilles sur les dossiers de la personne.';
    }

    public function situation(string $account, \DateTimeImmutable $now, WakeMoment $moment): WakeSituation
    {
        return new WakeSituation($this->lines, outside: $this->outside, held: $this->held, direct: $this->direct);
    }

    public function gestures(string $account, \DateTimeImmutable $now): array
    {
        return $this->gestures;
    }

    /**
     * Sa journée du jour demandé va de sept heures à vingt-deux heures : en dehors, c'est sa nuit,
     * comme à toute heure quand `night` le dit.
     */
    public function day(string $account, \DateTimeImmutable $now): WakeDay
    {
        $start = $now->setTime(7, 0);
        $end = $now->setTime(22, 0);

        return new WakeDay($start, $end, $this->night || $now < $start || $now >= $end);
    }

    public function deliver(string $account, WakeWord $word, Initiative $initiative): ?string
    {
        $refusal = [] === $this->refusals ? $this->refusing : array_shift($this->refusals);

        if (null !== $refusal) {
            $this->refused[] = ['account' => $account, 'word' => $word, 'initiative' => $initiative];

            return $refusal;
        }

        $this->delivered[] = ['account' => $account, 'word' => $word, 'initiative' => $initiative];

        return null;
    }

    public function rules(): WakeRules
    {
        return $this->rules;
    }

    public function hands(string $account, \DateTimeImmutable $now): array
    {
        return $this->hands;
    }

    public function telling(string $account, array $done): string
    {
        return implode(' ', $done);
    }

    public function place(string $account, string $name): ?string
    {
        return $this->places[$name] ?? null;
    }

    public function about(string $account, string $id): ?string
    {
        return $this->refusedAbout[$id] ?? null;
    }

    public function falls(string $account, KeptWord $word, \DateTimeImmutable $now): ?string
    {
        return array_values(array_intersect_key($this->falling, array_flip($word->about)))[0] ?? null;
    }

    /**
     * Les mots qui ont sonné ensemble la dernière fois.
     *
     * @return list<string>
     */
    public function rungLast(): array
    {
        return [] === $this->rung ? [] : $this->rung[array_key_last($this->rung)]['words'];
    }

    public function ring(string $account, array $words): void
    {
        $this->rung[] = ['account' => $account, 'words' => array_map(static fn (KeptWord $word): string => $word->text, $words)];
    }
}
