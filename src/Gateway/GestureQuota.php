<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\ActingAccount;
use ArnaudMoncondhuy\Synapse\GestureMade;
use ArnaudMoncondhuy\Synapse\Gestures;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Combien de fois un geste se fait encore, par personne, d'après les réglages
 * (`ceilings.gestures.<nom>`) : au plus `max` fois sur le jour, ou sur `hours` heures glissantes.
 *
 * Les actions de l'assistant y passent d'elles-mêmes ; une application y fait passer les gestes
 * qu'elle fait sans l'assistant : `allows()` avant, `record()` après, ou `take()` pour les deux.
 * Un geste que les réglages ne bornent pas se fait toujours, et ne se compte pas. Un compte nul
 * prend celui pour lequel l'application agit ({@see ActingAccount}), sinon compte les gestes faits
 * pour personne.
 */
final readonly class GestureQuota
{
    public function __construct(
        private Gestures $gestures,
        private SettingsStore $settings,
        private ClockInterface $clock,
        private ?ActingAccount $acting = null,
    ) {
    }

    /**
     * La limite de ce geste, ou nulle quand les réglages ne le bornent pas.
     *
     * @return array{max: int, hours: ?int}|null
     */
    public function limitOf(string $gesture): ?array
    {
        return $this->settings->current()?->settings()->gestureLimits()[$gesture] ?? null;
    }

    /**
     * Combien de fois ce geste a été fait pour ce compte dans sa fenêtre.
     */
    public function count(string $gesture, ?string $account = null): int
    {
        $limit = $this->limitOf($gesture);

        return null === $limit ? 0 : $this->gestures->countSince($gesture, $this->accountOf($account), $this->since($limit));
    }

    /**
     * Combien de fois ce geste peut encore se faire pour ce compte, ou nul sans limite.
     */
    public function left(string $gesture, ?string $account = null): ?int
    {
        $limit = $this->limitOf($gesture);

        return null === $limit ? null : max(0, $limit['max'] - $this->gestures->countSince($gesture, $this->accountOf($account), $this->since($limit)));
    }

    public function allows(string $gesture, ?string $account = null): bool
    {
        $left = $this->left($gesture, $account);

        return null === $left || $left > 0;
    }

    /**
     * Compte un geste fait ; un geste sans limite ne se compte pas.
     */
    public function record(string $gesture, ?string $account = null): void
    {
        if (null !== $this->limitOf($gesture)) {
            $this->gestures->add(new GestureMade(Uuid::v7()->toRfc4122(), $gesture, $this->accountOf($account), $this->clock->now()));
        }
    }

    /**
     * Compte le geste s'il peut encore se faire, et dit s'il le peut.
     */
    public function take(string $gesture, ?string $account = null): bool
    {
        if (!$this->allows($gesture, $account)) {
            return false;
        }

        $this->record($gesture, $account);

        return true;
    }

    /**
     * Chaque geste borné, avec sa limite et ce qui en est pris dans sa fenêtre, par compte.
     *
     * @return list<array{gesture: string, max: int, hours: ?int, taken: array<string, int>}>
     */
    public function overview(): array
    {
        $rows = [];

        foreach ($this->settings->current()?->settings()->gestureLimits() ?? [] as $gesture => $limit) {
            $rows[] = ['gesture' => $gesture, 'max' => $limit['max'], 'hours' => $limit['hours'], 'taken' => $this->gestures->countsSince($gesture, $this->since($limit))];
        }

        return $rows;
    }

    /**
     * @param array{max: int, hours: ?int} $limit
     */
    private function since(array $limit): \DateTimeImmutable
    {
        $now = $this->clock->now();

        return null === $limit['hours'] ? $now->setTime(0, 0) : $now->modify(\sprintf('-%d hours', $limit['hours']));
    }

    private function accountOf(?string $account): ?string
    {
        $account ??= $this->acting?->actingId();

        return '' === $account ? null : $account;
    }
}
