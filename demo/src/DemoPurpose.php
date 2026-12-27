<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\LabelledPurpose;
use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Stage;
use ArnaudMoncondhuy\Synapse\StagedPurpose;
use ArnaudMoncondhuy\Synapse\Thinking;

enum DemoPurpose: string implements LabelledPurpose, NeedsAbilities, StagedPurpose
{
    case Chat = 'assistant.chat';

    case Voice = 'assistant.voix';

    case Image = 'assistant.image';

    case Search = 'atelier.recherche';

    case Reading = 'assistant.lecture';

    public function role(): Role
    {
        return match ($this) {
            self::Chat, self::Reading => Role::Standard,
            self::Voice => Role::Voice,
            self::Image => Role::Image,
            self::Search => Role::Embedding,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Chat => 'Répondre dans la discussion',
            self::Voice => 'Lire à voix haute',
            self::Image => 'Dessiner une image',
            self::Search => 'Chercher une réparation par le sens',
            self::Reading => 'Lire une page web',
        };
    }

    /**
     * La discussion reçoit des photos et des PDF : son modèle doit savoir les lire.
     */
    public function needs(): array
    {
        return self::Chat === $this ? [self::IMAGE, self::PDF] : [];
    }

    /**
     * La discussion a deux étages : elle répond d'abord vite, au niveau de la tâche, puis passe la
     * main au niveau puissant, qui réfléchit, quand il faut les outils de l'atelier.
     */
    public function stages(): array
    {
        return self::Chat === $this ? [
            new Stage('vite', label: 'Répondre vite'),
            new Stage('outils', Role::Strong, Thinking::Medium, 'Avec les outils'),
        ] : [];
    }
}
