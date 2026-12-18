<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\ToldFailure;

final class RecordNotFound extends \RuntimeException implements ToldFailure
{
}
