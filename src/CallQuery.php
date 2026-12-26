<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les appels qu'on cherche dans le journal : ce que chaque critère non nul doit retenir.
 *
 * `since` compte le moment qu'il nomme, `until` l'écarte : une journée va de son minuit au
 * minuit suivant. `unsuccessful` ne retient que les appels qui n'ont pas abouti, quelle qu'en soit
 * la façon ({@see Outcome}).
 */
final readonly class CallQuery
{
    public function __construct(
        public ?string $purpose = null,
        public ?Outcome $outcome = null,
        public ?\DateTimeImmutable $since = null,
        public ?\DateTimeImmutable $until = null,
        public ?string $run = null,
        public ?string $model = null,
        public ?string $account = null,
        public ?string $stage = null,
        public bool $unsuccessful = false,
    ) {
    }

    public function matches(CallRecord $record): bool
    {
        return (null === $this->purpose || $record->purpose === $this->purpose)
            && (null === $this->outcome || $record->outcome === $this->outcome)
            && (!$this->unsuccessful || Outcome::Answered !== $record->outcome)
            && (null === $this->since || $record->startedAt >= $this->since)
            && (null === $this->until || $record->startedAt < $this->until)
            && (null === $this->run || $record->run === $this->run)
            && (null === $this->model || $record->model === $this->model)
            && (null === $this->account || $record->account === $this->account)
            && (null === $this->stage || $record->stage === $this->stage);
    }
}
