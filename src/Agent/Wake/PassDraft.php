<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Wake;

use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\WakeGesture;

/**
 * Ce qu'un passage d'un réveil à deux étages sait de lui-même en avançant : son moment, son tri,
 * le geste choisi, ce que ses mains ont fait, et ce que l'application a retenu d'un premier mot.
 * Il devient l'initiative du journal quand il se finit.
 *
 * @internal
 */
final readonly class PassDraft
{
    /**
     * @param list<string> $made
     * @param string|null  $held pourquoi l'application a retenu le premier mot de la réflexion, quand elle décide une seconde fois
     */
    public function __construct(
        public string $id,
        public string $wake,
        public string $account,
        public \DateTimeImmutable $at,
        public string $moment,
        public bool $early,
        public string $run,
        public ?string $seen,
        public ?bool $worth = null,
        public ?string $triage = null,
        public ?bool $urgent = null,
        public ?WakeGesture $gesture = null,
        public array $made = [],
        public ?string $held = null,
    ) {
    }

    public function triaged(bool $worth, string $why): self
    {
        return new self($this->id, $this->wake, $this->account, $this->at, $this->moment, $this->early, $this->run, $this->seen, $worth, '' === $why ? null : $why, $this->urgent, $this->gesture, $this->made, $this->held);
    }

    public function chose(?WakeGesture $gesture): self
    {
        return new self($this->id, $this->wake, $this->account, $this->at, $this->moment, $this->early, $this->run, $this->seen, $this->worth, $this->triage, $this->urgent, $gesture, $this->made, $this->held);
    }

    /**
     * @param list<string> $made
     */
    public function made(array $made): self
    {
        return new self($this->id, $this->wake, $this->account, $this->at, $this->moment, $this->early, $this->run, $this->seen, $this->worth, $this->triage, $this->urgent, $this->gesture, $made, $this->held);
    }

    /**
     * Le même passage, qui n'a pas regardé sa situation : il n'en garde pas l'empreinte.
     */
    public function blind(): self
    {
        return new self($this->id, $this->wake, $this->account, $this->at, $this->moment, $this->early, $this->run, null, $this->worth, $this->triage, $this->urgent, $this->gesture, $this->made, $this->held);
    }

    /**
     * Le même passage, dont l'application a retenu un premier mot pour cette raison.
     */
    public function held(string $refusal): self
    {
        return new self($this->id, $this->wake, $this->account, $this->at, $this->moment, $this->early, $this->run, $this->seen, $this->worth, $this->triage, $this->urgent, $this->gesture, $this->made, $refusal);
    }

    /**
     * L'initiative du journal : après un premier mot retenu, sa raison le dit d'abord.
     */
    public function initiative(InitiativeOutcome $outcome, ?string $said = null, ?string $reason = null): Initiative
    {
        return $this->entry($outcome, $said, self::joined(null === $this->held ? null : \sprintf(TwoStageWaker::FIRST_HELD, $this->held), $reason));
    }

    /**
     * L'initiative d'un passage que le code retient de parler : ce que l'application a retenu
     * d'abord, ce qui le retient maintenant, puis pourquoi la réflexion voulait parler.
     */
    public function retained(string $refusal, string $why = ''): Initiative
    {
        return $this->entry(InitiativeOutcome::Held, null, TwoStageWaker::HELD.self::joined($this->held, $refusal, $why));
    }

    private function entry(InitiativeOutcome $outcome, ?string $said, string $reason): Initiative
    {
        return new Initiative(
            $this->id,
            $this->wake,
            $this->account,
            $this->at,
            $outcome,
            $said,
            '' === trim($reason) ? null : mb_substr(trim($reason), 0, Initiative::REASON_LENGTH),
            $this->run,
            $this->moment,
            $this->worth,
            null === $this->triage ? null : mb_substr($this->triage, 0, Initiative::REASON_LENGTH),
            $this->urgent,
            $this->gesture,
            $this->seen,
            $this->made,
        );
    }

    private static function joined(?string ...$parts): string
    {
        return implode(' ; ', array_filter(array_map(static fn (?string $part): string => trim((string) $part), $parts), static fn (string $part): bool => '' !== $part));
    }
}
