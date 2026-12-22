<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\SecretSeal;

/**
 * Le sceau d'une application, reconnaissable dans la base.
 */
final class PlainSeal implements SecretSeal
{
    public function seal(#[\SensitiveParameter] string $secret): string
    {
        return 'sceau-de-l-appli:'.base64_encode($secret);
    }

    public function open(string $sealed): ?string
    {
        return base64_decode(substr($sealed, 17), true) ?: null;
    }
}
