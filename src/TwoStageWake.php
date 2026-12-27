<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un réveil à deux étages : à un moment de la journée, ou quand l'application signale un événement,
 * l'assistant regarde la situation d'une personne, fait d'abord un tri léger (cela vaut-il d'y
 * réfléchir ?), puis, seulement si oui, réfléchit avec les outils de lecture qu'elle prête et
 * décide : dire, demander, garder un mot pour plus tard, ou rien.
 *
 * Le paquet le fait passer, le borne et le journalise ({@see Agent\Wake\TwoStageWaker}) ;
 * l'application dit quand, ce qu'il regarde, ce qu'il peut faire et comment remettre ce qu'il dit.
 * Facultativement, le réveil prête des mains ({@see LendsHands}) et garde des mots ({@see KeepsWords}).
 *
 * L'application déclare un service par réveil ; l'interface suffit à le faire connaître.
 */
interface TwoStageWake
{
    /** L'étage du premier tri. */
    public const string TRIAGE = 'triage';

    /** L'étage de la réflexion. */
    public const string THINKING = 'thinking';

    /**
     * Son nom stable, celui du journal des initiatives : de 1 à 64 caractères.
     */
    public function name(): string;

    /**
     * L'usage de ses appels : il déclare les étages « triage » et « thinking ».
     */
    public function purpose(): StagedPurpose;

    /**
     * Les personnes pour qui il passe.
     *
     * @return iterable<string>
     */
    public function accounts(): iterable;

    /**
     * Le moment qui le réveille maintenant sans événement, ou nul quand ce n'est pas son heure.
     *
     * @param Initiative|null $last son dernier regard pour cette personne : un passage qui a trié, ou qui est allé droit à la réflexion
     */
    public function due(string $account, \DateTimeImmutable $now, ?Initiative $last): ?WakeMoment;

    /**
     * Les mots de l'application pour cet étage : qui est l'assistant, pour qui, ce qui vaut la peine
     * d'être dit. Le paquet y ajoute la règle de l'étage.
     *
     * Ils se demandent avant de vérifier les plafonds, pour mesurer ce qui partirait : ils peuvent
     * donc être demandés sans qu'aucun appel parte, et les demander ne doit rien changer.
     *
     * @param string $stage « triage » ou « thinking »
     */
    public function instructions(string $account, string $stage): string;

    /**
     * Ce qu'il regarde pour cette personne, maintenant.
     */
    public function situation(string $account, \DateTimeImmutable $now, WakeMoment $moment): WakeSituation;

    /**
     * Les gestes que l'application permet maintenant : dire, demander, garder. Le paquet y retire ce
     * que ses bornes ne permettent plus, et « nothing » est toujours permis.
     *
     * @return list<WakeGesture>
     */
    public function gestures(string $account, \DateTimeImmutable $now): array;

    /**
     * La journée de cette personne à ce moment : quand elle commence et finit, et si ce moment tombe
     * dans sa nuit. Le moment est celui du passage, ou l'heure à laquelle un mot gardé pour un autre
     * jour sonnerait : la journée rendue est alors celle de ce jour-là.
     */
    public function day(string $account, \DateTimeImmutable $now): WakeDay;

    /**
     * Remet ce que l'assistant dit ou demande : l'écrit dans la discussion, le fait sonner à
     * `$word->ringAt`. Rend nul quand c'est fait, ou la raison pour laquelle l'application le
     * retient (une question attend déjà sa réponse). Cette raison revient à la réflexion, qui décide
     * une seconde fois : un autre mot peut être remis dans le même passage, sous la même initiative
     * (`$initiative->id`), et un refus ne doit donc rien avoir écrit. Retenu deux fois, ou sans
     * seconde décision possible, le passage s'inscrit comme retenu.
     */
    public function deliver(string $account, WakeWord $word, Initiative $initiative): ?string;

    /**
     * Ses bornes.
     */
    public function rules(): WakeRules;
}
