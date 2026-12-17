<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\ImageStore;

final class KeptImages implements ImageStore
{
    public function keep(string $bytes, string $mimeType, string $prompt): string
    {
        return 'image-1';
    }
}
