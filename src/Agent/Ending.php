<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Comment une réponse s'est terminée.
 */
enum Ending: string
{
    /** Le modèle a répondu de lui-même. */
    case Answered = 'answered';

    /** Un outil qui clôt la réponse a été appelé ; son résultat est celui de la réponse. */
    case EndedByTool = 'ended_by_tool';

    /** Un geste attend l'accord de la personne ; la réponse reprend quand elle a décidé. */
    case AwaitingApproval = 'awaiting_approval';

    /** Les allers-retours permis sont épuisés ; un dernier tour, sans outil, a dit où l'on en est. */
    case RoundLimit = 'round_limit';

    /** La dépense permise à la réponse est atteinte ; un dernier tour, sans outil, a dit où l'on en est. */
    case CostLimit = 'cost_limit';

    /** La personne a demandé l'arrêt ; ce qui était fait et le texte déjà écrit sont gardés. */
    case Stopped = 'stopped';
}
