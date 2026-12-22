<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une réponse à faire dans un fil, hors de la requête de la personne : ce qu'il faut pour la
 * donner plus tard, ailleurs — dans un worker qui a les clés des fournisseurs.
 *
 * Le message de la personne est déjà gardé dans le fil, ou le geste déjà proposé : la demande ne
 * porte que l'identifiant du fil et la façon de répondre, que l'application a choisie pendant la
 * requête. Elle ne porte aucun contenu de la conversation.
 */
final readonly class AnswerRequest
{
    /** Répondre au message que la personne vient d'écrire. */
    public const string SAY = 'say';

    /** Reprendre la réponse arrêtée sur des gestes, avec ce que la personne en a décidé. */
    public const string DECIDE = 'decide';

    /** Refaire la réponse au dernier message de la personne. */
    public const string RETRY = 'retry';

    /**
     * @param string              $conversation le fil où la réponse s'écrit
     * @param string              $kind         {@see SAY}, {@see DECIDE} ou {@see RETRY}
     * @param int                 $from         la place du premier message que la réponse ajoutera au fil
     * @param string              $instructions la consigne de l'application pour cette réponse
     * @param list<Capability>    $capabilities
     * @param list<string>|null   $tools        les outils permis ; nul, tous ceux que la personne a le droit d'utiliser
     * @param string|null         $purpose      la valeur de l'usage que l'application donne au fil ; nulle, celui qu'il garde
     * @param array<string, bool> $decisions    pour une reprise, chaque geste en attente, accepté ou non
     * @param string|null         $message      le message de la personne auquel elle répond : sa place peut changer pendant qu'elle attend, pas lui
     */
    public function __construct(
        public string $conversation,
        public string $kind,
        public int $from,
        public string $instructions = '',
        public array $capabilities = [],
        public ?array $tools = null,
        public ?string $purpose = null,
        public array $decisions = [],
        public ?string $message = null,
    ) {
        if (!\in_array($kind, [self::SAY, self::DECIDE, self::RETRY], true)) {
            throw new \InvalidArgumentException(\sprintf('Une demande de réponse ne sait pas « %s ».', $kind));
        }
    }
}
