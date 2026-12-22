<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ShownData;

/**
 * Une application qui ne montre des données de ses messages que le compte rendu.
 */
final class ReportOnlyData implements ShownData
{
    public function shown(Conversation $conversation, string $message, array $data): array
    {
        return array_intersect_key($data, ['report' => true]);
    }
}
