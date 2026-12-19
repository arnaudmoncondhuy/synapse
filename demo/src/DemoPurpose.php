<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\LabelledPurpose;
use ArnaudMoncondhuy\Synapse\Role;

enum DemoPurpose: string implements LabelledPurpose
{
    case Chat = 'assistant.chat';

    case Voice = 'assistant.voix';

    case Image = 'assistant.image';

    public function role(): Role
    {
        return match ($this) {
            self::Chat => Role::Standard,
            self::Voice => Role::Voice,
            self::Image => Role::Image,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Chat => 'Répondre dans la discussion',
            self::Voice => 'Lire à voix haute',
            self::Image => 'Dessiner une image',
        };
    }
}
