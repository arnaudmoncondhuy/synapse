<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\PrivateNames;

/**
 * Les mêmes noms privés pour tout compte, et les comptes pour qui la porte les a demandés.
 */
final class FixedPrivateNames implements PrivateNames
{
    /** @var list<?string> */
    public array $asked = [];

    /**
     * @param list<string> $names
     */
    public function __construct(
        private readonly array $names,
    ) {
    }

    public function of(CallContext $context): array
    {
        $this->asked[] = $context->account;

        return $this->names;
    }
}
