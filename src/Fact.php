<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une chose que l'assistant sait d'une personne, ou d'un sujet, avec ce qui la justifie : ses
 * preuves, le raisonnement qui y mène, sa certitude, et qui l'a fixée — l'assistant en déduisant,
 * ou la personne.
 *
 * Ses règles tiennent dans le code, pas dans la consigne :
 * - sa fiabilité se tire de ses preuves ({@see Reliability}) : ce qu'un autre raconte reste au plus
 *   probable tant que la personne ne l'a pas confirmé, quelle que soit la certitude demandée ;
 * - un fait qui ne tient plus se ferme au lieu de s'effacer ({@see closed()}) : il vaut de sa
 *   naissance à sa fermeture, et son histoire se garde ;
 * - l'assistant ne revoit librement que ce qu'il a retenu seul ({@see revisableByAssistant()}) ;
 *   ce que la personne a écrit ou confirmé, il peut le réécrire sans en changer le sens, ses mots
 *   gardés parmi les preuves, jamais le fermer ({@see fixedByPerson()}) ;
 * - un service relié (un connecteur) ne revoit que ce qu'il a retenu lui-même, tant que la
 *   personne ne l'a ni confirmé, ni écarté, ni corrigé ({@see revisableBy()}).
 *
 * Un fait vaut pour la personne (son compte) ou pour un sujet (le sujet, et le compte de qui l'a
 * retenu dans l'auteur), comme une note de la mémoire simple ({@see Memory}), qui en est un cas.
 * Son identifiant est celui que l'application choisit : un fait repris d'ailleurs garde le sien.
 *
 * L'objet ne change pas : chaque geste rend un nouveau fait, que l'application range.
 */
final readonly class Fact
{
    /** La plus longue phrase d'un fait : celle d'une note de la mémoire simple. */
    public const int MAX_STATEMENT = Memory::MAX_LENGTH;

    public const int MAX_REASONING = 2000;

    /** Les preuves qu'un fait montre au plus, les mots de la personne non comptés. */
    public const int MAX_EVIDENCE = 10;

    public const int MAX_WHY = 500;

    public const int MAX_TOPIC = 64;

    public string $id;

    public FactCertainty $certainty;

    public ?string $replacedBy;

    /** @var list<string> */
    public array $replaces;

    /**
     * @param list<Evidence> $evidence   ses preuves, celles d'un énoncé corrigé comprises (marquées de cet énoncé)
     * @param ?string        $author     le compte de qui l'a retenu
     * @param ?string        $topic      de quoi il parle, dans les mots de l'application ; rien tant qu'il n'est pas rangé
     * @param ?string        $closedWhy  pourquoi il a cessé de valoir, en une phrase
     * @param ?string        $replacedBy le fait dans lequel il a été fondu
     * @param list<string>   $replaces   les faits qu'une réunion proposée à la personne voulait remplacer : écartée par elle, la même réunion ne se refait pas
     * @param ?string        $heldBy     le service relié qui l'a retenu ou revu : lui seul peut encore le revoir, tant que la personne ne l'a pas fixé
     */
    public function __construct(
        string $id,
        public MemoryScope $scope,
        public ?string $account,
        public ?string $subject,
        public string $statement,
        public string $reasoning,
        FactCertainty $certainty,
        public array $evidence,
        public FactOrigin $origin,
        public FactStatus $status,
        public ?string $author,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
        public ?string $topic = null,
        public ?\DateTimeImmutable $closedAt = null,
        public ?string $closedWhy = null,
        ?string $replacedBy = null,
        array $replaces = [],
        public ?string $heldBy = null,
    ) {
        if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id)) {
            throw new \InvalidArgumentException(\sprintf('Un fait porte un identifiant UUID : « %s ».', $id));
        }

        if (MemoryScope::Person === $scope && (null === $account || null !== $subject)) {
            throw new \InvalidArgumentException('Un fait sur la personne porte son compte, et aucun sujet.');
        }

        if (MemoryScope::Subject === $scope && (null === $subject || null !== $account)) {
            throw new \InvalidArgumentException('Un fait sur un sujet porte ce sujet, et aucun compte.');
        }

        if ('' === trim($statement) || mb_strlen($statement) > self::MAX_STATEMENT) {
            throw new \InvalidArgumentException(\sprintf('Un fait tient en une phrase, de 1 à %d caractères.', self::MAX_STATEMENT));
        }

        if (mb_strlen($reasoning) > self::MAX_REASONING || mb_strlen((string) $topic) > self::MAX_TOPIC || mb_strlen((string) $closedWhy) > self::MAX_WHY) {
            throw new \InvalidArgumentException('Le raisonnement, le sujet ou la raison de la fermeture d\'un fait est trop long.');
        }

        $this->id = strtolower($id);
        $this->replacedBy = null === $replacedBy ? null : strtolower($replacedBy);
        $this->replaces = array_map(strtolower(...), $replaces);
        // Ce qu'un autre raconte ne devient sûr que confirmé par la personne : le code le tient, pas le modèle.
        $this->certainty = $this->reliability()->cap($certainty);
    }

    /**
     * Un fait neuf, qui vaut à partir de maintenant.
     *
     * @param list<Evidence> $evidence ses preuves, une au moins ; dix au plus, sans compter les mots de la personne
     *
     * @throws FactRefused une phrase vide ou trop longue, un raisonnement trop long, pas de preuve ou trop
     */
    public static function retained(
        string $id,
        MemoryScope $scope,
        ?string $account,
        ?string $subject,
        ?string $author,
        string $statement,
        string $reasoning,
        FactCertainty $certainty,
        array $evidence,
        FactOrigin $origin,
        \DateTimeImmutable $at,
        ?string $topic = null,
        ?string $heldBy = null,
    ): self {
        $statement = self::checkedStatement($statement);
        $reasoning = trim($reasoning);

        if (mb_strlen($reasoning) > self::MAX_REASONING) {
            throw FactRefused::because(\sprintf('Un fait dit comment il se déduit, en %d caractères au plus.', self::MAX_REASONING));
        }

        self::checkEvidence($evidence);

        return new self($id, $scope, $account, $subject, $statement, $reasoning, $certainty, $evidence, $origin, FactStatus::Active, $author, $at, $at, $topic, heldBy: $heldBy);
    }

    /**
     * La phrase d'un fait telle qu'elle se garde, vérifiée.
     *
     * @throws FactRefused
     */
    public static function checkedStatement(string $statement): string
    {
        $statement = trim($statement);

        if ('' === $statement || mb_strlen($statement) > self::MAX_STATEMENT) {
            throw FactRefused::because(\sprintf('Un fait tient en une phrase, de 1 à %d caractères.', self::MAX_STATEMENT));
        }

        return $statement;
    }

    /**
     * Une phrase réduite pour en comparer deux : à la casse et aux espaces près.
     */
    public static function plain(string $statement): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $statement)), 'UTF-8');
    }

    /**
     * Les preuves de l'énoncé d'aujourd'hui.
     *
     * @return list<Evidence>
     */
    public function shown(): array
    {
        return array_values(array_filter($this->evidence, static fn (Evidence $proof): bool => !$proof->isSuperseded()));
    }

    /**
     * Les preuves des énoncés que la personne a corrigés, gardées sans plus se montrer.
     *
     * @return list<Evidence>
     */
    public function superseded(): array
    {
        return array_values(array_filter($this->evidence, static fn (Evidence $proof): bool => $proof->isSuperseded()));
    }

    /**
     * La fiabilité du fait, tirée de ses preuves d'aujourd'hui : un fait que la personne a confirmé
     * vient d'elle, quelles que soient ses preuves.
     */
    public function reliability(): Reliability
    {
        return FactStatus::Confirmed === $this->status ? Reliability::Person : Reliability::of($this->shown());
    }

    public function isClosed(): bool
    {
        return null !== $this->closedAt;
    }

    /** Le fait est à ce compte : le sien, ou un fait de sujet qu'il a retenu. */
    public function belongsTo(string $account): bool
    {
        return MemoryScope::Person === $this->scope ? $this->account === $account : $this->author === $account;
    }

    /** L'assistant ne revoit librement que ce qu'il a retenu seul, sans que la personne l'ait confirmé ni écarté. */
    public function revisableByAssistant(): bool
    {
        return FactOrigin::Assistant === $this->origin && FactStatus::Active === $this->status && !$this->isClosed();
    }

    /**
     * Ce qu'un service relié peut revoir ou fermer : ce que l'assistant a retenu seul, et ce que ce
     * service a retenu lui-même tant que la personne ne l'a ni confirmé, ni écarté, ni corrigé.
     */
    public function revisableBy(string $service): bool
    {
        return $this->revisableByAssistant() || ($service === $this->heldBy && FactStatus::Active === $this->status && !$this->isClosed());
    }

    /** La personne l'a écrit ou confirmé : l'assistant peut le réécrire ou le réunir, jamais le fermer. */
    public function fixedByPerson(): bool
    {
        return FactStatus::Rejected !== $this->status && (FactOrigin::Person === $this->origin || FactStatus::Confirmed === $this->status);
    }

    /**
     * Se montre et se relit : tout sauf une simple piste de l'assistant, qui ne sert pas encore,
     * et sauf ce que la personne a écarté ou ce qui a cessé de valoir.
     */
    public function isShown(): bool
    {
        return !$this->isClosed() && FactStatus::Rejected !== $this->status
            && !(FactCertainty::Hypothesis === $this->certainty && $this->revisableByAssistant());
    }

    /** Une de ses preuves, même d'un énoncé corrigé, désigne cette source. */
    public function restsOn(string $kind, string $source): bool
    {
        foreach ($this->evidence as $proof) {
            if ($kind === $proof->kind && $source === $proof->source) {
                return true;
            }
        }

        return false;
    }

    /**
     * L'assistant revoit le fait : une autre phrase, un autre raisonnement, d'autres preuves pour
     * l'énoncé d'aujourd'hui ; celles d'un énoncé corrigé restent gardées.
     *
     * @param list<Evidence> $evidence
     */
    public function revised(string $statement, string $reasoning, FactCertainty $certainty, array $evidence, \DateTimeImmutable $at): self
    {
        return $this->changed(statement: $statement, reasoning: $reasoning, certainty: $certainty, evidence: [...$evidence, ...$this->superseded()], updatedAt: $at);
    }

    /**
     * Le raisonnement d'un fait devenu faux se corrige, sans toucher à sa phrase, à sa certitude ni
     * à ses preuves : plutôt rien que faux.
     */
    public function reexplained(string $reasoning, \DateTimeImmutable $at): self
    {
        return $this->changed(reasoning: $reasoning, updatedAt: $at);
    }

    /**
     * L'assistant réécrit un fait que la personne a fixé, sans en changer le sens : il reste le sien
     * et sûr, et ce qu'elle avait écrit ou confirmé reste parmi les preuves, mot pour mot — ses mots
     * d'avant la première réécriture, une seule fois.
     *
     * @param list<Evidence> $evidence  les preuves qu'il garde ; rien, les siennes
     * @param ?string        $reasoning d'où vient le fait réécrit (une réunion en donne un neuf) ; rien, le même
     */
    public function reworded(string $statement, array $evidence, \DateTimeImmutable $at, ?string $reasoning = null): self
    {
        $proofs = [] === $evidence ? $this->shown() : $evidence;

        if ($statement !== $this->statement && $this->fixedByPerson()
            && [] === array_filter($this->shown(), static fn (Evidence $proof): bool => EvidenceKinds::SAID === $proof->kind)) {
            $proofs[] = Evidence::said($this->statement);
        }

        // Sûr, sauf si ses preuves ne viennent que d'autres : le constructeur le ramène à probable.
        return $this->changed(
            statement: $statement,
            reasoning: null !== $reasoning && '' !== trim($reasoning) ? mb_substr(trim($reasoning), 0, self::MAX_REASONING) : $this->reasoning,
            certainty: FactCertainty::Sure,
            evidence: [...$proofs, ...$this->superseded()],
            updatedAt: $at,
        );
    }

    /**
     * La personne réécrit le fait : il est désormais le sien, sûr et confirmé. Sa correction devient
     * sa preuve, ses mots ; ce qui prouvait l'énoncé d'avant ne prouve pas forcément le nouveau, et
     * reste gardé sans plus se montrer. Ses mots d'avant ne valent plus. Corrigé, il n'est plus à un
     * service relié.
     *
     * @param ?string $reasoning ce que l'assistant pensait avant, dans les mots de l'application ; rien, une phrase du paquet
     */
    public function corrected(string $statement, \DateTimeImmutable $at, ?string $reasoning = null): self
    {
        $before = $this->statement;
        $proofs = [];
        $still = [];

        foreach ($this->shown() as $proof) {
            if ($statement !== $before || EvidenceKinds::SAID === $proof->kind) {
                $proofs[] = $proof->provedOnly($before);
            } else {
                $still[] = $proof;
            }
        }

        $explained = FactOrigin::Assistant === $this->origin && $statement !== $before
            ? ($reasoning ?? \sprintf('Corrigé par la personne. L\'assistant pensait : « %s »', $before))
            : $this->reasoning;

        return $this->changed(
            statement: $statement,
            reasoning: mb_substr($explained, 0, self::MAX_REASONING),
            certainty: FactCertainty::Sure,
            evidence: [Evidence::said($statement), ...$still, ...$proofs, ...$this->superseded()],
            origin: FactOrigin::Person,
            status: FactStatus::Confirmed,
            updatedAt: $at,
            heldBy: null,
        );
    }

    /** La personne dit que le fait est juste. */
    public function confirmed(\DateTimeImmutable $at): self
    {
        return $this->changed(status: FactStatus::Confirmed, updatedAt: $at);
    }

    /** La personne dit que le fait est faux : il se garde, pour ne pas revenir. */
    public function rejected(\DateTimeImmutable $at): self
    {
        return $this->changed(status: FactStatus::Rejected, updatedAt: $at);
    }

    /** La personne remet un fait qu'elle avait écarté, ou qu'elle avait confirmé par erreur. */
    public function restored(\DateTimeImmutable $at): self
    {
        return $this->changed(status: FactStatus::Active, updatedAt: $at);
    }

    /** Le fait vient désormais de la personne : l'assistant ne le revoit plus de lui-même. */
    public function claimed(): self
    {
        return $this->changed(origin: FactOrigin::Person);
    }

    /** Le fait se range sous un sujet, ce qui ne change pas ce qu'il dit. */
    public function filed(?string $topic): self
    {
        return $this->changed(topic: $topic);
    }

    /** Un service relié a retenu ou revu ce fait : lui seul peut encore le revoir. */
    public function heldFor(string $service): self
    {
        return $this->changed(heldBy: $service);
    }

    /** Le fait n'est plus à un service relié : il porte désormais des mots dits ailleurs. */
    public function released(): self
    {
        return $this->changed(heldBy: null);
    }

    /**
     * Le fait propose de remplacer ces faits, réunis en lui : écartée par la personne, la même
     * réunion ne se refait pas.
     *
     * @param list<string> $ids
     */
    public function proposing(array $ids): self
    {
        return $this->changed(replaces: $ids);
    }

    /**
     * Le fait cesse de valoir : il se garde, avec sa date de fin et sa raison. Fondu dans un autre,
     * il dit lequel.
     */
    public function closed(string $why, \DateTimeImmutable $at, ?string $replacedBy = null): self
    {
        return $this->changed(closedAt: $at, closedWhy: mb_substr(trim($why), 0, self::MAX_WHY), replacedBy: $replacedBy);
    }

    /**
     * Les textes de certaines preuves changent, celles d'un énoncé corrigé comprises : la source
     * qu'elles recopient a été effacée, ou ne doit plus se lire.
     *
     * @param \Closure(Evidence): ?string $change le nouveau texte d'une preuve, ou nul pour la laisser
     */
    public function withProofTexts(\Closure $change): self
    {
        $changed = false;
        $evidence = [];

        foreach ($this->evidence as $proof) {
            $text = $change($proof);
            $changed = $changed || (null !== $text && $text !== $proof->text);
            $evidence[] = null === $text ? $proof : $proof->withText($text);
        }

        return $changed ? $this->changed(evidence: $evidence) : $this;
    }

    /**
     * Une source effacée pour de bon : ses preuves gardent qu'elle a existé, plus son texte.
     */
    public function withoutSourceText(string $kind, string $source): self
    {
        return $this->withProofTexts(static fn (Evidence $proof): ?string => $kind === $proof->kind && $source === $proof->source ? '' : null);
    }

    /**
     * @param list<Evidence>|null $evidence
     * @param list<string>|null   $replaces
     */
    private function changed(
        ?string $statement = null,
        ?string $reasoning = null,
        ?FactCertainty $certainty = null,
        ?array $evidence = null,
        ?FactOrigin $origin = null,
        ?FactStatus $status = null,
        ?\DateTimeImmutable $updatedAt = null,
        string|false|null $topic = false,
        ?\DateTimeImmutable $closedAt = null,
        string|false|null $closedWhy = false,
        string|false|null $replacedBy = false,
        ?array $replaces = null,
        string|false|null $heldBy = false,
    ): self {
        return new self(
            $this->id,
            $this->scope,
            $this->account,
            $this->subject,
            $statement ?? $this->statement,
            $reasoning ?? $this->reasoning,
            $certainty ?? $this->certainty,
            $evidence ?? $this->evidence,
            $origin ?? $this->origin,
            $status ?? $this->status,
            $this->author,
            $this->createdAt,
            $updatedAt ?? $this->updatedAt,
            false === $topic ? $this->topic : $topic,
            $closedAt ?? $this->closedAt,
            false === $closedWhy ? $this->closedWhy : $closedWhy,
            false === $replacedBy ? $this->replacedBy : $replacedBy,
            $replaces ?? $this->replaces,
            false === $heldBy ? $this->heldBy : $heldBy,
        );
    }

    /**
     * @param list<Evidence> $evidence
     *
     * @throws FactRefused
     */
    private static function checkEvidence(array $evidence): void
    {
        if ([] === $evidence) {
            throw FactRefused::because('Un fait s\'appuie sur au moins une preuve.');
        }

        if (\count(array_filter($evidence, static fn (Evidence $proof): bool => EvidenceKinds::SAID !== $proof->kind)) > self::MAX_EVIDENCE) {
            throw FactRefused::because(\sprintf('Un fait s\'appuie sur %d preuves au plus : garder les plus parlantes.', self::MAX_EVIDENCE));
        }
    }
}
