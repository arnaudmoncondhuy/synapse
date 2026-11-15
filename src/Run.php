<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une mise en route d'un agent sur un fil, d'un déclencheur à un état de fin.
 *
 * L'objet est une photo : chaque changement en rend une nouvelle, que le magasin enregistre.
 */
final readonly class Run
{
    /**
     * @param Actor               $actor         au nom de qui le travail agit
     * @param int                 $steps         le nombre d'appels au modèle déjà faits
     * @param int                 $costMicros    la dépense, en millionièmes de dollar
     * @param ?Limit              $limit         le plafond atteint, quand c'est lui qui a arrêté le travail
     * @param ?string             $error         ce qui a mis le travail en panne
     * @param ?\DateTimeImmutable $endedAt       l'heure de l'état de fin, ou celle où le travail s'est mis à
     *                                           attendre une décision
     * @param ?string             $key           la clé sous laquelle l'agent l'a lancé : un même événement n'en lance qu'un
     * @param int                 $recoveries    combien de fois le travail a été repris après la disparition
     *                                           du programme qui le menait
     * @param ?\DateTimeImmutable $waitsUntil    l'heure après laquelle la décision attendue ne viendra plus
     * @param int                 $waitedSeconds le temps passé à attendre des décisions, qui ne compte pas
     *                                           dans la durée du travail
     * @param ?string             $parentId      le travail qui a confié celui-ci à son agent, quand il est délégué
     */
    public function __construct(
        public string $id,
        public string $threadId,
        public string $agent,
        public Actor $actor,
        public RunStatus $status,
        public int $steps,
        public int $costMicros,
        public ?Limit $limit,
        public ?string $error,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $endedAt,
        public ?string $key = null,
        public int $recoveries = 0,
        public ?\DateTimeImmutable $waitsUntil = null,
        public int $waitedSeconds = 0,
        public ?string $parentId = null,
    ) {
    }

    public static function pending(string $id, string $threadId, string $agent, Actor $actor, \DateTimeImmutable $now, ?string $key = null, ?string $parentId = null): self
    {
        return new self($id, $threadId, $agent, $actor, RunStatus::Pending, 0, 0, null, null, $now, null, null, $key, parentId: $parentId);
    }

    /**
     * Le travail pris en charge par un programme : « en cours ».
     *
     * Pris alors qu'il était déjà en cours, il est repris après une disparition, et le compte s'en
     * souvient. Pris alors qu'il attendait une décision, son attente s'ajoute au temps attendu.
     */
    public function started(\DateTimeImmutable $now): self
    {
        $waited = RunStatus::AwaitingApproval === $this->status && null !== $this->endedAt
            ? max(0, $now->getTimestamp() - $this->endedAt->getTimestamp())
            : 0;

        return $this->with(
            status: RunStatus::Running,
            startedAt: $this->startedAt ?? $now,
            recoveries: $this->recoveries + (RunStatus::Running === $this->status ? 1 : 0),
            waitedSeconds: $this->waitedSeconds + $waited,
        );
    }

    /**
     * Un appel au modèle de plus, et ce qu'il a coûté.
     */
    public function afterModelCall(int $costMicros): self
    {
        return $this->with(
            status: $this->status,
            startedAt: $this->startedAt,
            steps: $this->steps + 1,
            costMicros: $this->costMicros + $costMicros,
        );
    }

    /**
     * Une dépense qui n'est pas un pas du travail : un résumé du fil, ou le travail confié à un autre agent.
     */
    public function afterSpending(int $costMicros): self
    {
        return $this->with(status: $this->status, startedAt: $this->startedAt, costMicros: $this->costMicros + $costMicros);
    }

    /**
     * Le travail arrêté sur un geste qui attend une décision, jusqu'à l'heure dite.
     */
    public function awaitingApproval(\DateTimeImmutable $now, \DateTimeImmutable $until): self
    {
        return $this->with(status: RunStatus::AwaitingApproval, startedAt: $this->startedAt, endedAt: $now, waitsUntil: $until);
    }

    /**
     * Le travail prêt à repartir, la décision rendue : il attend qu'un programme le mène.
     */
    public function readyAgain(): self
    {
        return $this->with(status: RunStatus::Pending, startedAt: $this->startedAt);
    }

    public function completed(\DateTimeImmutable $now): self
    {
        return $this->with(status: RunStatus::Completed, startedAt: $this->startedAt, endedAt: $now);
    }

    public function stoppedBy(Limit $limit, \DateTimeImmutable $now): self
    {
        return $this->with(status: RunStatus::LimitReached, startedAt: $this->startedAt, limit: $limit, endedAt: $now);
    }

    public function failed(string $error, \DateTimeImmutable $now): self
    {
        return $this->with(status: RunStatus::Failed, startedAt: $this->startedAt, error: $error, endedAt: $now);
    }

    public function cancelled(\DateTimeImmutable $now): self
    {
        return $this->with(status: RunStatus::Cancelled, startedAt: $this->startedAt, endedAt: $now);
    }

    /**
     * Le temps que le travail a passé à agir, sans celui passé à attendre des décisions.
     */
    public function activeSeconds(\DateTimeImmutable $now): int
    {
        if (null === $this->startedAt) {
            return 0;
        }

        return max(0, ($this->endedAt ?? $now)->getTimestamp() - $this->startedAt->getTimestamp() - $this->waitedSeconds);
    }

    /**
     * La photo suivante. Le plafond, l'erreur, l'heure de fin et l'échéance d'attente ne se
     * gardent pas d'un état à l'autre : chaque état dit les siens.
     */
    private function with(
        RunStatus $status,
        ?\DateTimeImmutable $startedAt,
        ?int $steps = null,
        ?int $costMicros = null,
        ?Limit $limit = null,
        ?string $error = null,
        ?\DateTimeImmutable $endedAt = null,
        ?int $recoveries = null,
        ?\DateTimeImmutable $waitsUntil = null,
        ?int $waitedSeconds = null,
    ): self {
        return new self(
            $this->id,
            $this->threadId,
            $this->agent,
            $this->actor,
            $status,
            $steps ?? $this->steps,
            $costMicros ?? $this->costMicros,
            $limit,
            $error,
            $this->createdAt,
            $startedAt,
            $endedAt,
            $this->key,
            $recoveries ?? $this->recoveries,
            $waitsUntil,
            $waitedSeconds ?? $this->waitedSeconds,
            $this->parentId,
        );
    }
}
