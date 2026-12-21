<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Pour qui et à propos de quoi un appel part : de quoi retrouver une dépense dans le journal.
 *
 * Les deux liens sont libres : le paquet ne connaît ni les comptes ni les fiches de
 * l'application. Ils ne s'écrivent qu'avec des identifiants, jamais avec un nom, une adresse ou
 * un contenu.
 */
final readonly class CallContext
{
    /**
     * @param string|null $account      l'identifiant du compte au nom duquel l'appel part
     * @param string|null $subject      ce dont il parle, sous la forme « fiche:identifiant »
     * @param string|null $run          la réponse dont l'appel fait partie, quand une réponse en
     *                                  demande plusieurs : de quoi les relire ensemble et plafonner
     *                                  leur dépense commune
     * @param string|null $conversation le fil de discussion auquel l'appel répond : de quoi
     *                                  permettre à un outil d'y relire une pièce jointe ; il ne
     *                                  s'écrit pas au journal
     * @param string|null $pace         l'allure choisie pour le fil : le modèle de son rôle répond à
     *                                  la place de celui de l'usage
     * @param bool        $quick        l'appel est le passage rapide de la réponse : le modèle de son
     *                                  rôle répond
     * @param string|null $model        un modèle des réglages qui répond à la place de tout autre,
     *                                  pour le comparer au banc d'essai
     * @param bool        $rehearsal    la réponse se répète : aucun outil qui laisse une trace ne
     *                                  s'exécute, il reste en attente d'accord
     * @param bool        $background   la réponse travaille seule, pour un réveil : elle a les
     *                                  droits de la personne en lecture seule, et ne voit aucun
     *                                  outil qui écrit
     * @param string|null $stage        l'étage de la tâche que l'appel sert, quand son usage en
     *                                  déclare ({@see StagedPurpose}) : le modèle et la réflexion
     *                                  de cet étage répondent, et le journal le garde
     * @param bool        $away         la personne a demandé, et la réponse se fait hors de sa
     *                                  requête (un worker) : les droits sont ceux de son compte,
     *                                  tels que l'application les prête ({@see LendsRights}), pour
     *                                  tous ses outils, gestes et accords compris
     */
    public function __construct(
        public ?string $account = null,
        public ?string $subject = null,
        public ?string $run = null,
        public ?string $conversation = null,
        public ?string $pace = null,
        public bool $quick = false,
        public ?string $model = null,
        public bool $rehearsal = false,
        public bool $background = false,
        public ?string $stage = null,
        public bool $away = false,
    ) {
        if (null !== $stage && ('' === $stage || \strlen($stage) > Stage::NAME_LENGTH)) {
            throw new \InvalidArgumentException(\sprintf('L\'étage d\'un appel compte de 1 à %d octets.', Stage::NAME_LENGTH));
        }

        foreach (['account' => $account, 'subject' => $subject, 'run' => $run, 'conversation' => $conversation] as $field => $value) {
            if (null !== $value && (\strlen($value) > 190 || '' === $value)) {
                throw new \InvalidArgumentException(\sprintf('Le lien « %s » doit compter de 1 à 190 octets.', $field));
            }
        }
    }

    public static function none(): self
    {
        return new self();
    }

    public function withRun(string $run): self
    {
        return new self($this->account, $this->subject, $run, $this->conversation, $this->pace, $this->quick, $this->model, $this->rehearsal, $this->background, $this->stage, $this->away);
    }

    /**
     * Le même appel pour un usage qui a son propre rôle — dessiner, par exemple : il garde le
     * compte, le sujet et la réponse dont il fait partie, mais ni l'allure, ni le passage rapide,
     * ni le modèle, ni l'étage choisis pour la conversation, qui le feraient partir chez un modèle
     * de texte.
     */
    public function forOwnRole(): self
    {
        return new self($this->account, $this->subject, $this->run, $this->conversation, rehearsal: $this->rehearsal, background: $this->background, away: $this->away);
    }

    /**
     * Le même appel, pour ce compte.
     */
    public function forAccount(string $account): self
    {
        return new self($account, $this->subject, $this->run, $this->conversation, $this->pace, $this->quick, $this->model, $this->rehearsal, $this->background, $this->stage, $this->away);
    }

    /**
     * Le même appel, pour le compte pour lequel l'application agit quand il n'en dit pas.
     */
    public function actingFor(?ActingAccount $acting): self
    {
        $id = null === $this->account ? $acting?->actingId() : null;

        return null === $id || '' === $id ? $this : $this->forAccount($id);
    }

    /**
     * Le même appel, fait par le passage rapide de la réponse.
     */
    public function quickly(): self
    {
        return new self($this->account, $this->subject, $this->run, $this->conversation, $this->pace, true, $this->model, $this->rehearsal, $this->background, $this->stage, $this->away);
    }

    /**
     * Le même appel, pour cet étage de la tâche.
     */
    public function atStage(string $stage): self
    {
        return new self($this->account, $this->subject, $this->run, $this->conversation, $this->pace, $this->quick, $this->model, $this->rehearsal, $this->background, $stage, $this->away);
    }
}
