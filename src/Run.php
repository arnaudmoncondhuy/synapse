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
     * @param Actor   $actor      au nom de qui le travail agit
     * @param int     $steps      le nombre d'appels au modèle déjà faits
     * @param int     $costMicros la dépense, en millionièmes de dollar
     * @param int     $claims     combien de fois un programme a pris ce travail en charge
     * @param ?string $key        la clé sous laquelle l'agent l'a lancé : un même événement n'en lance qu'un
     * @param ?Limit  $limit      le plafond atteint, quand c'est lui qui a arrêté le travail
     * @param ?string $error      ce qui a mis le travail en panne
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
        public int $claims = 0,
    ) {
    }

    public static function pending(string $id, string $threadId, string $agent, Actor $actor, \DateTimeImmutable $now, ?string $key = null): self
    {
        return new self($id, $threadId, $agent, $actor, RunStatus::Pending, 0, 0, null, null, $now, null, null, $key);
    }

    /**
     * Le travail pris en charge par un programme : « en cours », avec une prise en charge de plus.
     */
    public function started(\DateTimeImmutable $now): self
    {
        return new self($this->id, $this->threadId, $this->agent, $this->actor, RunStatus::Running, $this->steps, $this->costMicros, null, null, $this->createdAt, $this->startedAt ?? $now, null, $this->key, $this->claims + 1);
    }

    /**
     * Un appel au modèle de plus, et ce qu'il a coûté.
     */
    public function afterModelCall(int $costMicros): self
    {
        return new self($this->id, $this->threadId, $this->agent, $this->actor, $this->status, $this->steps + 1, $this->costMicros + $costMicros, $this->limit, $this->error, $this->createdAt, $this->startedAt, $this->endedAt, $this->key, $this->claims);
    }

    public function completed(\DateTimeImmutable $now): self
    {
        return $this->ended(RunStatus::Completed, null, null, $now);
    }

    public function stoppedBy(Limit $limit, \DateTimeImmutable $now): self
    {
        return $this->ended(RunStatus::LimitReached, $limit, null, $now);
    }

    public function failed(string $error, \DateTimeImmutable $now): self
    {
        return $this->ended(RunStatus::Failed, null, $error, $now);
    }

    private function ended(RunStatus $status, ?Limit $limit, ?string $error, \DateTimeImmutable $now): self
    {
        return new self($this->id, $this->threadId, $this->agent, $this->actor, $status, $this->steps, $this->costMicros, $limit, $error, $this->createdAt, $this->startedAt, $now, $this->key, $this->claims);
    }
}
