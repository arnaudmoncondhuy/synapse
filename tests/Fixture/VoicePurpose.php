<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;

/**
 * Les usages d'une application dont la fenêtre parle : la discussion, et la lecture à voix haute.
 */
enum VoicePurpose: string implements Purpose
{
    case Chat = 'chat';
    case Speech = 'speech';

    public function role(): Role
    {
        return match ($this) {
            self::Chat => Role::Standard,
            self::Speech => Role::Voice,
        };
    }
}
