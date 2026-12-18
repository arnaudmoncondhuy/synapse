<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;

enum DemoPurpose: string implements Purpose
{
    case Chat = 'assistant.chat';

    case Voice = 'assistant.voix';

    public function role(): Role
    {
        return match ($this) {
            self::Chat => Role::Standard,
            self::Voice => Role::Voice,
        };
    }
}
