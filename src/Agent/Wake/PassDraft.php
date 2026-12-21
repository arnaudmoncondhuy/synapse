<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Wake;

use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\WakeGesture;

/**
 * Ce qu'un passage d'un réveil à deux étages sait de lui-même en avançant : son moment, son tri,
 * le geste choisi, ce que ses mains ont fait. Il devient l'initiative du journal quand il se finit.
 *
 * @internal
 */
final readonly class PassDraft
{
    /**
     * @param list<string> $made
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
    ) {
    }

    public function triaged(bool $worth, string $why, bool $urgent): self
    {
        return new self($this->id, $this->wake, $this->account, $this->at, $this->moment, $this->early, $this->run, $this->seen, $worth, '' === $why ? null : $why, $urgent, $this->gesture, $this->made);
    }

    public function chose(?WakeGesture $gesture): self
    {
        return new self($this->id, $this->wake, $this->account, $this->at, $this->moment, $this->early, $this->run, $this->seen, $this->worth, $this->triage, $this->urgent, $gesture, $this->made);
    }

    /**
     * @param list<string> $made
     */
    public function made(array $made): self
    {
        return new self($this->id, $this->wake, $this->account, $this->at, $this->moment, $this->early, $this->run, $this->seen, $this->worth, $this->triage, $this->urgent, $this->gesture, $made);
    }

    /**
     * Le même passage, qui n'a pas regardé sa situation : il n'en garde pas l'empreinte.
     */
    public function blind(): self
    {
        return new self($this->id, $this->wake, $this->account, $this->at, $this->moment, $this->early, $this->run, null, $this->worth, $this->triage, $this->urgent, $this->gesture, $this->made);
    }

    public function initiative(InitiativeOutcome $outcome, ?string $said = null, ?string $reason = null): Initiative
    {
        return new Initiative(
            $this->id,
            $this->wake,
            $this->account,
            $this->at,
            $outcome,
            $said,
            null === $reason || '' === trim($reason) ? null : mb_substr(trim($reason), 0, Initiative::REASON_LENGTH),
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
}
